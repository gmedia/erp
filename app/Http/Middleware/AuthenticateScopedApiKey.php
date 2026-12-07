<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Autentikasi API key terlingkup untuk `/api/external/v1/*` (T4E-PR1, #1088).
 *
 * - Kunci dibaca dari `Authorization: Bearer erp_live_...` atau header `X-API-Key`.
 * - Format dicek ketat dengan regex; baris dicari lewat `key_prefix` (unik) lalu digest SHA-256
 *   dibandingkan dengan `hash_equals` (constant-time). Digest tetap dihitung walau baris tidak
 *   ada agar waktu respons tidak membedakan prefix yang valid.
 * - Ditolak 401: kunci tidak valid, dicabut, kedaluwarsa, atau perusahaan nonaktif.
 *   403: IP di luar `allowed_ips` (CIDR) atau scope kurang. 429: limiter per-key.
 * - Limiter per-key adalah SATU-SATUNYA pembatas laju; rute eksternal mengecualikan `throttle:api`.
 * - Stateless/Octane-safe: key dan perusahaan aktif hanya disimpan di `$request->attributes`.
 *
 * Parameter middleware: scope yang dibutuhkan rute (mis. `api.key:products:read`).
 */
class AuthenticateScopedApiKey
{
    public const ATTRIBUTE = 'api_key';

    private const DECAY_SECONDS = 60;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $requiredScope = null): Response
    {
        $startedAt = microtime(true);
        $apiKey = $this->resolveKey($request);

        if ($apiKey === null) {
            return $this->reject(401, 'api_key.invalid');
        }

        $rejection = $this->checkUsable($apiKey);

        if ($rejection === null) {
            $rejection = $this->checkIp($request, $apiKey);
        }

        $limiterKey = "api_key:{$apiKey->id}";
        $limit = max(1, (int) $apiKey->rate_limit_per_minute);

        if ($rejection === null && ! RateLimiter::attempt($limiterKey, $limit, static fn (): bool => true, self::DECAY_SECONDS)) {
            $rejection = $this->reject(429, 'api_key.rate_limited', [
                'Retry-After' => (string) max(1, RateLimiter::availableIn($limiterKey)),
            ]);
        }

        if ($rejection === null && $requiredScope !== null && ! $apiKey->hasScope($requiredScope)) {
            $rejection = $this->reject(403, 'api_key.insufficient_scope');
        }

        if ($rejection === null) {
            $request->attributes->set(self::ATTRIBUTE, $apiKey);
            $request->attributes->set(CompanyScopeResolver::ATTRIBUTE, (int) $apiKey->company_id);
        }

        $response = $rejection ?? $next($request);

        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) RateLimiter::remaining($limiterKey, $limit));

        if ($rejection === null || $rejection->getStatusCode() !== 401) {
            $this->recordUsage($request, $apiKey, $response, $startedAt, touch: $rejection === null);
        }

        return $response;
    }

    private function resolveKey(Request $request): ?ApiKey
    {
        $plain = $this->extractPlainKey($request);
        $candidate = null;

        if ($plain !== null && preg_match(ApiKey::KEY_PATTERN, $plain, $parts) === 1) {
            $candidate = ApiKey::query()->where('key_prefix', ApiKey::KEY_PREFIX_LABEL . $parts[1])->first();
        }

        // Selalu hitung digest dan bandingkan (constant-time), juga saat baris tidak ditemukan.
        $digest = ApiKey::hashKey($plain ?? '');
        $stored = $candidate === null ? str_repeat('0', 64) : $candidate->key_hash;

        return hash_equals($stored, $digest) ? $candidate : null;
    }

    private function extractPlainKey(Request $request): ?string
    {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $header = $request->headers->get('X-API-Key');

        return is_string($header) && $header !== '' ? trim($header) : null;
    }

    private function checkUsable(ApiKey $apiKey): ?JsonResponse
    {
        if ($apiKey->isRevoked()) {
            return $this->reject(401, 'api_key.revoked');
        }

        if ($apiKey->isExpired()) {
            return $this->reject(401, 'api_key.expired');
        }

        if (! $apiKey->company->is_active) {
            return $this->reject(401, 'api_key.company_inactive');
        }

        return null;
    }

    private function checkIp(Request $request, ApiKey $apiKey): ?JsonResponse
    {
        $allowedIps = $apiKey->allowed_ips;

        if (! is_array($allowedIps) || $allowedIps === []) {
            return null;
        }

        $ip = $request->ip();

        if (! is_string($ip) || ! IpUtils::checkIp($ip, $allowedIps)) {
            return $this->reject(403, 'api_key.ip_not_allowed');
        }

        return null;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function reject(int $status, string $code, array $headers = []): JsonResponse
    {
        $response = ApiErrorException::translated($status, $code, $code)->render();

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private function recordUsage(Request $request, ApiKey $apiKey, Response $response, float $startedAt, bool $touch): void
    {
        try {
            ApiKeyUsageLog::query()->create([
                'api_key_id' => $apiKey->id,
                'company_id' => $apiKey->company_id,
                'method' => substr($request->method(), 0, 10),
                'path' => substr('/' . ltrim($request->path(), '/'), 0, 255),
                'status_code' => $response->getStatusCode(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent() !== null ? mb_substr($request->userAgent(), 0, 255) : null,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'created_at' => now(),
            ]);

            if ($touch) {
                // Query builder langsung: tidak memicu activity log maupun mengubah updated_at.
                ApiKey::query()->whereKey($apiKey->id)->toBase()->update(['last_used_at' => now()]);
            }
        } catch (Throwable $exception) {
            // Pencatatan pemakaian tidak boleh menggagalkan permintaan yang sah.
            report($exception);
        }
    }
}

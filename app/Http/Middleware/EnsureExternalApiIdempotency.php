<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorException;
use App\Models\ApiKey;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Idempotensi endpoint tulis API eksternal v1 (Issue #2306).
 *
 * Memakai ulang tabel `idempotency_keys` yang sama dengan {@see EnsureIdempotentMutation} tanpa
 * migrasi tambahan. Cakupan kunci unik adalah
 * `(api_key_id, company_id, method + path)` + header `Idempotency-Key`:
 * `client_mutation_id` (char 26) berisi 26 karakter pertama SHA-256 dari cakupan tersebut + kunci,
 * sehingga API key berbeda (atau perusahaan/metode/path berbeda) dengan string kunci yang sama
 * tidak pernah berbagi baris. `endpoint` menyimpan penanda cakupan untuk audit.
 *
 * Semantik:
 * - Mode `required`: header hilang -> 422 `idempotency.key_required`.
 * - Header kosong / > 128 karakter / mengandung karakter kontrol -> 422 `idempotency.key_invalid`.
 * - Mode `optional` tanpa header: diteruskan tanpa idempotensi.
 * - Kunci baru: klaim `processing`; controller dijalankan; respons 2xx disimpan `completed`
 *   (status + body JSON) dan replay mengembalikan keduanya dengan `Idempotent-Replayed: true`.
 * - Kunci sama + payload berbeda -> 409 `idempotency.key_reused`.
 * - Kunci sama + masih `processing` (< TTL) -> 409 `idempotency.in_progress`.
 * - Respons non-2xx melepas klaim agar klien dapat mencoba ulang dengan kunci yang sama.
 * - Stateless/Octane-safe: tidak ada state statis per-request.
 */
class EnsureExternalApiIdempotency
{
    public const HEADER = 'Idempotency-Key';

    public const REPLAY_HEADER = 'Idempotent-Replayed';

    public const MAX_KEY_LENGTH = 128;

    public const LOCK_TTL_SECONDS = 300;

    /** SQLSTATE integrity constraint violation; MySQL/MariaDB duplicate-key = 1062. */
    private const SQLSTATE_INTEGRITY = '23000';

    private const MYSQL_DUPLICATE_KEY = 1062;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $mode = 'optional'): Response
    {
        $required = $mode === 'required';
        $raw = $request->header(self::HEADER);

        if ($raw === null) {
            if ($required) {
                throw ApiErrorException::translated(422, 'idempotency.key_required', 'idempotency.key_required');
            }

            return $next($request);
        }

        $key = trim((string) $raw);

        if ($key === '' || strlen($key) > self::MAX_KEY_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            throw ApiErrorException::translated(422, 'idempotency.key_invalid', 'idempotency.key_invalid');
        }

        $apiKey = $request->attributes->get(AuthenticateScopedApiKey::ATTRIBUTE);

        if (! $apiKey instanceof ApiKey) {
            throw ApiErrorException::translated(401, 'api_key.invalid', 'api_key.invalid');
        }

        $companyId = (int) $apiKey->company_id;
        $method = $request->method();
        $path = '/' . ltrim($request->path(), '/');
        $scope = "api_key:{$apiKey->id}|company:{$companyId}|{$method} {$path}";
        $mutationId = substr(hash('sha256', $scope . '|' . $key), 0, 26);
        $endpoint = Str::limit("external:{$apiKey->id} {$method} {$path}", 120, '');
        $hash = $this->requestHash($scope, $request);

        $claim = $this->claimOrReplay($companyId, $mutationId, $endpoint, $hash);

        if ($claim instanceof Response) {
            return $claim;
        }

        $token = $claim->claim_token;

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->releaseClaim($claim->id, $token);

            throw $exception;
        }

        if ($response->isSuccessful()) {
            $body = $this->isJsonBody($response) ? $this->decodeBody($response) : null;

            DB::table('idempotency_keys')
                ->where('id', $claim->id)
                ->where('claim_token', $token)
                ->where('status', 'processing')
                ->update([
                    'status' => 'completed',
                    'response_code' => $response->getStatusCode(),
                    'response_body' => $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'response_content_type' => $response->headers->get('Content-Type') ?: null,
                    'locked_at' => null,
                    'updated_at' => Carbon::now(),
                ]);

            $response->headers->set(self::REPLAY_HEADER, 'false');

            return $response;
        }

        $this->releaseClaim($claim->id, $token);

        return $response;
    }

    private function claimOrReplay(int $companyId, string $mutationId, string $endpoint, string $hash): Response|IdempotencyKey
    {
        $token = (string) Str::ulid();

        try {
            return IdempotencyKey::query()->create([
                'company_id' => $companyId,
                'user_id' => null,
                'client_mutation_id' => $mutationId,
                'endpoint' => $endpoint,
                'request_hash' => $hash,
                'status' => 'processing',
                'claim_token' => $token,
                'locked_at' => Carbon::now(),
            ]);
        } catch (QueryException $exception) {
            if (! $this->isDuplicateKey($exception)) {
                throw $exception;
            }
        }

        $existing = IdempotencyKey::query()
            ->where('company_id', $companyId)
            ->where('client_mutation_id', $mutationId)
            ->first();

        if ($existing === null) {
            return $this->inProgress();
        }

        if ($existing->endpoint !== $endpoint || ! hash_equals($existing->request_hash, $hash)) {
            throw ApiErrorException::translated(409, 'idempotency.key_reused', 'idempotency.key_reused');
        }

        if ($existing->status === 'completed') {
            return $this->replay($existing);
        }

        $cutoff = Carbon::now()->subSeconds(self::LOCK_TTL_SECONDS);
        $taken = DB::table('idempotency_keys')
            ->where('id', $existing->id)
            ->where('status', 'processing')
            ->where(fn ($query) => $query->whereNull('locked_at')->orWhere('locked_at', '<', $cutoff))
            ->update([
                'claim_token' => $token,
                'locked_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

        if ($taken !== 1) {
            return $this->inProgress();
        }

        $existing->forceFill(['claim_token' => $token]);

        return $existing;
    }

    private function replay(IdempotencyKey $existing): Response
    {
        $status = (int) $existing->response_code;

        if ($existing->response_body === null) {
            $response = response('', $status);

            if ($existing->response_content_type !== null) {
                $response->headers->set('Content-Type', $existing->response_content_type);
            }
        } else {
            $response = response()->json($existing->response_body, $status);
        }

        $response->headers->set(self::REPLAY_HEADER, 'true');

        return $response;
    }

    private function releaseClaim(int $id, string $token): void
    {
        DB::table('idempotency_keys')
            ->where('id', $id)
            ->where('claim_token', $token)
            ->where('status', 'processing')
            ->delete();
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === self::SQLSTATE_INTEGRITY && $driverCode === self::MYSQL_DUPLICATE_KEY;
    }

    private function isJsonBody(Response $response): bool
    {
        if ($response->getStatusCode() === 204) {
            return false;
        }

        $contentType = (string) $response->headers->get('Content-Type');

        if (! str_contains(strtolower($contentType), 'json')) {
            return false;
        }

        return is_array($this->decodeBody($response));
    }

    private function inProgress(int $retryAfter = 1): Response
    {
        $error = ApiErrorException::translated(409, 'idempotency.in_progress', 'idempotency.in_progress');

        return $error->render()->header('Retry-After', (string) max($retryAfter, 1));
    }

    private function requestHash(string $scope, Request $request): string
    {
        $payload = $this->canonicalize($request->except(['_token']));

        return hash('sha256', $scope . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $normalized = array_map(fn ($item) => $this->canonicalize($item), $value);

        if (! array_is_list($normalized)) {
            ksort($normalized);
        }

        return $normalized;
    }

    /**
     * @return array<mixed>|null
     */
    private function decodeBody(Response $response): ?array
    {
        $content = $response->getContent();

        if ($content === false || $content === '') {
            return null;
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : null;
    }
}

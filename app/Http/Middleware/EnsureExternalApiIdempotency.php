<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorException;
use App\Models\ApiKey;
use App\Models\IdempotencyKey;
use App\Support\Idempotency\IdempotencyKeyStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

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

    public const REPLAY_HEADER = IdempotencyKeyStore::REPLAY_HEADER;

    public const MAX_KEY_LENGTH = 128;

    public const LOCK_TTL_SECONDS = IdempotencyKeyStore::LOCK_TTL_SECONDS;

    public function __construct(private readonly IdempotencyKeyStore $store) {}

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
        $hash = $this->store->requestHash($scope, $request);

        $claim = $this->store->claim(
            $companyId,
            null,
            $mutationId,
            $endpoint,
            $hash,
            function (IdempotencyKey $existing) use ($endpoint, $hash): void {
                if ($existing->endpoint !== $endpoint || ! hash_equals($existing->request_hash, $hash)) {
                    throw ApiErrorException::translated(409, 'idempotency.key_reused', 'idempotency.key_reused');
                }
            },
        );

        if ($claim instanceof Response) {
            return $claim;
        }

        return $this->store->execute($claim, $request, $next);
    }
}

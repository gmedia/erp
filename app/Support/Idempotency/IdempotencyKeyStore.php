<?php

namespace App\Support\Idempotency;

use App\Exceptions\ApiErrorException;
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
 * Penyimpanan bersama klaim idempotensi mutasi pada tabel `idempotency_keys`.
 *
 * Dipakai oleh middleware `idempotent` (sesi pengguna) dan `external.idempotent` (API key
 * eksternal v1, Issue #2306). Perbedaan cakupan kunci, validasi header, dan kode galat tetap
 * di masing-masing middleware; operasi klaim atomik, replay, fencing, dan hash kanonik ada di sini.
 */
class IdempotencyKeyStore
{
    public const REPLAY_HEADER = 'Idempotent-Replayed';

    /** Klaim `processing` yang melewati TTL ini dianggap ditinggalkan proses yang crash. */
    public const LOCK_TTL_SECONDS = 300;

    /** SQLSTATE integrity constraint violation; MySQL/MariaDB duplicate-key = 1062. */
    private const SQLSTATE_INTEGRITY = '23000';

    private const MYSQL_DUPLICATE_KEY = 1062;

    /**
     * Kembalikan `Response` bila permintaan harus dijawab tanpa eksekusi (replay / 409 / 422),
     * atau baris `IdempotencyKey` ber-status `processing` yang sudah diklaim atomik untuk dieksekusi.
     *
     * Race-safety: insert di-unique `(company_id, client_mutation_id)`. Hanya duplicate-key yang
     * dianggap "sudah ada"; galat DB lain dilempar ulang. Klaim basi diambil alih dengan UPDATE
     * bersyarat ber-cutoff + token baru; hanya satu pemanggil menang.
     *
     * @param  callable(IdempotencyKey): void  $assertCompatible
     */
    public function claim(
        int $companyId,
        ?int $userId,
        string $clientMutationId,
        string $endpoint,
        string $hash,
        callable $assertCompatible,
    ): Response|IdempotencyKey {
        $token = (string) Str::ulid();

        try {
            return IdempotencyKey::query()->create([
                'company_id' => $companyId,
                'user_id' => $userId,
                'client_mutation_id' => $clientMutationId,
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
            ->where('client_mutation_id', $clientMutationId)
            ->first();

        if ($existing === null) {
            return $this->inProgress();
        }

        $assertCompatible($existing);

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

        // Pakai token yang kita tulis sendiri, bukan hasil baca ulang (balapan dengan pengambil lain).
        $existing->forceFill(['claim_token' => $token]);

        return $existing;
    }

    /**
     * Jalankan controller di bawah klaim `processing`: klaim dilepas bila controller melempar
     * exception atau respons non-2xx, dan ditandai `completed` untuk respons 2xx. Bila klaim
     * sudah diambil alih (kita basi), respons tetap dikembalikan apa adanya; mutasi sudah terjadi.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function execute(IdempotencyKey $claim, Request $request, Closure $next): Response
    {
        $token = $claim->claim_token;

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->releaseClaim($claim->id, $token);

            throw $exception;
        }

        if ($response->isSuccessful()) {
            $this->complete($claim, $token, $response);

            return $response;
        }

        $this->releaseClaim($claim->id, $token);

        return $response;
    }

    /**
     * Tandai klaim selesai untuk respons 2xx dan pasang header replay false.
     */
    public function complete(IdempotencyKey $claim, string $token, Response $response): void
    {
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
    }

    /** Hapus klaim kita saja (fencing: token harus cocok). */
    public function releaseClaim(int $id, string $token): void
    {
        DB::table('idempotency_keys')
            ->where('id', $id)
            ->where('claim_token', $token)
            ->where('status', 'processing')
            ->delete();
    }

    /**
     * Hash SHA-256 atas scope + body JSON kanonik. Kunci objek diurutkan rekursif agar urutan
     * field di klien tidak mengubah hash.
     */
    public function requestHash(string $scope, Request $request): string
    {
        $payload = $this->canonicalize($request->except(['_token']));

        return hash('sha256', $scope . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Replay respons tersimpan. Status dan content type dikembalikan apa adanya. Bila tidak ada body
     * JSON tersimpan (204 / non-JSON), replay berbody kosong: controller TIDAK dijalankan ulang.
     */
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

    private function isDuplicateKey(QueryException $exception): bool
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === self::SQLSTATE_INTEGRITY && $driverCode === self::MYSQL_DUPLICATE_KEY;
    }

    /** Body dianggap JSON bila content type json dan body ter-decode menjadi array. */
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

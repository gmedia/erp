<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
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
 * Idempotensi mutasi opt-in (T5C2-PR1, #1368).
 *
 * Aktif hanya bila klien mengirim header `Idempotency-Key` (ULID, 26 karakter). Tanpa header,
 * middleware ini tidak melakukan apa pun, sehingga endpoint yang ada tidak berubah perilakunya.
 *
 * Semantik:
 * - Kunci baru: baris `processing` diklaim (insert unik) dengan `claim_token` baru, controller
 *   dijalankan, lalu baris menjadi `completed` hanya bila `claim_token` masih milik kita.
 *   Respons non-2xx tidak disimpan; klaim dilepas (hapus bersyarat token) sehingga klien boleh
 *   mencoba ulang dengan kunci sama. Respons 2xx (JSON, 204, atau non-JSON) selalu menjadi `completed`.
 * - Kunci sama + pemilik sama + endpoint sama + payload sama + `completed`: respons tersimpan
 *   di-replay, controller TIDAK dijalankan, ditandai `Idempotent-Replayed: true`.
 * - Kunci sama tetapi pemilik, endpoint, atau payload berbeda: 422 `idempotency.payload_mismatch`
 *   (seragam; respons pengguna lain tidak pernah dibocorkan).
 * - Kunci sama + `processing` masih baru (< LOCK_TTL_SECONDS): 409 `idempotency.in_progress`.
 * - `processing` lebih tua dari TTL dianggap crash: diambil alih dengan token baru secara atomik.
 *   Pemilik lama yang terlambat kehilangan hak tulis karena token-nya tidak cocok lagi (fencing).
 * - Cakupan unik: `(company_id, client_mutation_id)`. Perusahaan lain tidak pernah melihat baris ini.
 *   `user_id` disimpan dan ikut dalam hash, bukan dalam kunci unik, supaya pengguna kedua dengan
 *   kunci sama tidak bisa membuat baris kedua yang lalu mengeksekusi mutasi.
 * - Respons 2xx disimpan untuk replay dengan status + content type asli. Body JSON disimpan; untuk
 *   204 / non-JSON `response_body` null dan replay berbody kosong. Controller tidak pernah dijalankan
 *   dua kali untuk kunci yang sudah sukses.
 *
 * Batasan (at-least-once di celah crash): mutasi bisnis dan penandaan `completed` tidak berada dalam
 * satu transaksi lintas middleware. Bila proses mati setelah controller commit tetapi sebelum baris
 * ditandai `completed`, baris tertinggal `processing` dan klaim basi bisa mengeksekusi ulang setelah
 * LOCK_TTL. Mitigasi: PR2 membungkus mutasi per fitur agar commit bisnis dan penandaan terjadi bersama.
 *
 * Hash = sha256 dari user_id + endpoint + JSON kanonik (kunci diurutkan rekursif) body.
 * Berkas upload tidak didukung di jalur ini (body multipart dihash dari input non-file saja).
 */
class EnsureIdempotentMutation
{
    public const HEADER = 'Idempotency-Key';

    public const REPLAY_HEADER = 'Idempotent-Replayed';

    /** Klaim `processing` yang melewati TTL ini dianggap ditinggalkan proses yang crash. */
    public const LOCK_TTL_SECONDS = 300;

    /** SQLSTATE integrity constraint violation; MySQL/MariaDB duplicate-key = 1062. */
    private const SQLSTATE_INTEGRITY = '23000';

    private const MYSQL_DUPLICATE_KEY = 1062;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $raw = $request->header(self::HEADER);

        if ($raw === null) {
            return $next($request);
        }

        $key = strtolower(trim((string) $raw));

        if (! Str::isUlid($key)) {
            throw ApiErrorException::translated(422, 'idempotency.invalid_key', 'idempotency.invalid_key');
        }

        $companyId = $this->companyIdFor($request);
        if ($companyId === null) {
            // Tanpa konteks perusahaan tidak ada cakupan unik yang aman.
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $userId = $request->user()?->getAuthIdentifier();
        $userId = is_int($userId) || is_string($userId) ? (int) $userId : null;

        $hash = $this->requestHash($request, $userId);
        $routeUri = $request->route()?->uri() ?? $request->path();
        $endpoint = Str::limit($request->method() . ' ' . $routeUri, 120, '');

        $claim = $this->claimOrReplay($companyId, $userId, $key, $endpoint, $hash);

        // Kunci sudah completed / sedang diproses / payload berbeda: jawab tanpa menjalankan controller.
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
            // Mutasi sudah dieksekusi: klaim WAJIB dipertahankan sebagai `completed` agar retry dengan
            // kunci sama tidak mengeksekusi ulang. Body JSON disimpan bila ada; 204/non-JSON disimpan
            // dengan response_body null dan content type apa adanya (replay mengembalikan status + kosong).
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

            // Bila klaim sudah diambil alih (kita basi), respons ini tetap dikembalikan apa adanya:
            // mutasi sudah terjadi, dan pengambil-alih berikutnya yang akan menyelesaikan barisnya.
            $response->headers->set(self::REPLAY_HEADER, 'false');

            return $response;
        }

        $this->releaseClaim($claim->id, $token);

        return $response;
    }

    /**
     * Kembalikan `Response` bila permintaan harus dijawab tanpa eksekusi (replay / 409 / 422),
     * atau baris `IdempotencyKey` ber-status `processing` yang sudah diklaim atomik untuk dieksekusi.
     *
     * Race-safety: insert di-unique `(company_id, client_mutation_id)`. Hanya duplicate-key yang
     * dianggap "sudah ada"; galat DB lain dilempar ulang. Klaim basi diambil alih dengan UPDATE
     * bersyarat ber-cutoff + token baru; hanya satu pemanggil menang.
     */
    private function claimOrReplay(int $companyId, ?int $userId, string $key, string $endpoint, string $hash): Response|IdempotencyKey
    {
        $token = (string) Str::ulid();

        try {
            return IdempotencyKey::query()->create([
                'company_id' => $companyId,
                'user_id' => $userId,
                'client_mutation_id' => $key,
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
            ->where('client_mutation_id', $key)
            ->first();

        if ($existing === null) {
            return $this->inProgress();
        }

        // Pemilik, endpoint, atau payload berbeda: jawaban seragam tanpa membocorkan respons lain.
        if ($existing->user_id !== $userId
            || $existing->endpoint !== $endpoint
            || ! hash_equals($existing->request_hash, $hash)) {
            throw ApiErrorException::translated(422, 'idempotency.payload_mismatch', 'idempotency.payload_mismatch');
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
            // Masih diproses pemanggil lain (belum kedaluwarsa), atau kalah balapan ambil-alih.
            return $this->inProgress();
        }

        // Pakai token yang kita tulis sendiri, bukan hasil baca ulang (balapan dengan pengambil lain).
        $existing->forceFill(['claim_token' => $token]);

        return $existing;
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

    /** Hapus klaim kita saja (fencing: token harus cocok). */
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

    private function companyIdFor(Request $request): ?int
    {
        $attribute = $request->attributes->get(CompanyScopeResolver::ATTRIBUTE);

        return is_int($attribute) ? $attribute : null;
    }

    /**
     * Hash SHA-256 atas user + endpoint (method + path) + body JSON kanonik. Kunci objek diurutkan
     * rekursif agar urutan field di klien tidak mengubah hash.
     */
    private function requestHash(Request $request, ?int $userId): string
    {
        $payload = $this->canonicalize($request->except(['_token']));
        $scope = ($userId ?? 'anon') . ' ' . $request->method() . ' ' . $request->path();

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

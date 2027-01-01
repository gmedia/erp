<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\IdempotencyKey;
use App\Support\Idempotency\IdempotencyKeyStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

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

    public const REPLAY_HEADER = IdempotencyKeyStore::REPLAY_HEADER;

    /** Klaim `processing` yang melewati TTL ini dianggap ditinggalkan proses yang crash. */
    public const LOCK_TTL_SECONDS = IdempotencyKeyStore::LOCK_TTL_SECONDS;

    public function __construct(private readonly IdempotencyKeyStore $store) {}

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

        $scope = ($userId ?? 'anon') . ' ' . $request->method() . ' ' . $request->path();
        $hash = $this->store->requestHash($scope, $request);
        $routeUri = $request->route()?->uri() ?? $request->path();
        $endpoint = Str::limit($request->method() . ' ' . $routeUri, 120, '');

        $claim = $this->store->claim(
            $companyId,
            $userId,
            $key,
            $endpoint,
            $hash,
            function (IdempotencyKey $existing) use ($userId, $endpoint, $hash): void {
                // Pemilik, endpoint, atau payload berbeda: jawaban seragam tanpa membocorkan respons lain.
                if ($existing->user_id !== $userId
                    || $existing->endpoint !== $endpoint
                    || ! hash_equals($existing->request_hash, $hash)) {
                    throw ApiErrorException::translated(422, 'idempotency.payload_mismatch', 'idempotency.payload_mismatch');
                }
            },
        );

        // Kunci sudah completed / sedang diproses / payload berbeda: jawab tanpa menjalankan controller.
        if ($claim instanceof Response) {
            return $claim;
        }

        return $this->store->execute($claim, $request, $next);
    }

    private function companyIdFor(Request $request): ?int
    {
        $attribute = $request->attributes->get(CompanyScopeResolver::ATTRIBUTE);

        return is_int($attribute) ? $attribute : null;
    }
}

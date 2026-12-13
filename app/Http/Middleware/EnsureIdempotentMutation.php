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
 * - Kunci baru: baris `processing` diklaim (insert unik), controller dijalankan, lalu baris menjadi
 *   `completed` dengan status + body respons. Respons 5xx/422/403 tidak disimpan sebagai `completed`;
 *   baris di-hapus (`failed` tidak dipakai untuk replay) sehingga klien boleh mencoba ulang.
 *   Catatan: 4xx yang disengaja (validasi, konflik) juga dihapus agar klien dapat memperbaiki payload
 *   dan memakai kunci yang sama. Respons sukses (2xx) disimpan dan di-replay.
 * - Kunci sama + payload sama + `completed`: respons tersimpan di-replay, controller TIDAK dijalankan,
 *   ditandai header `Idempotent-Replayed: true`.
 * - Kunci sama + payload berbeda: 422 `idempotency.payload_mismatch`.
 * - Kunci sama + `processing` yang masih baru (< LOCK_TTL_SECONDS): 409 `idempotency.in_progress`.
 *   Klien mencoba ulang nanti dengan kunci yang sama.
 * - `processing` yang lebih tua dari TTL dianggap crash: diklaim ulang secara atomik.
 * - Cakupan: `(company_id, client_mutation_id)`. Perusahaan lain tidak pernah melihat baris ini.
 *
 * Batasan (at-least-once di celah crash): mutasi bisnis dan penandaan `completed` tidak berada dalam
 * satu transaksi lintas middleware. Bila proses mati setelah controller commit tetapi sebelum baris
 * ditandai `completed`, baris tertinggal `processing` dan klaim basi bisa mengeksekusi ulang setelah
 * LOCK_TTL. Mitigasi: PR2 membungkus mutasi per fitur agar commit bisnis dan penandaan terjadi bersama.
 *
 * Hash = sha256 dari JSON kanonik (kunci diurutkan rekursif) body + method + path.
 * Berkas upload tidak didukung di jalur ini (body multipart dihash dari input non-file saja).
 */
class EnsureIdempotentMutation
{
    public const HEADER = 'Idempotency-Key';

    public const REPLAY_HEADER = 'Idempotent-Replayed';

    /** Klaim `processing` yang melewati TTL ini dianggap ditinggal proses yang crash. */
    public const LOCK_TTL_SECONDS = 300;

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

        $hash = $this->requestHash($request);
        $routeUri = $request->route()?->uri() ?? $request->path();
        $endpoint = Str::limit($request->method() . ' ' . $routeUri, 120, '');

        $claimed = $this->claimOrReplay($companyId, $key, $endpoint, $hash);

        // Kunci sudah completed / sedang diproses / payload berbeda: jawab tanpa menjalankan controller.
        if ($claimed instanceof Response) {
            return $claimed;
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $claimed->delete();

            throw $exception;
        }

        if ($response->isSuccessful()) {
            $claimed->forceFill([
                'status' => 'completed',
                'response_code' => $response->getStatusCode(),
                'response_body' => $this->decodeBody($response),
                'locked_at' => null,
            ])->save();
            $response->headers->set(self::REPLAY_HEADER, 'false');
        } else {
            // Galat tidak di-cache: klien boleh memperbaiki dan mencoba lagi dengan kunci sama.
            $claimed->delete();
        }

        return $response;
    }

    /**
     * Kembalikan `Response` bila permintaan harus dijawab tanpa eksekusi (replay / 409 / 422),
     * atau baris `IdempotencyKey` ber-status `processing` yang sudah diklaim atomik untuk dieksekusi.
     *
     * Race-safety: insert di-unique `(company_id, client_mutation_id)`. Kalah balapan = pemenang ada.
     * Klaim basi (crash) diambil alih dengan UPDATE bersyarat ber-cutoff; hanya satu pemanggil menang.
     */
    private function claimOrReplay(int $companyId, string $key, string $endpoint, string $hash): Response|IdempotencyKey
    {
        try {
            return IdempotencyKey::query()->create([
                'company_id' => $companyId,
                'client_mutation_id' => $key,
                'endpoint' => $endpoint,
                'request_hash' => $hash,
                'status' => 'processing',
                'locked_at' => Carbon::now(),
            ]);
        } catch (QueryException) {
            // Sudah ada (atau balapan insert): evaluasi baris yang ada di bawah.
        }

        $existing = IdempotencyKey::query()
            ->where('company_id', $companyId)
            ->where('client_mutation_id', $key)
            ->first();

        if ($existing === null) {
            return $this->inProgress();
        }

        if (! hash_equals($existing->request_hash, $hash)) {
            throw ApiErrorException::translated(422, 'idempotency.payload_mismatch', 'idempotency.payload_mismatch');
        }

        if ($existing->status === 'completed') {
            $response = response()->json($existing->response_body ?? [], (int) $existing->response_code);
            $response->headers->set(self::REPLAY_HEADER, 'true');

            return $response;
        }

        $cutoff = Carbon::now()->subSeconds(self::LOCK_TTL_SECONDS);
        $taken = DB::table('idempotency_keys')
            ->where('id', $existing->id)
            ->where('status', 'processing')
            ->where(fn ($query) => $query->whereNull('locked_at')->orWhere('locked_at', '<', $cutoff))
            ->update(['locked_at' => Carbon::now()]);

        if ($taken !== 1) {
            // Masih diproses pemanggil lain (belum kedaluwarsa), atau kalah balapan ambil-alih.
            return $this->inProgress();
        }

        $existing->refresh();

        return $existing;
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
     * Hash SHA-256 atas method + path + body JSON kanonik. Kunci objek diurutkan rekursif
     * agar urutan field di klien tidak mengubah hash.
     */
    private function requestHash(Request $request): string
    {
        $payload = $this->canonicalize($request->except(['_token']));

        return hash('sha256', $request->method() . ' ' . $request->path() . ' ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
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

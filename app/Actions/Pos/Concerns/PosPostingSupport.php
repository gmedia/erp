<?php

namespace App\Actions\Pos\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\PosCashMovement;
use App\Models\Setting;

/**
 * Dukungan bersama action POS native (T6C-POS-PR6, #1255): validasi nominal desimal ketat BCMath,
 * resolusi akun lintas `CoaVersion`, tanggal posting efektif, dan agregasi mutasi kas.
 *
 * Pemakai wajib menyediakan properti `$resolveControlAccount` dan `$resolvePostingDate`
 * (lihat konstruktor tiap action). Tidak ada cast float untuk uang.
 */
trait PosPostingSupport
{
    /** Desimal ketat: tanpa notasi ilmiah, maksimal 16 digit bulat dan 2 desimal. */
    public const AMOUNT_PATTERN = '/\A\d{1,16}(\.\d{1,2})?\z/D';

    /**
     * Normalisasi nominal menjadi string desimal 2 angka; input tidak sah ditolak 422.
     */
    protected function normalizeAmount(mixed $value): string
    {
        if (! is_string($value) || preg_match(self::AMOUNT_PATTERN, $value) !== 1) {
            throw ApiErrorException::translated(422, 'pos.amount_invalid', 'pos.amount_invalid');
        }

        return bcadd($value, '0', 2);
    }

    /**
     * Akun laci/lawan wajib terpetakan sebagai leaf aktif di COA yang berlaku pada tanggal posting.
     */
    protected function resolvePostingAccount(?Account $configured, string $effectivePostingDate): Account
    {
        $resolved = $configured === null
            ? null
            : $this->resolveControlAccount->resolveLeafCounterpart($configured, $effectivePostingDate);

        if ($resolved === null) {
            throw ApiErrorException::translated(422, 'pos.account_mapping_missing', 'pos.account_mapping_missing');
        }

        return $resolved;
    }

    /**
     * Tanggal posting efektif (sadar `PeriodClosing`); null berarti tidak ada periode terbuka.
     */
    protected function effectivePostingDate(int $companyId): string
    {
        return $this->resolvePostingDate->execute(now(), $companyId)
            ?? throw ApiErrorException::translated(422, 'pos.posting_period_unavailable', 'pos.posting_period_unavailable');
    }

    /**
     * Turunan kunci idempoten untuk baris mutasi kas (kolom maks 100 karakter).
     */
    protected function derivedIdempotencyKey(string $base, string $suffix): string
    {
        return substr($base, 0, max(0, 100 - strlen($suffix))) . $suffix;
    }

    /**
     * Total mutasi kas per tipe pada satu shift sebagai string desimal BCMath.
     */
    protected function movementTotal(int $shiftId, string $movementType): string
    {
        $total = PosCashMovement::query()
            ->where('pos_shift_id', $shiftId)
            ->where('movement_type', $movementType)
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->value('total');

        return is_scalar($total) ? bcadd((string) $total, '0', 2) : '0.00';
    }

    /**
     * Nilai ambang selisih kas yang sah (desimal ketat) dari Setting; nilai rusak memakai default.
     */
    protected function varianceThreshold(): string
    {
        $raw = Setting::get('pos_shift_variance_approval_threshold', '50000.00');

        return is_scalar($raw) && ! is_bool($raw) && preg_match(self::AMOUNT_PATTERN, (string) $raw) === 1
            ? bcadd((string) $raw, '0', 2)
            : '50000.00';
    }
}

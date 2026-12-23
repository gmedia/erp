<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Bagian yang sama pada bukti potong PPh 21 pegawai tetap, BPMP dan BPA1 (#1948): identitas, tanggal
 * pemotongan, penulisan angka, dan galat data yang belum lengkap.
 *
 * Pesan galat menyebut cabang dan karyawannya, tetapi tidak pernah memuat NIK, NPWP, atau nominal gaji.
 */
abstract class CoretaxEmployeeSlipDataset
{
    /** Akhiran NITKU kantor pusat: NPWP 16 digit + enam nol, seperti contoh resmi DJP. */
    private const HEAD_OFFICE_SUFFIX = '000000';

    /** Payroll membulatkan PPh 21 ke rupiah penuh per run, sehingga selisih satu rupiah bukan kesalahan. */
    private const ROUNDING_TOLERANCE = '1';

    private const MAX_NAMES_IN_MESSAGE = 5;

    abstract protected function errorCode(): string;

    /**
     * @param  array<string, mixed>  $replace
     */
    protected function incomplete(string $translationKey, array $replace): ApiErrorException
    {
        return ApiErrorException::translated(422, $this->errorCode(), $translationKey, $replace);
    }

    /**
     * @param  Collection<int, covariant array<string, mixed>>  $employees  karyawan yang melanggar pemeriksaan
     * @param  array<string, mixed>  $replace  isian pesan selain `names` dan `count`
     */
    protected function assertNone(string $translationKey, Collection $employees, array $replace = []): void
    {
        if ($employees->isEmpty()) {
            return;
        }

        throw $this->incomplete($translationKey, [
            ...$replace,
            'names' => $employees
                ->take(self::MAX_NAMES_IN_MESSAGE)
                ->map(fn (array $employee): string => "{$employee['name']} ({$employee['employee_code']})")
                ->implode(', '),
            'count' => $employees->count(),
        ]);
    }

    /**
     * Petunjuk DJP meminta NIK pegawai tetap; NPWP 16 digit hanya dipakai bila NIK kosong. NPWP lama 15 digit
     * tidak diterima Coretax.
     *
     * @param  array<string, mixed>  $employee
     */
    protected function tin(array $employee): ?string
    {
        foreach ([$employee['nik'], $employee['npwp']] as $identity) {
            if (preg_match('/\A\d{16}\z/', $identity) === 1) {
                return $identity;
            }
        }

        return null;
    }

    protected function withholderIdtku(Branch $branch): string
    {
        return $branch->nitku_22 ?: $branch->npwp_16 . self::HEAD_OFFICE_SUFFIX;
    }

    /**
     * PPh 21 dipotong pada akhir bulan pembayaran atau terutangnya penghasilan (PP 94/2010 Pasal 15).
     *
     * @param  array<string, mixed>  $employee
     */
    protected function withholdingDate(array $employee): CarbonImmutable
    {
        return CarbonImmutable::createStrict($employee['period_year'], $employee['period_month'], 1)->endOfMonth();
    }

    /**
     * PPh 21 bersih di payroll; negatif bila lebih bayar.
     *
     * @param  array<string, mixed>  $employee
     */
    protected function withheld(array $employee): string
    {
        return bcsub($employee['pph21_withheld'], $employee['pph21_overpaid'], 2);
    }

    /**
     * Apakah PPh yang akan dihitung Coretax dari isi berkas berbeda dari potongan di payroll.
     *
     * @param  array<string, mixed>  $employee
     */
    protected function differsFromWithheld(array $employee, string $coretaxPph21): bool
    {
        $difference = ltrim(bcsub($this->withheld($employee), $coretaxPph21, 2), '-');

        return bccomp($difference, self::ROUNDING_TOLERANCE, 2) === 1;
    }

    /**
     * Angka ditulis tanpa nol di belakang (mis. `40000000`, `0.25`) seperti contoh DJP.
     *
     * @param  string  $decimal  angka dengan bagian desimal, mis. `40000000.00`
     */
    protected function withoutTrailingZeros(string $decimal): string
    {
        return rtrim(rtrim($decimal, '0'), '.');
    }
}

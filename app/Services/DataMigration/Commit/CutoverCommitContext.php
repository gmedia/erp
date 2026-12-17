<?php

namespace App\Services\DataMigration\Commit;

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\FiscalYear;
use App\Services\DataMigration\CutoverAccountResolver;

/**
 * Konteks satu eksekusi commit cutover (T7A-PR4, #1600): perusahaan, pelaku, tanggal cutover, serta akun
 * 39900 + akun kontrol yang dipilih {@see CutoverAccountResolver} untuk versi COA tanggal tersebut.
 *
 * Dibuat per job (bukan diserialisasi) agar resolusi akun selalu mengikuti state basis data saat posting.
 */
final class CutoverCommitContext
{
    private ?int $fiscalYearId = null;

    /**
     * @param  array<string, mixed>  $accounts  keluaran {@see CutoverAccountResolver::context()}
     */
    private function __construct(
        public readonly int $companyId,
        public readonly ?int $userId,
        public readonly string $cutoverDate,
        private readonly array $accounts,
    ) {}

    public static function make(
        CutoverAccountResolver $resolver,
        int $companyId,
        ?int $userId,
        string $cutoverDate,
    ): self {
        return new self($companyId, $userId, $cutoverDate, $resolver->context($cutoverDate));
    }

    public function coaVersionId(): ?int
    {
        $id = $this->accounts['coa_version_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    public function clearing(): Account
    {
        $clearing = $this->accounts['clearing'] ?? null;

        if (! $clearing instanceof Account) {
            throw ApiErrorException::translated(
                422,
                'data_migration.commit_account_missing',
                'data_migration.commit.clearing_account_missing',
            );
        }

        return $clearing;
    }

    public function role(string $role): Account
    {
        $account = $this->accounts['roles'][$role] ?? null;

        if (! $account instanceof Account) {
            throw ApiErrorException::translated(
                422,
                'data_migration.commit_account_missing',
                'data_migration.commit.control_account_missing',
                [
                    'role' => $role,
                    'code' => CutoverAccountResolver::CONTROL_ACCOUNT_CODES[$role] ?? $role,
                ],
            );
        }

        return $account;
    }

    /**
     * Peran kontrol (AR/AP/persediaan/aset tetap) sebuah akun, atau null bila bukan akun kontrol.
     */
    public function roleOfAccount(int $accountId): ?string
    {
        $role = $this->accounts['role_by_account_id'][$accountId] ?? null;

        return is_string($role) ? $role : null;
    }

    /**
     * Tahun fiskal yang memuat tanggal cutover: seluruh jurnal saldo awal dan dokumen terbuka dibukukan di sini.
     */
    public function fiscalYearId(): int
    {
        if ($this->fiscalYearId !== null) {
            return $this->fiscalYearId;
        }

        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $this->cutoverDate)
            ->where('end_date', '>=', $this->cutoverDate)
            ->orderBy('start_date')
            ->orderBy('id')
            ->first();

        if ($fiscalYear === null) {
            throw ApiErrorException::translated(
                422,
                'data_migration.commit_account_missing',
                'data_migration.dry_run.fiscal_year_missing',
                ['date' => $this->cutoverDate],
            );
        }

        return $this->fiscalYearId = (int) $fiscalYear->id;
    }
}

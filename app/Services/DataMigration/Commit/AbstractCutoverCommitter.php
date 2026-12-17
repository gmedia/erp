<?php

namespace App\Services\DataMigration\Commit;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\Concerns\ReadsCutoverPayload;
use App\Services\DataMigration\CutoverAccountResolver;
use Illuminate\Support\Collection;

/**
 * Dasar committer baris staging cutover per entity type (T7A-PR4, #1600).
 *
 * Satu committer memproses satu potongan baris (maks. 500) milik satu batch di dalam transaksi job. Semua angka
 * dibaca lewat {@see ReadsCutoverPayload} yang sama dengan mesin dry-run, sehingga yang diposting identik dengan
 * yang disimulasikan dan lolos gerbang 39900.
 */
abstract class AbstractCutoverCommitter
{
    use ReadsCutoverPayload;

    /**
     * @var array<int, Branch>|null
     */
    private ?array $branches = null;

    public function __construct(
        protected readonly OpeningJournalPoster $journals,
        protected readonly CutoverBatchRecorder $recorder,
        protected readonly CutoverPartnerProvisioner $partners,
        protected readonly CutoverAccountResolver $accounts,
    ) {}

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows  baris committable (belum committed) dari satu batch
     */
    abstract public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void;

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     */
    protected function markCommitted(Collection $rows): void
    {
        MigrationStagingRow::query()
            ->whereIn('id', $rows->pluck('id')->all())
            ->update([
                'status' => MigrationStagingRow::STATUS_COMMITTED,
                'committed_at' => now(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function branchFor(array $payload, CutoverCommitContext $context, MigrationStagingRow $row): Branch
    {
        $this->branches ??= $this->loadBranches($context->companyId);

        $result = $this->resolveBranch($payload, $this->branches);

        if (! $result['ok'] || ! isset($result['branch'])) {
            throw $this->invalidRow($row, 'dry_run.' . ($result['error'] ?? 'invalid_branch'));
        }

        return $result['branch'];
    }

    /**
     * Angka dokumen terbuka (AR/AP): nominal outstanding, kurs historis, dan nilai dasar (mata uang basis).
     *
     * @param  array<string, mixed>  $payload
     * @return array{amount: string, rate: string, base: string, currency: string}
     */
    protected function openDocumentFigures(array $payload, MigrationStagingRow $row): array
    {
        $amount = $this->resolveOpenDocumentAmount($payload);

        if ($amount === null) {
            throw $this->invalidRow($row, 'dry_run.invalid_amount');
        }

        $rate = $this->resolveExchangeRate($payload);

        if ($rate === null) {
            throw $this->invalidRow($row, 'dry_run.invalid_exchange_rate');
        }

        $currency = strtoupper(substr($this->stringValue($payload['currency_code'] ?? null) ?? 'IDR', 0, 3));

        return [
            'amount' => $amount,
            'rate' => $rate,
            'base' => $this->money(bcmul($amount, $rate, 6)),
            'currency' => $currency,
        ];
    }

    /**
     * Tanggal wajib pada baris dokumen terbuka; nilai tidak valid ditolak (422).
     *
     * @param  array<string, mixed>  $payload
     */
    protected function requiredDate(array $payload, string $field, MigrationStagingRow $row): string
    {
        $date = $this->normalizeDate($payload[$field] ?? null);

        if ($date === null) {
            throw $this->invalidRow($row, 'dry_run.required_field', ['field' => $field]);
        }

        return $date;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function requiredString(array $payload, string $field, MigrationStagingRow $row): string
    {
        $value = $this->stringValue($payload[$field] ?? null);

        if ($value === null) {
            throw $this->invalidRow($row, 'dry_run.required_field', ['field' => $field]);
        }

        return $value;
    }

    /**
     * Status dokumen terbuka: lewat jatuh tempo (dibanding hari ini) = overdue, selain itu status buka.
     */
    protected function openDocumentStatus(string $dueDate, string $openStatus): string
    {
        return $dueDate < now()->toDateString() ? 'overdue' : $openStatus;
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    protected function invalidRow(MigrationStagingRow $row, string $reasonKey, array $replace = []): ApiErrorException
    {
        return ApiErrorException::translated(
            422,
            'data_migration.commit_invalid_row',
            'data_migration.commit.invalid_row',
            [
                'row' => (int) $row->row_number,
                'reason' => __('data_migration.' . $reasonKey, $replace),
            ],
        );
    }
}

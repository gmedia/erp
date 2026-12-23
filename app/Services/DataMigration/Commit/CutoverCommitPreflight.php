<?php

namespace App\Services\DataMigration\Commit;

use App\Exceptions\CutoverRejectedException;
use App\Models\Asset;
use App\Models\CustomerInvoice;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\SupplierBill;
use App\Services\DataMigration\Concerns\ReadsCutoverPayload;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Support\Company\CompanyQueryScope;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pra-pemeriksaan murah sebelum commit (T7A-PR4, #1600): nomor faktur/tagihan memiliki indeks unik global dan kode aset
 * unik per perusahaan, sehingga tabrakan (dengan dokumen yang sudah ada atau antar baris batch) harus ditolak 422 di
 * muka, bukan menggagalkan potongan di tengah jalan.
 */
final class CutoverCommitPreflight
{
    use ReadsCutoverPayload;

    private const LOOKUP_CHUNK = 500;

    private const MAX_REPORTED = 25;

    /**
     * @var array<string, array{field: string, label: string}>
     */
    private const UNIQUE_FIELDS = [
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => [
            'field' => 'invoice_number',
            'label' => 'customer_invoices.invoice_number',
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => [
            'field' => 'bill_number',
            'label' => 'supplier_bills.bill_number',
        ],
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS => ['field' => 'asset_code', 'label' => 'assets.asset_code'],
    ];

    /**
     * @param  list<MigrationBatch>  $batches
     */
    public function assertNoCollisions(array $batches): void
    {
        $seen = [];
        $collisions = [];

        foreach ($batches as $batch) {
            $entityType = (string) $batch->entity_type;

            if (! isset(self::UNIQUE_FIELDS[$entityType])) {
                continue;
            }

            ['field' => $field, 'label' => $label] = self::UNIQUE_FIELDS[$entityType];
            $values = [];

            foreach ($this->rowsOf($batch) as $row) {
                $value = $this->stringValue($this->rowPayload($row)[$field] ?? null);

                if ($value === null) {
                    continue;
                }

                $key = mb_strtolower($value);

                if (isset($seen[$entityType][$key])) {
                    $collisions[] = ['column' => $label, 'value' => $value, 'reason' => 'duplicate_in_cutover'];

                    continue;
                }

                $seen[$entityType][$key] = true;
                $values[] = $value;
            }

            foreach (array_chunk($values, self::LOOKUP_CHUNK) as $chunk) {
                foreach ($this->existing($entityType, $chunk, (int) $batch->company_id) as $value) {
                    $collisions[] = ['column' => $label, 'value' => (string) $value, 'reason' => 'already_exists'];
                }
            }
        }

        if ($collisions === []) {
            return;
        }

        throw new CutoverRejectedException(
            'data_migration.commit_duplicate_documents',
            __('data_migration.commit.duplicate_documents', ['count' => count($collisions)]),
            ['collisions' => array_slice($collisions, 0, self::MAX_REPORTED), 'total_collisions' => count($collisions)],
        );
    }

    /**
     * @return iterable<MigrationStagingRow>
     */
    private function rowsOf(MigrationBatch $batch): iterable
    {
        return MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->whereIn('status', [MigrationStagingRow::STATUS_PENDING, MigrationStagingRow::STATUS_VALID])
            ->orderBy('row_number')
            ->cursor();
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function existing(string $entityType, array $values, int $companyId): array
    {
        $lookup = $this->lookupFor($entityType, $companyId);

        return array_values($lookup($values));
    }

    /**
     * @return Closure(list<string>): array<int, string>
     */
    private function lookupFor(string $entityType, int $companyId): Closure
    {
        return match ($entityType) {
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => static fn (array $values): array => (
                CustomerInvoice::query()->whereIn('invoice_number', $values)->pluck('invoice_number')->all()
            ),
            MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => static fn (array $values): array => SupplierBill::query()
                ->whereIn('bill_number', $values)->pluck('bill_number')->all(),
            default => static fn (array $values): array => Asset::query()->withTrashed()
                ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
                ->whereIn('asset_code', $values)->pluck('asset_code')->all(),
        };
    }
}

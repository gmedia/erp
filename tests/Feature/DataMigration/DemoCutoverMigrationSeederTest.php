<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\Supplier;
use App\Models\SupplierBill;
use Database\Seeders\DemoCutoverMigrationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('data-migration');

// Seed is shared across this file's tests; reset migration state so the next file re-migrates.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

beforeEach(function (): void {
    Storage::fake(PromoteChunkedUploadAction::diskFor('migration_cutover_spreadsheet'));
});

/**
 * @return array<int, array{debit: string, credit: string}>
 */
function dcmsPrimaryLedger(int $companyId): array
{
    return DB::table('journal_entry_lines')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.company_id', $companyId)
        ->groupBy('journal_entry_lines.account_id')
        ->orderBy('journal_entry_lines.account_id')
        ->selectRaw('journal_entry_lines.account_id as account_id, SUM(journal_entry_lines.debit) as debit, SUM(journal_entry_lines.credit) as credit')
        ->get()
        ->mapWithKeys(fn (object $row): array => [
            (int) $row->account_id => ['debit' => (string) $row->debit, 'credit' => (string) $row->credit],
        ])
        ->all();
}

/**
 * @return array<string, int>
 */
function dcmsCounts(): array
{
    return [
        'companies' => Company::query()->count(),
        'branches' => Branch::query()->count(),
        'batches' => MigrationBatch::query()->count(),
        'staging_rows' => MigrationStagingRow::query()->count(),
        'batch_records' => DB::table('migration_batch_records')->count(),
        'journal_entries' => JournalEntry::query()->count(),
        'journal_entry_lines' => DB::table('journal_entry_lines')->count(),
        'customers' => Customer::query()->count(),
        'suppliers' => Supplier::query()->count(),
        'customer_invoices' => CustomerInvoice::query()->count(),
        'supplier_bills' => SupplierBill::query()->count(),
        'document_sequences' => DB::table('document_sequences')->count(),
    ];
}

function dcmsBatch(Company $company, string $key): MigrationBatch
{
    return MigrationBatch::query()
        ->where('company_id', $company->id)
        ->where('metadata->' . DemoCutoverMigrationSeeder::DEMO_KEY, $key)
        ->firstOrFail();
}

describe('DemoCutoverMigrationSeeder opt-in', function () {
    it('is not wired into DatabaseSeeder, so the default seed stays single-company', function () {
        expect(File::get(database_path('seeders/DatabaseSeeder.php')))->not->toContain('DemoCutoverMigrationSeeder')
            ->and(Company::query()->count())->toBe(1)
            ->and(MigrationBatch::query()->count())->toBe(0);
    });

    it('seeds a secondary company with a batch in every workflow stage and leaves the primary ledger untouched', function () {
        $primary = Company::query()->where('is_default', true)->firstOrFail();
        $ledgerBefore = dcmsPrimaryLedger($primary->id);
        $primaryJournals = JournalEntry::query()->where('company_id', $primary->id)->count();

        $this->seed(DemoCutoverMigrationSeeder::class);

        $company = Company::query()->where('code', DemoCutoverMigrationSeeder::COMPANY_CODE)->firstOrFail();

        expect($company->name)->toBe('PT Sinar Mitra Lestari')
            ->and($company->is_default)->toBeFalse()
            ->and($company->id)->not->toBe($primary->id)
            ->and(Company::query()->where('is_default', true)->count())->toBe(1)
            ->and(Branch::query()->where('company_id', $company->id)->pluck('name')->sort()->values()->all())
            ->toBe([DemoCutoverMigrationSeeder::BRANCH_SIDOARJO, DemoCutoverMigrationSeeder::BRANCH_HQ]);

        $batches = MigrationBatch::query()->where('company_id', $company->id)->orderBy('id')->get();

        expect($batches)->toHaveCount(12)
            ->and($batches->countBy('status')->all())->toEqual([
                'rolled_back' => 1,
                'committed' => 5,
                'staged' => 1,
                'dry_run_failed' => 1,
                'validated' => 2,
                'failed' => 1,
                'draft' => 1,
            ])
            ->and(MigrationBatch::query()->where('company_id', '!=', $company->id)->count())->toBe(0);

        // Primary company: no new journals and identical per-account debit/credit totals.
        expect(JournalEntry::query()->where('company_id', $primary->id)->count())->toBe($primaryJournals)
            ->and(dcmsPrimaryLedger($primary->id))->toBe($ledgerBefore);

        // Every source file exists on the private disk, so pre-commit demo batches can be re-staged from the UI.
        $disk = PromoteChunkedUploadAction::diskFor('migration_cutover_spreadsheet');

        foreach ($batches as $batch) {
            expect(Storage::disk($disk)->exists((string) $batch->source_path))->toBeTrue("source file missing for {$batch->name}")
                ->and($batch->source_hash)->not->toBeNull();
        }
    });

    it('commits the financial set so opening journals balance and 39900 nets to zero in every branch', function () {
        $this->seed(DemoCutoverMigrationSeeder::class);

        $company = Company::query()->where('code', DemoCutoverMigrationSeeder::COMPANY_CODE)->firstOrFail();
        $branchIds = Branch::query()->where('company_id', $company->id)->pluck('id', 'name');
        $clearing = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
            ->where('journal_entries.company_id', $company->id)
            ->where('journal_entries.status', 'posted')
            ->where('accounts.code', '39900')
            ->groupBy('journal_entry_lines.branch_id')
            ->selectRaw('journal_entry_lines.branch_id as branch_id, SUM(journal_entry_lines.debit - journal_entry_lines.credit) as net')
            ->pluck('net', 'branch_id');

        expect($clearing)->not->toBeEmpty();

        foreach ($clearing as $net) {
            expect(bcadd((string) $net, '0', 2))->toBe('0.00');
        }

        $journals = JournalEntry::query()->where('company_id', $company->id)->where('journal_type', 'opening')->get();

        expect($journals)->not->toBeEmpty();

        foreach ($journals as $journal) {
            $totals = DB::table('journal_entry_lines')->where('journal_entry_id', $journal->id)
                ->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->first();

            expect(bcsub((string) $totals->debit, (string) $totals->credit, 2))->toBe('0.00');
        }

        $receivables = CustomerInvoice::query()->where('company_id', $company->id)
            ->selectRaw('branch_id, SUM(amount_due) as due')->groupBy('branch_id')->pluck('due', 'branch_id');
        $payables = SupplierBill::query()->where('company_id', $company->id)
            ->selectRaw('branch_id, SUM(amount_due) as due')->groupBy('branch_id')->pluck('due', 'branch_id');

        expect(CustomerInvoice::query()->where('company_id', $company->id)->count())->toBe(8)
            ->and(SupplierBill::query()->where('company_id', $company->id)->count())->toBe(6)
            ->and(bcadd((string) $receivables[$branchIds[DemoCutoverMigrationSeeder::BRANCH_HQ]], '0', 2))->toBe('684500000.00')
            ->and(bcadd((string) $receivables[$branchIds[DemoCutoverMigrationSeeder::BRANCH_SIDOARJO]], '0', 2))->toBe('295300000.00')
            ->and(bcadd((string) $payables[$branchIds[DemoCutoverMigrationSeeder::BRANCH_HQ]], '0', 2))->toBe('412750000.00')
            ->and(bcadd((string) $payables[$branchIds[DemoCutoverMigrationSeeder::BRANCH_SIDOARJO]], '0', 2))->toBe('188400000.00')
            ->and(Customer::query()->where('company_id', $company->id)->count())->toBe(6)
            ->and(Supplier::query()->where('company_id', $company->id)->count())->toBe(4)
            ->and(CustomerInvoice::query()->where('company_id', $company->id)->pluck('invoice_number')->every(
                fn (string $number): bool => preg_match('/^SI\.\d{4}\.\d{2}\.\d{5}$/', $number) === 1,
            ))->toBeTrue();
    });

    it('covers the edge stages with realistic, source-consistent data', function () {
        $this->seed(DemoCutoverMigrationSeeder::class);

        $company = Company::query()->where('code', DemoCutoverMigrationSeeder::COMPANY_CODE)->firstOrFail();

        $rolledBack = dcmsBatch($company, 'suppliers-first-upload');
        expect($rolledBack->status)->toBe('rolled_back')
            ->and($rolledBack->rolled_back_at)->not->toBeNull()
            ->and(Supplier::query()->where('name', 'PT Logam Persada Mulia')->exists())->toBeFalse();

        $products = dcmsBatch($company, 'products');
        $invalid = MigrationStagingRow::query()->where('migration_batch_id', $products->id)->where('status', 'invalid')->get();
        expect($products->status)->toBe('staged')
            ->and($products->valid_rows)->toBe(5)
            ->and($products->invalid_rows)->toBe(1)
            ->and($invalid)->toHaveCount(1)
            ->and(array_keys($invalid->first()->errors))->toBe(['name']);

        $inventory = dcmsBatch($company, 'inventory-open');
        expect($inventory->status)->toBe('dry_run_failed')
            ->and($inventory->dry_run_report['commit_ready'])->toBeFalse()
            ->and($inventory->dry_run_report['blocking_reasons'])->not->toBeEmpty();

        foreach (['gl-fixed-assets', 'fixed-assets'] as $key) {
            $validated = dcmsBatch($company, $key);

            expect($validated->status)->toBe('validated')
                ->and($validated->dry_run_report['commit_ready'])->toBeTrue()
                ->and($validated->dry_run_report['is_balanced'])->toBeTrue()
                ->and(collect($validated->dry_run_report['clearing_39900_summary'])->every(fn (array $row): bool => $row['is_zero']))->toBeTrue();
        }

        $failed = dcmsBatch($company, 'products-first-upload');
        expect($failed->status)->toBe('failed')
            ->and($failed->metadata['commit_failure']['compensated'])->toBeTrue()
            ->and($failed->metadata['commit_failure']['message'])->not->toBe('');

        $draft = dcmsBatch($company, 'customers-sidoarjo');
        expect($draft->status)->toBe('draft')
            ->and($draft->detected_headers)->not->toBeEmpty()
            ->and($draft->column_mapping)->toHaveKey('customer_code')
            ->and(MigrationStagingRow::query()->where('migration_batch_id', $draft->id)->count())->toBe(0);
    });

    it('is idempotent: a second run adds no rows and keeps every batch stage', function () {
        $this->seed(DemoCutoverMigrationSeeder::class);

        $company = Company::query()->where('code', DemoCutoverMigrationSeeder::COMPANY_CODE)->firstOrFail();
        $first = dcmsCounts();
        $statuses = MigrationBatch::query()->where('company_id', $company->id)->orderBy('id')->pluck('status', 'ulid')->all();
        $numbers = CustomerInvoice::query()->where('company_id', $company->id)->orderBy('id')->pluck('invoice_number')->all();

        $this->seed(DemoCutoverMigrationSeeder::class);

        expect(dcmsCounts())->toBe($first)
            ->and(MigrationBatch::query()->where('company_id', $company->id)->orderBy('id')->pluck('status', 'ulid')->all())->toBe($statuses)
            ->and(CustomerInvoice::query()->where('company_id', $company->id)->orderBy('id')->pluck('invoice_number')->all())->toBe($numbers);
    });

    it('skips with a warning instead of failing when no fiscal year is open', function () {
        FiscalYear::query()->update(['status' => 'closed']);

        $this->seed(DemoCutoverMigrationSeeder::class);

        expect(Company::query()->where('code', DemoCutoverMigrationSeeder::COMPANY_CODE)->exists())->toBeFalse()
            ->and(MigrationBatch::query()->count())->toBe(0);
    });

    it('keeps seeded data, UI strings, and the user guide brand-neutral and free of placeholder words', function () {
        $this->seed(DemoCutoverMigrationSeeder::class);

        $company = Company::query()->where('code', DemoCutoverMigrationSeeder::COMPANY_CODE)->firstOrFail();
        $visible = [
            $company->name,
            Branch::query()->where('company_id', $company->id)->pluck('name')->implode(' '),
            MigrationBatch::query()->where('company_id', $company->id)->pluck('name')->implode(' '),
            MigrationBatch::query()->where('company_id', $company->id)->pluck('source_filename')->implode(' '),
            json_encode(MigrationStagingRow::query()->where('company_id', $company->id)->pluck('payload')->all()),
            Customer::query()->where('company_id', $company->id)->get(['name', 'email', 'address'])->toJson(),
            Supplier::query()->where('company_id', $company->id)->get(['name', 'email', 'address'])->toJson(),
            CustomerInvoice::query()->where('company_id', $company->id)->pluck('notes')->implode(' '),
        ];

        foreach (['en', 'id'] as $locale) {
            $keys = json_decode((string) file_get_contents(lang_path("{$locale}/data_migration.json")), true, 512, JSON_THROW_ON_ERROR);
            $visible[] = implode(' ', array_values(array_filter(
                $keys,
                fn (string $key): bool => str_starts_with($key, 'data_migration.ui.'),
                ARRAY_FILTER_USE_KEY,
            )));
        }

        $visible[] = File::get(base_path('docs/user-guide-data-migration.md'));
        $visible[] = File::get(database_path('seeders/DemoCutoverMigrationSeeder.php'));

        foreach ($visible as $text) {
            expect((string) $text)->not->toMatch('/\b(sample|dummy|lorem|contoh|test)\b/i')
                ->and((string) $text)->not->toMatch('/gmedia/i');
        }

        $sources = array_merge(
            glob(resource_path('js/components/data-migration/*')) ?: [],
            glob(resource_path('js/pages/settings/data-migration/*')) ?: [],
            [
                resource_path('js/hooks/useDataMigration.ts'),
                resource_path('js/types/data-migration.ts'),
                resource_path('js/route-modules/modules/data-migration.tsx'),
                database_path('seeders/menus/data-migration.php'),
            ],
        );

        expect($sources)->not->toBeEmpty();

        foreach ($sources as $file) {
            expect(File::get($file))->not->toMatch('/gmedia/i');
        }
    });
});

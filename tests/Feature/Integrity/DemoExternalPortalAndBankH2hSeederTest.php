<?php

use App\Models\ApDisbursementBatch;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\PjapConfig;
use App\Models\PortalAccount;
use App\Support\ExportStorage;
use Database\Seeders\DemoExternalPortalAndBankH2hSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('portal-banking-seeder');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

function pbhSeederCounts(): array
{
    return [
        'portal_accounts' => PortalAccount::query()->count(),
        'bank_reconciliation_rules' => BankReconciliationRule::query()->count(),
        'bank_statement_imports' => BankStatementImport::query()->count(),
        'bank_statement_lines' => BankStatementLine::query()->count(),
        'ap_disbursement_batches' => ApDisbursementBatch::query()->count(),
        'pjap_configs' => PjapConfig::query()->count(),
    ];
}

test('mengisi akun portal aktif dan nonaktif untuk pelanggan dan pemasok', function () {
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();

    expect($company->portal_enabled)->toBeTrue();

    $accounts = PortalAccount::query()
        ->where('company_id', $company->id)
        ->get();

    expect($accounts)->toHaveCount(4)
        ->and($accounts->where('portal_type', PortalAccount::TYPE_CUSTOMER)->where('is_active', true))->toHaveCount(1)
        ->and($accounts->where('portal_type', PortalAccount::TYPE_CUSTOMER)->where('is_active', false))->toHaveCount(1)
        ->and($accounts->where('portal_type', PortalAccount::TYPE_SUPPLIER)->where('is_active', true))->toHaveCount(1)
        ->and($accounts->where('portal_type', PortalAccount::TYPE_SUPPLIER)->where('is_active', false))->toHaveCount(1);

    foreach ($accounts as $account) {
        if ($account->portal_type === PortalAccount::TYPE_CUSTOMER) {
            expect($account->customer_id)->not->toBeNull()
                ->and($account->supplier_id)->toBeNull()
                ->and($account->customer?->company_id)->toBe($company->id);
        } else {
            expect($account->supplier_id)->not->toBeNull()
                ->and($account->customer_id)->toBeNull()
                ->and($account->supplier?->company_id)->toBe($company->id);
        }
    }
});

test('mengisi aturan, impor mutasi, batch H2H, dan konfigurasi PJAP nonaktif', function () {
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();

    expect(BankReconciliationRule::query()->where('company_id', $company->id)->where('is_active', true)->count())
        ->toBeGreaterThanOrEqual(2)
        ->and(BankReconciliationRule::query()->where('company_id', $company->id)->where('is_active', false)->count())
        ->toBeGreaterThanOrEqual(1);

    $import = BankStatementImport::query()->where('company_id', $company->id)->firstOrFail();

    expect($import->imported_rows_count)->toBeGreaterThanOrEqual(3)
        ->and($import->lines()->where('match_status', BankStatementLine::MATCH_STATUS_MATCHED)->exists())->toBeTrue()
        ->and($import->lines()->where('match_status', BankStatementLine::MATCH_STATUS_PROPOSED)->exists())->toBeTrue()
        ->and($import->lines()->where('match_status', BankStatementLine::MATCH_STATUS_MATCHED)->whereNotNull('matched_journal_entry_line_id')->exists())->toBeTrue()
        ->and(Storage::disk(ExportStorage::privateDiskName())->exists($import->file_path))->toBeTrue();

    $exported = ApDisbursementBatch::query()
        ->where('company_id', $company->id)
        ->where('status', ApDisbursementBatch::STATUS_EXPORTED)
        ->firstOrFail();
    $draft = ApDisbursementBatch::query()
        ->where('company_id', $company->id)
        ->where('status', ApDisbursementBatch::STATUS_DRAFT)
        ->firstOrFail();

    expect($exported->prepared_by_user_id)->not->toBe($exported->approved_by_user_id)
        ->and($exported->approved_at)->not->toBeNull()
        ->and($exported->file_sha256)->toHaveLength(64)
        ->and($exported->items()->count())->toBeGreaterThanOrEqual(2)
        ->and($draft->approved_by_user_id)->toBeNull()
        ->and($draft->items()->count())->toBeGreaterThanOrEqual(1);

    $pjap = PjapConfig::query()->where('company_id', $company->id)->firstOrFail();

    expect($pjap->is_active)->toBeFalse()
        ->and($pjap->driver)->toBe(PjapConfig::DRIVER_GENERIC_HTTPS);
});

test('tidak mengaktifkan portal pada perusahaan lain', function () {
    $secondary = Company::factory()->create([
        'is_default' => false,
        'portal_enabled' => false,
    ]);

    $this->seed(DemoExternalPortalAndBankH2hSeeder::class);

    expect($secondary->refresh()->portal_enabled)->toBeFalse();
});

test('idempoten saat dijalankan ulang', function () {
    $before = pbhSeederCounts();

    $this->seed(DemoExternalPortalAndBankH2hSeeder::class);

    expect(pbhSeederCounts())->toBe($before);
});

test('tidak menampilkan kata terlarang atau merek pada kolom yang terlihat pengguna', function () {
    $forbidden = ['sample', 'sampel', 'dummy', 'test', 'contoh', 'lorem', 'demo', 'gmedia', 'dokfin', 'dokpos'];
    $columns = [
        'portal_accounts' => ['name', 'email'],
        'bank_reconciliation_rules' => ['name', 'reference_pattern', 'description_keyword'],
        'bank_statement_imports' => ['original_filename', 'file_path'],
        'bank_statement_lines' => ['reference_number', 'description'],
        'ap_disbursement_batches' => ['batch_number'],
        'ap_disbursement_batch_items' => ['beneficiary_name', 'reference_note', 'beneficiary_account_number'],
        'pjap_configs' => ['endpoint_url'],
    ];

    foreach ($columns as $table => $fields) {
        foreach ($fields as $field) {
            foreach (DB::table($table)->whereNotNull($field)->pluck($field) as $value) {
                foreach ($forbidden as $word) {
                    expect(mb_strtolower((string) $value))->not->toContain($word, "{$table}.{$field}: {$value}");
                }
            }
        }
    }
});

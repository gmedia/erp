<?php

use App\Actions\AnomalyGuard\ScanFinancialAnomaliesAction;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FinancialAnomalyAlert;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\User;
use App\Services\AnomalyGuard\FinancialAnomalyRuleEvaluator;
use App\Support\DomainEvents\ErpDomainEvent;
use App\Support\Webhooks\WebhookEvents;
use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('anomaly-guard');

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{0: Company, 1: Branch}
 */
function anomalyGuardTenant(bool $default = true): array
{
    $company = Company::factory()->create(['is_default' => $default, 'is_active' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function anomalyGuardSupplier(Company $company, Branch $branch): Supplier
{
    return Supplier::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anomalyGuardBill(Company $company, Branch $branch, Supplier $supplier, array $overrides = []): SupplierBill
{
    return SupplierBill::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'supplier_invoice_number' => null,
        'bill_number' => null,
        'status' => 'confirmed',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'bill_date' => '2026-06-10',
        'due_date' => '2026-06-20',
        'grand_total' => '5000000.00',
        'is_opening_balance' => false,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anomalyGuardItem(SupplierBill $bill, Product $product, array $overrides = []): SupplierBillItem
{
    return SupplierBillItem::factory()->create(array_merge([
        'supplier_bill_id' => $bill->id,
        'product_id' => $product->id,
        'quantity' => '1.00',
        'unit_price' => '100.00',
        'line_total' => '100.00',
        'is_opening_balance' => false,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anomalyGuardJournal(
    Company $company,
    ?Branch $branch,
    string $debit = '15000000.00',
    array $overrides = [],
): JournalEntry {
    $postedAt = Carbon::parse('2026-06-14 00:30:00', 'Asia/Jakarta')->utc();

    $journal = JournalEntry::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'entry_number' => 'JV-' . strtoupper(Str::random(10)),
        'entry_date' => '2026-06-14',
        'description' => 'Manual journal entry',
        'status' => 'posted',
        'journal_type' => 'general',
        'source_type' => null,
        'posted_at' => $postedAt,
    ], $overrides));

    $account = Account::factory()->create();

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journal->id,
        'account_id' => $account->id,
        'debit' => $debit,
        'credit' => '0.00',
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journal->id,
        'account_id' => $account->id,
        'debit' => '0.00',
        'credit' => $debit,
    ]);

    return $journal;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anomalyGuardPayment(Company $company, Branch $branch, Supplier $supplier, array $overrides = []): ApPayment
{
    return ApPayment::factory()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'payment_date' => '2026-06-10',
        'currency' => 'IDR',
        'total_amount' => '30000000.00',
        'exchange_rate' => '1.000000',
        'base_amount' => '30000000.00',
        'status' => 'confirmed',
        'payment_number' => null,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anomalyGuardAlert(Company $company, ?Branch $branch, array $overrides = []): FinancialAnomalyAlert
{
    return FinancialAnomalyAlert::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'book_code' => FinancialAnomalyAlert::BOOK_STATUTORY,
        'rule_code' => FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE,
        'severity' => FinancialAnomalyAlert::SEVERITY_HIGH,
        'status' => FinancialAnomalyAlert::STATUS_OPEN,
        'subject_type' => 'supplier_bill_item',
        'subject_id' => random_int(100000, 999999),
        'subject_reference' => 'BILL-REF',
        'summary' => 'Test anomaly alert summary.',
        'evidence_json' => ['metric' => '1'],
        'detected_at' => now(),
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function anomalyGuardCreateDuplicatePair(
    Company $company,
    Branch $branch,
    Supplier $supplier,
    array $overrides = [],
): array {
    $first = anomalyGuardBill($company, $branch, $supplier, array_merge([
        'bill_number' => 'BILL-A-' . Str::upper(Str::random(6)),
        'bill_date' => '2026-06-10',
        'grand_total' => '7500000.00',
    ], $overrides));

    $second = anomalyGuardBill($company, $branch, $supplier, array_merge([
        'bill_number' => 'BILL-B-' . Str::upper(Str::random(6)),
        'bill_date' => '2026-06-12',
        'grand_total' => '7500000.00',
    ], $overrides));

    return [$first, $second];
}

test('migration creates schema, seeds permissions idempotently, and enforces ULID uniqueness', function () {
    expect(Schema::hasTable('financial_anomaly_alerts'))->toBeTrue();

    foreach ([
        'ulid',
        'company_id',
        'branch_id',
        'book_code',
        'rule_code',
        'severity',
        'status',
        'subject_type',
        'subject_id',
        'subject_reference',
        'summary',
        'evidence_json',
        'detected_at',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ] as $column) {
        expect(Schema::hasColumn('financial_anomaly_alerts', $column))->toBeTrue("missing column {$column}");
    }

    $names = ['anomaly_alert', 'anomaly_alert.view', 'anomaly_alert.scan', 'anomaly_alert.resolve'];
    expect(Permission::query()->whereIn('name', $names)->count())->toBe(4);

    $parent = Permission::query()->where('name', 'anomaly_alert')->firstOrFail();
    expect($parent->display_name)->toBe('Financial Anomaly Alerts')
        ->and($parent->parent_id)->toBeNull();

    foreach (['view', 'scan', 'resolve'] as $action) {
        $child = Permission::query()->where('name', "anomaly_alert.{$action}")->firstOrFail();

        expect($child->parent_id)->toBe($parent->id)
            ->and($child->display_name)->not->toBeEmpty();
    }

    $definitions = require database_path('seeders/permissions/anomaly-alerts.php');
    expect($definitions)->toBe([
        [
            'name' => 'anomaly_alert',
            'display_name' => 'Financial Anomaly Alerts',
            'child' => [
                ['name' => 'anomaly_alert.view', 'display_name' => 'View Financial Anomaly Alerts', 'child' => []],
                ['name' => 'anomaly_alert.scan', 'display_name' => 'Scan Financial Anomalies', 'child' => []],
                ['name' => 'anomaly_alert.resolve', 'display_name' => 'Resolve Financial Anomaly Alerts', 'child' => []],
            ],
        ],
    ]);

    $this->seed(PermissionSeeder::class);
    expect(Permission::query()->whereIn('name', $names)->count())->toBe(4);

    [$company, $branch] = anomalyGuardTenant();
    $user = User::factory()->create();
    $alert = anomalyGuardAlert($company, $branch, [
        'subject_id' => 777,
        'resolved_by' => $user->id,
        'resolved_at' => now(),
        'resolution_note' => 'Sudah diverifikasi',
    ]);

    expect(Str::isUlid($alert->ulid))->toBeTrue()
        ->and(strlen($alert->ulid))->toBe(26)
        ->and($alert->getRouteKeyName())->toBe('ulid')
        ->and($alert->branch?->id)->toBe($branch->id)
        ->and($alert->resolvedBy?->id)->toBe($user->id)
        ->and($alert->book_code)->toBe('STATUTORY');

    expect(fn () => anomalyGuardAlert($company, $branch, ['subject_id' => 777]))
        ->toThrow(QueryException::class);
});

test('flags duplicate supplier bills by amount window and normalized invoice reference', function () {
    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    $otherSupplier = anomalyGuardSupplier($company, $branch);

    $first = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-A',
        'supplier_invoice_number' => 'INV-001',
        'bill_date' => '2026-06-10',
        'grand_total' => '5000000.00',
    ]);
    $amountDuplicate = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-B',
        'supplier_invoice_number' => 'INV-002',
        'bill_date' => '2026-06-12',
        'grand_total' => '5000000.00',
    ]);
    $outsideWindow = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-C',
        'supplier_invoice_number' => 'INV-003',
        'bill_date' => '2026-06-20',
        'grand_total' => '5000000.00',
    ]);
    $invoiceDuplicate = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-D',
        'supplier_invoice_number' => ' inv- 002 ',
        'bill_date' => '2026-06-13',
        'grand_total' => '9999999.00',
    ]);

    anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-CANCELLED',
        'bill_date' => '2026-06-11',
        'grand_total' => '5000000.00',
        'status' => 'cancelled',
    ]);
    anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-DRAFT',
        'bill_date' => '2026-06-11',
        'grand_total' => '5000000.00',
        'status' => 'draft',
    ]);
    anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'BILL-OPENING',
        'bill_date' => '2026-06-11',
        'grand_total' => '5000000.00',
        'is_opening_balance' => true,
    ]);
    anomalyGuardBill($company, $branch, $otherSupplier, [
        'bill_number' => 'BILL-OTHER-SUPPLIER',
        'bill_date' => '2026-06-11',
        'grand_total' => '5000000.00',
    ]);

    $result = app(ScanFinancialAnomaliesAction::class)->execute($company->id, $branch->id, 30);

    expect($result)->toBe([
        'scanned_rules' => 4,
        'created_count' => 2,
        'open_count' => 2,
    ]);

    $alerts = FinancialAnomalyAlert::query()
        ->where('company_id', $company->id)
        ->where('rule_code', FinancialAnomalyAlert::RULE_DUPLICATE_SUPPLIER_BILL)
        ->orderBy('subject_id')
        ->get();

    expect($alerts)->toHaveCount(2)
        ->and($alerts->pluck('subject_id')->all())->toBe([$amountDuplicate->id, $invoiceDuplicate->id])
        ->and($alerts->every(fn (FinancialAnomalyAlert $alert): bool => $alert->severity === FinancialAnomalyAlert::SEVERITY_HIGH
            && $alert->subject_type === 'supplier_bill'
            && $alert->book_code === FinancialAnomalyAlert::BOOK_STATUTORY
            && $alert->branch_id === $branch->id
            && $alert->status === FinancialAnomalyAlert::STATUS_OPEN))->toBeTrue();

    $amountAlert = $alerts->firstWhere('subject_id', $amountDuplicate->id);
    $invoiceAlert = $alerts->firstWhere('subject_id', $invoiceDuplicate->id);

    expect($amountAlert?->evidence_json['match_basis'] ?? null)->toBe('amount_window')
        ->and($amountAlert?->evidence_json['duplicate_of_bill_id'] ?? null)->toBe($first->id)
        ->and($invoiceAlert?->evidence_json['match_basis'] ?? null)->toBe('invoice_number')
        ->and($invoiceAlert?->evidence_json['duplicate_of_bill_id'] ?? null)->toBe($amountDuplicate->id)
        ->and($alerts->pluck('subject_id')->all())->not->toContain($outsideWindow->id);
});

test('flags off-hours manual journals in WIB while excluding cutover, closing, and system entries', function () {
    [$company, $branch] = anomalyGuardTenant();

    $sundayMidnight = anomalyGuardJournal($company, $branch, '15000000.00', [
        'posted_at' => Carbon::parse('2026-06-14 00:30:00', 'Asia/Jakarta')->utc(),
    ]);
    $mondayNight = anomalyGuardJournal($company, $branch, '12000000.00', [
        'entry_number' => 'JV-NIGHT-001',
        'journal_type' => 'adjusting',
        'source_type' => 'manual',
        'entry_date' => '2026-06-15',
        'posted_at' => Carbon::parse('2026-06-15 23:00:00', 'Asia/Jakarta')->utc(),
    ]);

    // Pembalik jurnal manual juga diposting pengguna, walau `source_type`-nya terisi (#2048).
    $reversal = anomalyGuardJournal($company, $branch, '15000000.00', [
        'entry_number' => 'JV-REVERSAL-001',
        'source_type' => JournalEntry::class,
        'source_id' => $sundayMidnight->id,
    ]);

    anomalyGuardJournal($company, $branch, '20000000.00', [
        'entry_number' => 'JV-DAY-001',
        'entry_date' => '2026-06-15',
        'posted_at' => Carbon::parse('2026-06-15 10:00:00', 'Asia/Jakarta')->utc(),
    ]);
    anomalyGuardJournal($company, $branch, '5000000.00', [
        'entry_number' => 'JV-SMALL-001',
    ]);
    anomalyGuardJournal($company, $branch, '50000000.00', [
        'entry_number' => 'OB-2026-0001',
        'journal_type' => 'opening',
        'reference' => 'CUTOVER-OB-2026-0001',
    ]);
    anomalyGuardJournal($company, $branch, '50000000.00', [
        'entry_number' => 'JV-CLOSING-001',
        'journal_type' => 'closing',
    ]);
    anomalyGuardJournal($company, $branch, '50000000.00', [
        'entry_number' => 'JV-SYSTEM-001',
        'journal_type' => 'system',
    ]);
    anomalyGuardJournal($company, $branch, '50000000.00', [
        'entry_number' => 'JV-AUTOMATED-001',
        'source_type' => SupplierBill::class,
    ]);
    anomalyGuardJournal($company, $branch, '50000000.00', [
        'entry_number' => 'JV-CUTOVER-REF',
        'reference' => 'CUTOVER-OB-LEGACY',
    ]);

    $result = app(ScanFinancialAnomaliesAction::class)->execute($company->id, $branch->id, 30);

    expect($result['created_count'])->toBe(3)
        ->and($result['open_count'])->toBe(3);

    $alerts = FinancialAnomalyAlert::query()
        ->where('rule_code', FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL)
        ->orderBy('subject_id')
        ->get();

    expect($alerts)->toHaveCount(3)
        ->and($alerts->pluck('subject_id')->all())->toBe([$sundayMidnight->id, $mondayNight->id, $reversal->id])
        ->and($alerts->every(fn (FinancialAnomalyAlert $alert): bool => $alert->severity === FinancialAnomalyAlert::SEVERITY_MEDIUM
            && $alert->subject_type === 'journal_entry'))->toBeTrue();

    $sundayAlert = $alerts->firstWhere('subject_id', $sundayMidnight->id);
    $nightAlert = $alerts->firstWhere('subject_id', $mondayNight->id);

    expect($sundayAlert?->evidence_json['is_weekend'] ?? null)->toBeTrue()
        ->and($sundayAlert?->evidence_json['is_off_hours'] ?? null)->toBeTrue()
        ->and($sundayAlert?->evidence_json['local_time'] ?? null)->toBe('00:30')
        ->and($nightAlert?->evidence_json['is_weekend'] ?? null)->toBeFalse()
        ->and($nightAlert?->evidence_json['is_off_hours'] ?? null)->toBeTrue()
        ->and($nightAlert?->evidence_json['total_debit'] ?? null)->toBe('12000000.00');
});

test('unit price spike requires three prior confirmed rows and normalizes FX to base currency', function () {
    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    $product = Product::factory()->create();
    $coldProduct = Product::factory()->create();
    $openingProduct = Product::factory()->create();

    foreach (['2026-05-01', '2026-05-05', '2026-05-10'] as $index => $date) {
        $historyBill = anomalyGuardBill($company, $branch, $supplier, [
            'bill_number' => 'HIST-USD-' . $index,
            'bill_date' => $date,
            'currency' => 'USD',
            'exchange_rate' => '16000.000000',
            'grand_total' => (string) (100 + $index) . '.00',
        ]);
        anomalyGuardItem($historyBill, $product, ['unit_price' => '100.00']);
    }

    $spikeBill = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'CAND-SPIKE',
        'bill_date' => '2026-06-10',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'grand_total' => '2500000.00',
    ]);
    $spikeItem = anomalyGuardItem($spikeBill, $product, ['unit_price' => '2500000.00']);

    $belowThresholdBill = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'CAND-BELOW',
        'bill_date' => '2026-06-11',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'grand_total' => '1900000.00',
    ]);
    $belowThresholdItem = anomalyGuardItem($belowThresholdBill, $product, ['unit_price' => '1900000.00']);

    foreach (['2026-06-01', '2026-06-02'] as $index => $date) {
        $coldBill = anomalyGuardBill($company, $branch, $supplier, [
            'bill_number' => 'COLD-' . $index,
            'bill_date' => $date,
            'grand_total' => (string) (200 + $index) . '.00',
        ]);
        anomalyGuardItem($coldBill, $coldProduct, ['unit_price' => '100.00']);
    }
    $coldCandidateBill = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'COLD-CANDIDATE',
        'bill_date' => '2026-06-12',
        'grand_total' => '1000.00',
    ]);
    $coldCandidateItem = anomalyGuardItem($coldCandidateBill, $coldProduct, ['unit_price' => '1000.00']);

    foreach (['2026-05-01', '2026-05-05', '2026-05-10'] as $index => $date) {
        $openingHistoryBill = anomalyGuardBill($company, $branch, $supplier, [
            'bill_number' => 'OPEN-HIST-' . $index,
            'bill_date' => $date,
            'grand_total' => (string) (300 + $index) . '.00',
        ]);
        anomalyGuardItem($openingHistoryBill, $openingProduct, ['unit_price' => '100.00']);
    }
    $openingCandidateBill = anomalyGuardBill($company, $branch, $supplier, [
        'bill_number' => 'OPEN-CANDIDATE',
        'bill_date' => '2026-06-12',
        'grand_total' => '1000.00',
        'is_opening_balance' => true,
    ]);
    $openingCandidateItem = anomalyGuardItem($openingCandidateBill, $openingProduct, ['unit_price' => '1000.00']);

    $result = app(ScanFinancialAnomaliesAction::class)->execute($company->id, $branch->id, 30);

    expect($result['created_count'])->toBe(1);

    $alert = FinancialAnomalyAlert::query()->firstOrFail();

    expect($alert->rule_code)->toBe(FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE)
        ->and($alert->severity)->toBe(FinancialAnomalyAlert::SEVERITY_HIGH)
        ->and($alert->subject_type)->toBe('supplier_bill_item')
        ->and($alert->subject_id)->toBe($spikeItem->id)
        ->and($alert->subject_reference)->toBe('CAND-SPIKE')
        ->and($alert->evidence_json['historical_count'] ?? null)->toBe(3)
        ->and($alert->evidence_json['historical_avg_base_unit_price'] ?? null)->toBe('1600000.000000')
        ->and($alert->evidence_json['base_unit_price'] ?? null)->toBe('2500000.000000')
        ->and($alert->evidence_json['ratio_threshold'] ?? null)->toBe('1.50')
        ->and($alert->subject_id)->not->toBe($belowThresholdItem->id)
        ->and($alert->subject_id)->not->toBe($coldCandidateItem->id)
        ->and($alert->subject_id)->not->toBe($openingCandidateItem->id);
});

test('split payment threshold flags below-threshold same-day payments and ignores single or cancelled payments', function () {
    [$company, $branch] = anomalyGuardTenant();
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);

    $supplierA = anomalyGuardSupplier($company, $branch);
    $first = anomalyGuardPayment($company, $branch, $supplierA, ['payment_date' => '2026-06-10']);
    $second = anomalyGuardPayment($company, $branch, $supplierA, ['payment_date' => '2026-06-10']);

    $supplierSplitBranch = anomalyGuardSupplier($company, $branch);
    anomalyGuardPayment($company, $branch, $supplierSplitBranch, ['payment_date' => '2026-06-11']);
    anomalyGuardPayment($company, $otherBranch, $supplierSplitBranch, ['payment_date' => '2026-06-11']);

    $supplierBelowSum = anomalyGuardSupplier($company, $branch);
    anomalyGuardPayment($company, $branch, $supplierBelowSum, [
        'payment_date' => '2026-06-12',
        'total_amount' => '20000000.00',
        'base_amount' => '20000000.00',
    ]);
    anomalyGuardPayment($company, $branch, $supplierBelowSum, [
        'payment_date' => '2026-06-12',
        'total_amount' => '20000000.00',
        'base_amount' => '20000000.00',
    ]);

    $supplierSingle = anomalyGuardSupplier($company, $branch);
    anomalyGuardPayment($company, $branch, $supplierSingle, [
        'payment_date' => '2026-06-13',
        'total_amount' => '60000000.00',
        'base_amount' => '60000000.00',
    ]);

    $supplierCancelled = anomalyGuardSupplier($company, $branch);
    anomalyGuardPayment($company, $branch, $supplierCancelled, ['payment_date' => '2026-06-14', 'status' => 'cancelled']);
    anomalyGuardPayment($company, $branch, $supplierCancelled, ['payment_date' => '2026-06-14', 'status' => 'void']);

    $supplierFx = anomalyGuardSupplier($company, $branch);
    $fxFirst = anomalyGuardPayment($company, $branch, $supplierFx, [
        'payment_date' => '2026-06-15',
        'currency' => 'USD',
        'total_amount' => '2000.00',
        'exchange_rate' => '16000.000000',
        'base_amount' => null,
    ]);
    anomalyGuardPayment($company, $branch, $supplierFx, [
        'payment_date' => '2026-06-15',
        'currency' => 'USD',
        'total_amount' => '2000.00',
        'exchange_rate' => '16000.000000',
        'base_amount' => null,
    ]);

    $result = app(ScanFinancialAnomaliesAction::class)->execute($company->id, null, 30);

    expect($result['created_count'])->toBe(2);

    $alerts = FinancialAnomalyAlert::query()
        ->where('rule_code', FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD)
        ->orderBy('subject_id')
        ->get();

    expect($alerts)->toHaveCount(2)
        ->and($alerts->pluck('subject_id')->all())->toBe([$first->id, $fxFirst->id])
        ->and($alerts->every(fn (FinancialAnomalyAlert $alert): bool => $alert->severity === FinancialAnomalyAlert::SEVERITY_CRITICAL
            && $alert->subject_type === 'ap_payment'))->toBeTrue();

    $idrAlert = $alerts->firstWhere('subject_id', $first->id);
    $fxAlert = $alerts->firstWhere('subject_id', $fxFirst->id);

    expect($idrAlert?->evidence_json['payment_count'] ?? null)->toBe(2)
        ->and($idrAlert?->evidence_json['daily_total_base'] ?? null)->toBe('60000000.00')
        ->and($idrAlert?->evidence_json['threshold_base'] ?? null)->toBe('50000000')
        ->and($fxAlert?->evidence_json['daily_total_base'] ?? null)->toBe('64000000.00')
        ->and($idrAlert?->branch_id)->toBe($branch->id);
});

test('scan is idempotent and never reopens resolved or dismissed alerts', function () {
    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    [$first, $second] = anomalyGuardCreateDuplicatePair($company, $branch, $supplier);
    $action = app(ScanFinancialAnomaliesAction::class);

    $firstScan = $action->execute($company->id, $branch->id, 30);
    $secondScan = $action->execute($company->id, $branch->id, 30);

    expect($firstScan['created_count'])->toBe(1)
        ->and($secondScan['created_count'])->toBe(0)
        ->and($secondScan['open_count'])->toBe(1)
        ->and(FinancialAnomalyAlert::query()->count())->toBe(1);

    $alert = FinancialAnomalyAlert::query()->firstOrFail();
    $alert->update([
        'status' => FinancialAnomalyAlert::STATUS_RESOLVED,
        'resolved_at' => now(),
        'resolution_note' => 'Sudah ditindaklanjuti',
    ]);

    $afterResolve = $action->execute($company->id, $branch->id, 30);

    expect($afterResolve['created_count'])->toBe(0)
        ->and($afterResolve['open_count'])->toBe(0)
        ->and($alert->refresh()->status)->toBe(FinancialAnomalyAlert::STATUS_RESOLVED);

    $alert->update(['status' => FinancialAnomalyAlert::STATUS_DISMISSED]);
    $afterDismiss = $action->execute($company->id, $branch->id, 30);

    expect($afterDismiss['created_count'])->toBe(0)
        ->and(FinancialAnomalyAlert::query()->count())->toBe(1)
        ->and($alert->refresh()->status)->toBe(FinancialAnomalyAlert::STATUS_DISMISSED)
        ->and($alert->subject_id)->toBe($second->id)
        ->and($first->id)->not->toBe($second->id);
});

test('dispatches erp.domain_event financial_anomaly.detected after commit with BPA array contract', function () {
    Event::fake(['erp.domain_event']);

    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    [, $second] = anomalyGuardCreateDuplicatePair($company, $branch, $supplier);
    $actor = User::factory()->create();

    app(ScanFinancialAnomaliesAction::class)->execute($company->id, $branch->id, 30, $actor->id);

    $alert = FinancialAnomalyAlert::query()->firstOrFail();

    Event::assertDispatched('erp.domain_event', function (string $event, array $payload) use ($company, $branch, $second, $actor, $alert): bool {
        return $event === 'erp.domain_event'
            && $payload[0] === WebhookEvents::FINANCIAL_ANOMALY_DETECTED
            && $payload[1] === $company->id
            && $payload[2] === $branch->id
            && $payload[3]['rule_code'] === FinancialAnomalyAlert::RULE_DUPLICATE_SUPPLIER_BILL
            && $payload[3]['severity'] === FinancialAnomalyAlert::SEVERITY_HIGH
            && $payload[3]['subject_type'] === 'supplier_bill'
            && $payload[3]['subject_reference'] === $second->bill_number
            && $payload[3]['entity_type'] === 'financial_anomaly_alert'
            && $payload[3]['entity_id'] === $alert->id
            && $payload[3]['entity_ulid'] === $alert->ulid
            && $payload[3]['actor_id'] === $actor->id
            && $payload[4] === 'financial_anomaly:' . $alert->ulid;
    });
});

test('does not dispatch domain event when the scan transaction rolls back', function () {
    Event::fake(['erp.domain_event']);

    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    anomalyGuardCreateDuplicatePair($company, $branch, $supplier);

    try {
        DB::transaction(function () use ($company, $branch): void {
            app(ScanFinancialAnomaliesAction::class)->execute($company->id, $branch->id, 30);

            throw new RuntimeException('rollback scan');
        });
    } catch (RuntimeException) {
        // Transaksi sengaja dibatalkan.
    }

    Event::assertNotDispatched('erp.domain_event');
    expect(FinancialAnomalyAlert::query()->count())->toBe(0);
});

test('bridges financial anomaly detected to ErpDomainEvent with scalar payload only', function () {
    Event::fake([ErpDomainEvent::class]);

    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    [, $second] = anomalyGuardCreateDuplicatePair($company, $branch, $supplier);

    app(ScanFinancialAnomaliesAction::class)->execute($company->id, $branch->id, 30);
    $alert = FinancialAnomalyAlert::query()->firstOrFail();

    Event::assertDispatched(ErpDomainEvent::class, function (ErpDomainEvent $event) use ($company, $branch, $second, $alert): bool {
        return $event->eventName === WebhookEvents::FINANCIAL_ANOMALY_DETECTED
            && $event->companyId === $company->id
            && $event->branchId === $branch->id
            && $event->idempotencyKey === 'financial_anomaly:' . $alert->ulid
            && $event->subjectType === 'supplier_bill'
            && $event->subjectId === $second->id
            && $event->subjectUlid === $alert->ulid
            && ($event->payload['severity'] ?? null) === FinancialAnomalyAlert::SEVERITY_HIGH
            && ($event->payload['subject_type'] ?? null) === 'supplier_bill'
            && ($event->payload['entity_type'] ?? null) === 'financial_anomaly_alert'
            && ($event->payload['entity_id'] ?? null) === $alert->id
            && ! array_key_exists('nested', $event->payload);
    });
});

test('API lists and shows alerts by ULID with filters and company/branch isolation', function () {
    [$companyA, $branchA1] = anomalyGuardTenant();
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    [$companyB, $branchB] = anomalyGuardTenant(false);

    $alertA1 = anomalyGuardAlert($companyA, $branchA1, ['subject_id' => 101, 'rule_code' => FinancialAnomalyAlert::RULE_UNIT_PRICE_SPIKE]);
    $alertA2 = anomalyGuardAlert($companyA, $branchA2, ['subject_id' => 102]);
    $alertCompanyWide = anomalyGuardAlert($companyA, null, ['subject_id' => 103, 'severity' => FinancialAnomalyAlert::SEVERITY_MEDIUM]);
    $alertB = anomalyGuardAlert($companyB, $branchB, ['subject_id' => 104]);

    $branchUser = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert']);
    Sanctum::actingAs($branchUser, ['*']);

    $index = getJson('/api/anomaly-alerts?status=open&severity=high&rule_code=UNIT_PRICE_SPIKE')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.ulid', $alertA1->ulid)
        ->assertJsonPath('data.0.book_code', 'STATUTORY')
        ->assertJsonPath('data.0.evidence_json.metric', '1');

    expect($index->json('data'))->toHaveCount(1);

    getJson("/api/anomaly-alerts/{$alertA1->ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $alertA1->id)
        ->assertJsonPath('data.ulid', $alertA1->ulid);

    getJson("/api/anomaly-alerts/{$alertA2->ulid}")->assertNotFound();
    getJson("/api/anomaly-alerts/{$alertCompanyWide->ulid}")->assertNotFound();
    getJson("/api/anomaly-alerts/{$alertB->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson("/api/anomaly-alerts/{$alertA1->id}")->assertNotFound();
    getJson('/api/anomaly-alerts/' . (string) Str::ulid())->assertNotFound();

    $admin = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert'], ['view_all_branches']);
    Sanctum::actingAs($admin, ['*']);

    getJson("/api/anomaly-alerts/{$alertCompanyWide->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $alertCompanyWide->ulid);
    getJson("/api/anomaly-alerts/{$alertA2->ulid}")->assertOk();
    getJson('/api/anomaly-alerts')->assertOk()->assertJsonPath('meta.total', 3);

    $noPermission = createTestUserWithPermissions([]);
    Sanctum::actingAs($noPermission, ['*']);
    getJson('/api/anomaly-alerts')->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');
});

test('API scan runs rules within branch scope, validates lookback_days, and enforces scan permission', function () {
    [$companyA, $branchA1] = anomalyGuardTenant();
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    $supplierA1 = anomalyGuardSupplier($companyA, $branchA1);
    $supplierA2 = anomalyGuardSupplier($companyA, $branchA2);
    anomalyGuardCreateDuplicatePair($companyA, $branchA1, $supplierA1);
    anomalyGuardCreateDuplicatePair($companyA, $branchA2, $supplierA2);

    $scanner = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert', 'anomaly_alert.scan']);
    Sanctum::actingAs($scanner, ['*']);

    postJson('/api/anomaly-alerts/scan', ['lookback_days' => 30])
        ->assertOk()
        ->assertJson([
            'scanned_rules' => 4,
            'created_count' => 1,
            'open_count' => 1,
        ]);

    expect(FinancialAnomalyAlert::query()->where('branch_id', $branchA1->id)->count())->toBe(1)
        ->and(FinancialAnomalyAlert::query()->where('branch_id', $branchA2->id)->count())->toBe(0);

    postJson('/api/anomaly-alerts/scan', ['branch_id' => $branchA2->id])
        ->assertOk()
        ->assertJsonPath('created_count', 0);

    postJson('/api/anomaly-alerts/scan', ['lookback_days' => 0])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lookback_days']);

    postJson('/api/anomaly-alerts/scan', ['lookback_days' => 91])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lookback_days']);

    $admin = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert', 'anomaly_alert.scan'], ['view_all_branches']);
    Sanctum::actingAs($admin, ['*']);

    postJson('/api/anomaly-alerts/scan', ['branch_id' => $branchA2->id, 'lookback_days' => 30])
        ->assertOk()
        ->assertJsonPath('created_count', 1)
        ->assertJsonPath('open_count', 1);

    expect(FinancialAnomalyAlert::query()->where('branch_id', $branchA2->id)->count())->toBe(1);

    $readOnly = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert']);
    Sanctum::actingAs($readOnly, ['*']);
    postJson('/api/anomaly-alerts/scan')->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');
});

test('API resolve transitions statuses, rejects closed alerts, and enforces branch/company scope', function () {
    [$companyA, $branchA1] = anomalyGuardTenant();
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    [$companyB, $branchB] = anomalyGuardTenant(false);

    $alertA1 = anomalyGuardAlert($companyA, $branchA1, ['subject_id' => 201]);
    $alertA2 = anomalyGuardAlert($companyA, $branchA2, ['subject_id' => 202]);
    $alertCompanyWide = anomalyGuardAlert($companyA, null, ['subject_id' => 203]);
    $alertB = anomalyGuardAlert($companyB, $branchB, ['subject_id' => 204]);

    $resolver = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert', 'anomaly_alert.resolve']);
    Sanctum::actingAs($resolver, ['*']);

    postJson("/api/anomaly-alerts/{$alertA1->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'Sudah diperiksa dan sesuai',
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.resolved_by', $resolver->id)
        ->assertJsonPath('data.resolution_note', 'Sudah diperiksa dan sesuai');

    expect($alertA1->refresh()->resolved_at)->not->toBeNull();

    postJson("/api/anomaly-alerts/{$alertA1->ulid}/resolve", [
        'status' => 'dismissed',
        'resolution_note' => 'Coba tutup lagi',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'anomaly_alert.already_closed');

    postJson("/api/anomaly-alerts/{$alertA2->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'Cabang lain',
    ])->assertNotFound();

    postJson("/api/anomaly-alerts/{$alertCompanyWide->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'Alert tanpa cabang',
    ])->assertNotFound();

    postJson("/api/anomaly-alerts/{$alertB->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'Perusahaan lain',
    ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

    $openAlert = anomalyGuardAlert($companyA, $branchA1, ['subject_id' => 205]);

    postJson("/api/anomaly-alerts/{$openAlert->ulid}/resolve", [
        'status' => 'invalid-status',
        'resolution_note' => 'Catatan valid',
    ])->assertStatus(422)->assertJsonValidationErrors(['status']);

    postJson("/api/anomaly-alerts/{$openAlert->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'x',
    ])->assertStatus(422)->assertJsonValidationErrors(['resolution_note']);

    $admin = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert', 'anomaly_alert.resolve'], ['view_all_branches']);
    Sanctum::actingAs($admin, ['*']);

    postJson("/api/anomaly-alerts/{$alertCompanyWide->ulid}/resolve", [
        'status' => 'acknowledged',
        'resolution_note' => 'Diketahui admin',
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'acknowledged')
        ->assertJsonPath('data.resolved_by', $admin->id);

    postJson("/api/anomaly-alerts/{$alertCompanyWide->ulid}/resolve", [
        'status' => 'dismissed',
        'resolution_note' => 'Diabaikan admin',
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'dismissed');

    postJson("/api/anomaly-alerts/{$alertCompanyWide->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'Sudah ditutup',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'anomaly_alert.already_closed');

    $readOnly = CreatesBranchScopedUser::make($branchA1->id, ['anomaly_alert']);
    Sanctum::actingAs($readOnly, ['*']);
    postJson("/api/anomaly-alerts/{$openAlert->ulid}/resolve", [
        'status' => 'resolved',
        'resolution_note' => 'Tanpa izin',
    ])->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');
});

test('console command scans active companies and scheduler registers proactive anomaly scan', function () {
    [$activeCompany, $activeBranch] = anomalyGuardTenant(true);
    $activeSupplier = anomalyGuardSupplier($activeCompany, $activeBranch);
    anomalyGuardCreateDuplicatePair($activeCompany, $activeBranch, $activeSupplier);

    [$inactiveCompany, $inactiveBranch] = anomalyGuardTenant(false);
    $inactiveCompany->update(['is_active' => false]);
    $inactiveSupplier = anomalyGuardSupplier($inactiveCompany, $inactiveBranch);
    anomalyGuardCreateDuplicatePair($inactiveCompany, $inactiveBranch, $inactiveSupplier);

    $this->artisan('anomaly-guard:scan', ['--days' => 30])
        ->expectsOutputToContain('Anomaly guard scan complete')
        ->assertSuccessful();

    expect(FinancialAnomalyAlert::query()->where('company_id', $activeCompany->id)->count())->toBe(1)
        ->and(FinancialAnomalyAlert::query()->where('company_id', $inactiveCompany->id)->count())->toBe(0);

    $event = collect(app(Schedule::class)->events())
        ->first(fn ($scheduled): bool => str_contains((string) $scheduled->command, 'anomaly-guard:scan'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('30 5 * * *')
        ->and($event->description)->toBe('proactive-financial-anomaly-scan')
        ->and((bool) $event->withoutOverlapping)->toBeTrue();
});

test('evaluator falls back to default thresholds when config values are invalid', function () {
    config([
        'anomaly_guard.off_hours_threshold_base' => 'invalid',
        'anomaly_guard.unit_price_spike_ratio' => '-1',
        'anomaly_guard.split_payment_threshold_base' => '-5',
    ]);

    [$company, $branch] = anomalyGuardTenant();
    $supplier = anomalyGuardSupplier($company, $branch);
    anomalyGuardJournal($company, $branch, '15000000.00');
    anomalyGuardCreateDuplicatePair($company, $branch, $supplier);
    $paymentSupplier = anomalyGuardSupplier($company, $branch);
    anomalyGuardPayment($company, $branch, $paymentSupplier);
    anomalyGuardPayment($company, $branch, $paymentSupplier);

    $candidates = app(FinancialAnomalyRuleEvaluator::class)->evaluate($company->id, $branch->id, 30);

    expect(collect($candidates)->pluck('rule_code')->all())->toContain(
        FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL,
        FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD,
    );
    expect(collect($candidates)->firstWhere('rule_code', FinancialAnomalyAlert::RULE_OFF_HOURS_MANUAL_JOURNAL)['evidence']['threshold_base'] ?? null)
        ->toBe('10000000');
    expect(collect($candidates)->firstWhere('rule_code', FinancialAnomalyAlert::RULE_SPLIT_PAYMENT_THRESHOLD)['evidence']['threshold_base'] ?? null)
        ->toBe('50000000');
});

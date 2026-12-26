<?php

use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PostDatedCheck;
use App\Models\Supplier;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('ar-aging-report');

beforeEach(function () {
    $this->user = createTestUserWithPermissions(['ar_aging_report']);
    $this->otherUser = createTestUserWithPermissions([]);
});

test('it requires permission to access ar aging report', function () {
    Sanctum::actingAs($this->otherUser, ['*']);
    getJson('/api/reports/ar-aging')
        ->assertForbidden();
});

test('it can fetch ar aging report data with aging buckets', function () {
    $customer = Customer::factory()->create(['name' => 'Customer AR']);
    $branch = Branch::factory()->create(['name' => 'Branch AR']);
    $fiscalYear = FiscalYear::factory()->create();

    $invoice = CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-AR-001',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => Carbon::now()->subDays(45),
        'due_date' => Carbon::now()->subDays(15),
        'status' => 'sent',
        'grand_total' => 100000,
    ]);

    Sanctum::actingAs($this->user, ['*']);
    getJson('/api/reports/ar-aging')
        ->assertOk()
        ->assertJson(fn (AssertableJson $json) => $json
            ->has('data', 1)
            ->where('data.0.customer_invoice.invoice_number', 'INV-AR-001')
            ->where('data.0.customer.name', 'Customer AR')
            ->where('data.0.branch.name', 'Branch AR')
            ->has('data.0.amounts')
            ->has('data.0.aging_buckets')
            ->has('meta')
            ->has('links')
            ->has('summary')
        );
});

test('it excludes paid cancelled void and draft invoices', function () {
    $customer = Customer::factory()->create();
    $fiscalYear = FiscalYear::factory()->create();

    foreach (['sent', 'paid', 'cancelled', 'void', 'draft'] as $status) {
        $invoice = CustomerInvoice::factory()->create([
            'customer_id' => $customer->id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_number' => 'INV-AGING-' . strtoupper($status),
            'invoice_date' => '2026-01-10',
            'due_date' => '2026-02-10',
            'status' => $status,
            'grand_total' => 100000,
            'amount_received' => $status === 'paid' ? 100000 : 0,
            'amount_due' => $status === 'paid' ? 0 : 100000,
        ]);

        // Paid harus punya pelunasan bertanggal (sebelum hari ini) agar sisa
        // historisnya 0; tanpa ini dianggap terbuka pada tanggal aging.
        if ($status === 'paid') {
            $receipt = ArReceipt::factory()->create([
                'customer_id' => $customer->id,
                'receipt_date' => '2026-02-01',
                'status' => 'confirmed',
            ]);
            ArReceiptAllocation::create([
                'ar_receipt_id' => $receipt->id,
                'customer_invoice_id' => $invoice->id,
                'allocated_amount' => 100000,
                'discount_given' => 0,
            ]);
        }
    }

    Sanctum::actingAs($this->user, ['*']);
    $numbers = collect(getJson('/api/reports/ar-aging')->assertOk()->json('data'))
        ->pluck('customer_invoice.invoice_number')
        ->all();

    expect($numbers)->toContain('INV-AGING-SENT')
        ->not->toContain('INV-AGING-PAID')
        ->not->toContain('INV-AGING-CANCELLED')
        ->not->toContain('INV-AGING-VOID')
        ->not->toContain('INV-AGING-DRAFT');
});

test('it can filter by customer', function () {
    $customerA = Customer::factory()->create(['name' => 'Customer A']);
    $customerB = Customer::factory()->create(['name' => 'Customer B']);
    $fiscalYear = FiscalYear::factory()->create();

    CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-A-001',
        'customer_id' => $customerA->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'sent',
    ]);
    CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-B-001',
        'customer_id' => $customerB->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'sent',
    ]);

    Sanctum::actingAs($this->user, ['*']);

    getJson('/api/reports/ar-aging?customer_id=' . $customerA->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.customer_invoice.invoice_number', 'INV-A-001');
});

test('it matches independent php historical arithmetic for rich settlements across as_of dates and currency modes', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Aging']);
    $customer = Customer::factory()->create(['name' => 'Pelanggan Aging']);
    $fiscalYear = FiscalYear::factory()->create(['name' => 'FY Aging 2026']);

    $coa = CoaVersion::factory()->create(['status' => 'active']);
    $discountAccount = Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => PostArReceiptJournalAction::AR_DISCOUNT_ACCOUNT_CODE,
        'type' => 'revenue',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
    $arAccount = Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => '11200',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);

    $invoicesMeta = [];
    $receiptsMeta = [];
    $checksMeta = [];
    $cnMeta = [];
    $dpMeta = [];

    $makeInvoice = fn (string $number, string $status, string $invDate, string $dueDate, string $grand): CustomerInvoice => CustomerInvoice::factory()->create([
        'invoice_number' => $number,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => $invDate,
        'due_date' => $dueDate,
        'status' => $status,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'grand_total' => $grand,
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'down_payment_applied' => '0.00',
        'amount_due' => $grand,
    ]);

    $addReceipt = function (CustomerInvoice $inv, string $date, string $status, string $allocated, string $discount, bool $journalHasDiscount, string $withholding = '0', bool $withSlip = false) use (&$receiptsMeta, $coa, $discountAccount, $arAccount, $fiscalYear, $customer, $branch): void {
        $receipt = ArReceipt::factory()->create([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'receipt_date' => $date,
            'status' => $status,
        ]);

        if ($discount !== '0') {
            $entry = JournalEntry::factory()->create([
                'fiscal_year_id' => $fiscalYear->id,
                'status' => 'posted',
                'entry_date' => $date,
            ]);
            JournalEntryLine::factory()->create([
                'journal_entry_id' => $entry->id,
                'account_id' => $journalHasDiscount ? $discountAccount->id : $arAccount->id,
                'debit' => 0,
                'credit' => $discount,
            ]);
            $receipt->forceFill(['journal_entry_id' => $entry->id])->save();
        }

        $slipId = null;
        if ($withSlip) {
            static $slipSeq = 1;
            $slipAccount = Account::factory()->create([
                'coa_version_id' => $coa->id,
                'code' => '1150' . ($slipSeq++),
                'type' => 'asset',
                'normal_balance' => 'debit',
                'is_active' => true,
            ]);
            $slip = WithholdingTaxSlip::factory()->issued()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
                'customer_invoice_id' => $inv->id,
                'account_id' => $slipAccount->id,
                'tax_rule_id' => TaxRule::factory()->withholding()->create(['account_id' => $slipAccount->id])->id,
                'currency' => 'IDR',
                'tax_exchange_rate' => '1.000000',
                'dpp_amount' => $withholding,
                'withholding_amount' => $withholding,
                'withholding_amount_idr' => $withholding,
                'slip_date' => $date,
                'tax_period_month' => (int) substr($date, 5, 2),
                'tax_period_year' => (int) substr($date, 0, 4),
            ]);
            $slipId = $slip->id;
        }

        ArReceiptAllocation::create([
            'ar_receipt_id' => $receipt->id,
            'customer_invoice_id' => $inv->id,
            'allocated_amount' => $allocated,
            'discount_given' => $discount,
            'withholding_amount' => $withholding,
            'withholding_tax_slip_id' => $slipId,
        ]);

        $receiptsMeta[] = [
            'invoice_id' => $inv->id, 'date' => $date, 'status' => $status,
            'allocated' => $allocated, 'discount' => $discount, 'journal_discount' => $journalHasDiscount,
            'withholding' => $withholding, 'has_slip' => $withSlip,
        ];
    };

    $addCheck = function (CustomerInvoice $inv, string $direction, string $status, string $issueDate, ?string $bouncedDate, string $amount) use (&$checksMeta, $customer, $branch): void {
        static $seq = 1;
        $check = PostDatedCheck::factory()->create([
            'document_number' => 'PDC-AGING-' . ($seq++),
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'direction' => $direction,
            'status' => $status,
            'customer_id' => $direction === PostDatedCheck::DIRECTION_RECEIVABLE ? $customer->id : null,
            'supplier_id' => $direction === PostDatedCheck::DIRECTION_PAYABLE ? Supplier::factory()->create()->id : null,
            'issue_date' => $issueDate,
            'maturity_date' => $issueDate,
            'bounced_date' => $bouncedDate,
            'currency_code' => 'IDR',
            'exchange_rate' => '1.000000',
            'amount' => $amount,
            'base_amount' => $amount,
        ]);
        DB::table('post_dated_check_allocations')->insert([
            'post_dated_check_id' => $check->id,
            'customer_invoice_id' => $inv->id,
            'allocated_amount' => $amount,
            'allocated_base_amount' => $amount,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $checksMeta[] = [
            'invoice_id' => $inv->id, 'direction' => $direction, 'status' => $status,
            'issue_date' => $issueDate, 'bounced_date' => $bouncedDate, 'amount' => $amount,
        ];
    };

    $addCn = function (CustomerInvoice $inv, string $status, string $date, string $total) use (&$cnMeta, $customer, $branch, $fiscalYear): void {
        CreditNote::factory()->confirmed()->create([
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id,
            'fiscal_year_id' => $fiscalYear->id,
            'customer_invoice_id' => $inv->id,
            'credit_note_date' => $date,
            'subtotal' => $total,
            'tax_amount' => '0.00',
            'grand_total' => $total,
            'status' => $status,
        ]);
        $cnMeta[] = ['invoice_id' => $inv->id, 'status' => $status, 'date' => $date, 'total' => $total];
    };

    $addDp = function (CustomerInvoice $inv, string $appDate, ?string $revDate, string $amount) use (&$dpMeta, $branch): void {
        CustomerDownPaymentAllocation::factory()->create([
            'company_id' => $branch->company_id,
            'customer_invoice_id' => $inv->id,
            'application_date' => $appDate,
            'amount' => $amount,
            'net_amount' => $amount,
            'tax_amount' => '0.00',
            'status' => $revDate === null ? CustomerDownPaymentAllocation::STATUS_ACTIVE : CustomerDownPaymentAllocation::STATUS_REVERSED,
            'reversal_date' => $revDate,
        ]);
        $dpMeta[] = ['invoice_id' => $inv->id, 'app_date' => $appDate, 'rev_date' => $revDate, 'amount' => $amount];
    };

    // 1) Invoice dengan kombinasi diskon terjurnal, diskon tak terjurnal, PPh berslip, receipt draft, receipt setelah as_of.
    $i1 = $makeInvoice('INV-RICH-1', 'partially_paid', '2026-01-10', '2026-02-10', '1000000');
    $addReceipt($i1, '2026-02-05', 'confirmed', '200000', '10000', true);
    $addReceipt($i1, '2026-03-20', 'confirmed', '150000', '5000', false);
    $addReceipt($i1, '2026-02-01', 'draft', '50000', '0', false);
    $addReceipt($i1, '2026-02-10', 'confirmed', '80000', '0', false, '20000', true);

    // 2) Giro mundur (bounce tepat pada tanggal as_of, cancelled, payable diabaikan) + credit note applied/confirmed.
    $i2 = $makeInvoice('INV-RICH-2', 'partially_paid', '2026-01-15', '2026-03-10', '500000');
    $addCheck($i2, PostDatedCheck::DIRECTION_RECEIVABLE, PostDatedCheck::STATUS_RECEIVED, '2026-02-01', '2026-03-05', '100000');
    $addCheck($i2, PostDatedCheck::DIRECTION_RECEIVABLE, PostDatedCheck::STATUS_CANCELLED, '2026-02-15', null, '40000');
    $addCheck($i2, PostDatedCheck::DIRECTION_PAYABLE, PostDatedCheck::STATUS_RECEIVED, '2026-02-15', null, '30000');
    $addCn($i2, 'applied', '2026-02-20', '50000');
    $addCn($i2, 'confirmed', '2026-02-01', '20000');

    // 3) Uang muka dipakai lalu dibalik (reversal_date tepat as_of dikecualikan) + CN applied + lunas setelah as_of.
    $i3 = $makeInvoice('INV-RICH-3', 'partially_paid', '2026-01-05', '2026-01-20', '800000');
    $addDp($i3, '2026-02-01', '2026-03-10', '100000');
    $addDp($i3, '2026-03-25', null, '50000');
    $addCn($i3, 'applied', '2026-03-28', '60000');

    // 4) Invoice paid hari ini tetapi masih terbuka pada as_of lampau.
    $i4 = $makeInvoice('INV-RICH-4', 'paid', '2026-01-05', '2026-02-01', '300000');
    $addReceipt($i4, '2026-04-01', 'confirmed', '300000', '0', false);

    // 5) Invoice setelah as_of tidak boleh ikut pada tanggal sebelum invoice_date.
    $i5 = $makeInvoice('INV-RICH-5', 'sent', '2026-03-15', '2026-04-15', '120000');

    foreach ([$i1, $i2, $i3, $i4, $i5] as $inv) {
        $invoicesMeta[$inv->id] = [
            'number' => $inv->invoice_number,
            'grand' => (string) $inv->getRawOriginal('grand_total'),
            'status' => $inv->status,
            'invoice_date' => Carbon::parse($inv->getRawOriginal('invoice_date'))->toDateString(),
            'due_date' => Carbon::parse($inv->getRawOriginal('due_date'))->toDateString(),
        ];
    }

    Sanctum::actingAs($this->user, ['*']);

    foreach (['2026-02-05', '2026-03-05', '2026-03-22', '2026-04-05'] as $asOf) {
        // Oracle PHP independen per invoice dari metadata fixture lokal.
        $expectedRows = [];
        $sumKeys = [
            'grand_total', 'amount_received', 'credit_note_amount', 'down_payment_applied',
            'amount_due', 'aging_current', 'aging_1_30', 'aging_31_60', 'aging_61_90', 'aging_over_90',
        ];
        $expectedTotals = array_fill_keys($sumKeys, '0.00');
        $today = Carbon::parse($asOf);
        $d1 = $today->copy()->subDays(1)->toDateString();
        $d30 = $today->copy()->subDays(30)->toDateString();
        $d31 = $today->copy()->subDays(31)->toDateString();
        $d60 = $today->copy()->subDays(60)->toDateString();
        $d61 = $today->copy()->subDays(61)->toDateString();
        $d90 = $today->copy()->subDays(90)->toDateString();

        foreach ($invoicesMeta as $id => $meta) {
            if (! in_array($meta['status'], ['sent', 'partially_paid', 'overdue', 'paid'], true) || $meta['invoice_date'] > $asOf) {
                continue;
            }

            $cnSum = '0';
            foreach ($cnMeta as $cn) {
                if ($cn['invoice_id'] === $id && $cn['status'] === 'applied' && $cn['date'] <= $asOf) {
                    $cnSum = bcadd($cnSum, $cn['total'], 2);
                }
            }

            $rcvSum = '0';
            foreach ($receiptsMeta as $rc) {
                if ($rc['invoice_id'] !== $id || ! in_array($rc['status'], ['confirmed', 'reconciled'], true) || $rc['date'] > $asOf) {
                    continue;
                }
                $part = $rc['allocated'];
                if ($rc['journal_discount']) {
                    $part = bcadd($part, $rc['discount'], 2);
                }
                if ($rc['has_slip']) {
                    $part = bcadd($part, $rc['withholding'], 2);
                }
                $rcvSum = bcadd($rcvSum, $part, 2);
            }

            foreach ($checksMeta as $chk) {
                if ($chk['invoice_id'] === $id && $chk['direction'] === PostDatedCheck::DIRECTION_RECEIVABLE
                    && $chk['status'] !== PostDatedCheck::STATUS_CANCELLED
                    && $chk['issue_date'] <= $asOf
                    && ($chk['bounced_date'] === null || $chk['bounced_date'] > $asOf)) {
                    $rcvSum = bcadd($rcvSum, $chk['amount'], 2);
                }
            }

            $dpSum = '0';
            foreach ($dpMeta as $dp) {
                if ($dp['invoice_id'] === $id && $dp['app_date'] <= $asOf && ($dp['rev_date'] === null || $dp['rev_date'] > $asOf)) {
                    $dpSum = bcadd($dpSum, $dp['amount'], 2);
                }
            }

            $due = bcsub(bcsub(bcsub($meta['grand'], $cnSum, 2), $rcvSum, 2), $dpSum, 2);
            if (bccomp($due, '0', 2) <= 0) {
                continue;
            }

            $dueDate = $meta['due_date'];
            $buckets = [
                'aging_current' => $dueDate >= $asOf ? $due : '0.00',
                'aging_1_30' => ($dueDate >= $d30 && $dueDate <= $d1) ? $due : '0.00',
                'aging_31_60' => ($dueDate >= $d60 && $dueDate <= $d31) ? $due : '0.00',
                'aging_61_90' => ($dueDate >= $d90 && $dueDate <= $d61) ? $due : '0.00',
                'aging_over_90' => $dueDate < $d90 ? $due : '0.00',
            ];

            $expectedRows[$meta['number']] = [
                'grand_total' => bcadd($meta['grand'], '0', 2),
                'amount_received' => bcadd($rcvSum, '0', 2),
                'credit_note_amount' => bcadd($cnSum, '0', 2),
                'down_payment_applied' => bcadd($dpSum, '0', 2),
                'amount_due' => bcadd($due, '0', 2),
                ...array_map(fn (string $v): string => bcadd($v, '0', 2), $buckets),
            ];

            foreach ($expectedRows[$meta['number']] as $col => $val) {
                $expectedTotals[$col] = bcadd($expectedTotals[$col], $val, 2);
            }
        }

        foreach (['original', 'base'] as $mode) {
            $response = getJson("/api/reports/ar-aging?as_of_date={$asOf}&currency_mode={$mode}&per_page=100")->assertOk();
            $data = $response->json('data');
            expect($data)->toHaveCount(count($expectedRows), "row count mismatch for {$asOf} {$mode}")
                ->and($response->json('meta.total'))->toBe(count($expectedRows))
                ->and($response->json('summary.as_of_date'))->toBe($asOf);

            foreach ($expectedTotals as $col => $expectedSum) {
                expect($response->json("summary.totals.{$col}"))->toBe($expectedSum, "summary {$col} mismatch for {$asOf} {$mode}");
            }

            foreach ($data as $row) {
                $number = $row['customer_invoice']['invoice_number'];
                expect($expectedRows)->toHaveKey($number);
                $exp = $expectedRows[$number];
                $actualAmounts = [
                    'grand_total' => $row['amounts']['grand_total'],
                    'amount_received' => $row['amounts']['amount_received'],
                    'credit_note_amount' => $row['amounts']['credit_note_amount'],
                    'down_payment_applied' => $row['amounts']['down_payment_applied'],
                    'amount_due' => $row['amounts']['amount_due'],
                    'aging_current' => $row['aging_buckets']['current'],
                    'aging_1_30' => $row['aging_buckets']['1_30'],
                    'aging_31_60' => $row['aging_buckets']['31_60'],
                    'aging_61_90' => $row['aging_buckets']['61_90'],
                    'aging_over_90' => $row['aging_buckets']['over_90'],
                ];
                foreach ($exp as $col => $expVal) {
                    expect(bccomp((string) $actualAmounts[$col], $expVal, 2))->toBe(0, "row {$col} mismatch for {$number} {$asOf} {$mode}");
                }
            }
        }
    }
});

test('it can filter by branch', function () {
    $branchA = Branch::factory()->create(['name' => 'Branch A']);
    $branchB = Branch::factory()->create(['name' => 'Branch B']);
    $fiscalYear = FiscalYear::factory()->create();

    CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-BR-A',
        'branch_id' => $branchA->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'sent',
    ]);
    CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-BR-B',
        'branch_id' => $branchB->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'sent',
    ]);

    Sanctum::actingAs($this->user, ['*']);

    getJson('/api/reports/ar-aging?branch_id=' . $branchB->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.customer_invoice.invoice_number', 'INV-BR-B');
});

test('it can export ar aging report', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-04 10:00:00'));
    Excel::fake();
    Storage::fake('public');

    Sanctum::actingAs($this->user, ['*']);
    $response = postJson('/api/reports/ar-aging/export')
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    $filename = $response->json('filename');
    expect($filename)->toStartWith('ar_aging_2026-03-04_10-00-00_');
    expect($filename)->toEndWith('.xlsx');

    Excel::assertStored('exports/' . $filename, 'public');
    Carbon::setTestNow();
});

test('it returns totals across all filtered rows not only the current page', function () {
    $customer = Customer::factory()->create();
    $fiscalYear = FiscalYear::factory()->create();

    foreach ([1, 2] as $i) {
        CustomerInvoice::factory()->create([
            'invoice_number' => 'INV-TOTAL-' . $i,
            'customer_id' => $customer->id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => '2026-01-10',
            'due_date' => '2026-02-10',
            'status' => 'sent',
            'grand_total' => 100000 * $i,
            'amount_received' => 0,
            'amount_due' => 100000 * $i,
        ]);
    }

    Sanctum::actingAs($this->user, ['*']);
    getJson('/api/reports/ar-aging?per_page=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('summary.totals.amount_due', '300000.00')
        ->assertJsonPath('summary.totals.grand_total', '300000.00')
        ->assertJsonPath('summary.as_of_date', Carbon::today()->toDateString());
});

test('it rejects mixed currencies in the aggregated scope', function () {
    Sanctum::actingAs($this->user, ['*']);

    CustomerInvoice::factory()->create([
        'currency' => 'IDR',
        'status' => 'sent',
        'due_date' => Carbon::now()->addDays(10)->format('Y-m-d'),
    ]);
    CustomerInvoice::factory()->create([
        'currency' => 'USD',
        'status' => 'sent',
        'due_date' => Carbon::now()->subDays(35)->format('Y-m-d'),
    ]);

    getJson('/api/reports/ar-aging')
        ->assertStatus(422)
        ->assertJsonValidationErrors('currency');
});

test('it ignores cancelled invoices of another currency when guarding mixed currencies', function () {
    Sanctum::actingAs($this->user, ['*']);

    CustomerInvoice::factory()->create([
        'currency' => 'IDR',
        'status' => 'sent',
        'due_date' => Carbon::now()->addDays(10)->format('Y-m-d'),
    ]);
    CustomerInvoice::factory()->create([
        'currency' => 'USD',
        'status' => 'cancelled',
        'due_date' => Carbon::now()->subDays(35)->format('Y-m-d'),
    ]);

    getJson('/api/reports/ar-aging')->assertOk();
});

test('it scales historical components to base currency by exchange rate and uses base_grand_total snapshot', function () {
    $customer = Customer::factory()->create();
    $fiscalYear = FiscalYear::factory()->create();

    $coa = CoaVersion::factory()->create(['status' => 'active']);
    $discountAccount = Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => PostArReceiptJournalAction::AR_DISCOUNT_ACCOUNT_CODE,
        'type' => 'revenue',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);

    $invoice = CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-USD-AGING',
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => '2026-01-10',
        'due_date' => '2026-02-10',
        'status' => 'partially_paid',
        'currency' => 'USD',
        'exchange_rate' => '2000.000000',
        'grand_total' => '100.00',
        'base_grand_total' => '200000.00',
        'amount_due' => '58.00',
    ]);

    $receipt = ArReceipt::factory()->create([
        'customer_id' => $customer->id,
        'receipt_date' => '2026-02-01',
        'status' => 'confirmed',
    ]);
    $entry = JournalEntry::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'posted',
        'entry_date' => '2026-02-01',
    ]);
    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $discountAccount->id,
        'debit' => 0,
        'credit' => '2.00',
    ]);
    $receipt->forceFill(['journal_entry_id' => $entry->id])->save();

    ArReceiptAllocation::create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '30.00',
        'discount_given' => '2.00',
    ]);

    CreditNote::factory()->confirmed()->create([
        'customer_id' => $customer->id,
        'customer_invoice_id' => $invoice->id,
        'fiscal_year_id' => $fiscalYear->id,
        'credit_note_date' => '2026-02-02',
        'subtotal' => '10.00',
        'grand_total' => '10.00',
        'status' => 'applied',
    ]);

    Sanctum::actingAs($this->user, ['*']);

    // Original: 100 - 10 - (30+2) = 58.
    getJson('/api/reports/ar-aging?as_of_date=2026-03-15&currency_mode=original')
        ->assertOk()
        ->assertJsonPath('data.0.amounts.amount_due', '58.00')
        ->assertJsonPath('data.0.amounts.amount_received', '32.00')
        ->assertJsonPath('summary.totals.amount_due', '58.00');

    // Base: 200000 - 10*2000 - 32*2000 = 116000 (kolom baris amount_due mentah dari mutator model, dibanding numerik).
    $baseResponse = getJson('/api/reports/ar-aging?as_of_date=2026-03-15&currency_mode=base')->assertOk();
    expect((float) $baseResponse->json('data.0.amounts.amount_due'))->toBe(116000.0)
        ->and($baseResponse->json('data.0.amounts.grand_total'))->toBe('200000.00')
        ->and($baseResponse->json('summary.totals.amount_due'))->toBe('116000.00');
});

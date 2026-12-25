<?php

use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Services\BusinessHealthCheck\BhcMetricContext;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    Storage::fake('public');
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch, [
        ...CDP_PERMISSIONS,
        'customer_invoice', 'customer_invoice.create', 'customer_invoice.export',
        'ar_aging_report', 'ar_outstanding_report', 'customer_statement_report', 'aging_dashboard',
    ]));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Faktur kena pajak lewat API, jadi jurnalnya memuat PPN keluaran.
 */
function cdpTaxedInvoice(CustomerDownPayment $downPayment, string $net, string $invoiceDate): CustomerInvoice
{
    $ulid = postJson('/api/customer-invoices', [
        'customer_id' => $downPayment->customer_id,
        'branch_id' => $downPayment->branch_id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'invoice_date' => $invoiceDate,
        'due_date' => '2026-06-30',
        'currency' => 'IDR',
        'status' => 'sent',
        'tax_group_id' => $downPayment->tax_group_id,
        'items' => [[
            'account_id' => cdpAccount('41000')->id,
            'description' => 'Jasa instalasi',
            'quantity' => 1,
            'unit_price' => $net,
            'tax_percent' => 11,
        ]],
    ])->assertCreated()->json('data.ulid');

    return CustomerInvoice::query()->where('ulid', $ulid)->sole();
}

/** Nilai bersih uang muka yang belum dipakai per tanggal, dari dokumennya. */
function cdpUnappliedNet(string $asOf): string
{
    $received = (string) CustomerDownPayment::query()->whereDate('dp_date', '<=', $asOf)->sum('amount');
    $applied = (string) CustomerDownPaymentAllocation::query()
        ->whereDate('application_date', '<=', $asOf)
        ->where(fn ($query) => $query->whereNull('reversal_date')->orWhereDate('reversal_date', '>', $asOf))
        ->sum('net_amount');

    return bcsub($received, $applied, 2);
}

/**
 * Baris ekspor sebagai [judul kolom => nilai].
 *
 * @param  array<string, mixed>  $filters
 * @return array<string, mixed>
 */
function cdpExportRow(string $url, array $filters = []): array
{
    $filename = postJson($url, $filters)->assertOk()->json('filename');
    [$headings, $row] = Excel::toArray(null, "exports/{$filename}", 'public')[0];

    return array_combine($headings, $row);
}

test('aging and the unapplied down payments tie to the ledger on every date', function () {
    $downPayment = cdpConfirmed($this->branch, ['dp_date' => '2026-06-02', 'tax_group_id' => cdpTaxGroup()->id]);
    $first = cdpTaxedInvoice($downPayment, '4000000.00', '2026-06-04');
    $second = cdpTaxedInvoice($downPayment, '9000000.00', '2026-06-05');

    cdpApply($downPayment, $first, '4440000.00', ['application_date' => '2026-06-08'])->assertCreated();
    $reversed = cdpLastAllocation();
    cdpApply($downPayment, $second, '3333333.33', ['application_date' => '2026-06-10'])->assertCreated();
    // Dibalik tanggal 12, lalu dipakai lagi tanggal 15 sampai habis.
    Carbon::setTestNow('2026-06-12 10:00:00');
    cdpReverse($reversed)->assertOk();
    Carbon::setTestNow('2026-06-15 10:00:00');
    cdpApply($downPayment, $first, '4440000.00')->assertCreated();
    cdpApply($downPayment, $second, '3326666.67')->assertCreated()->assertJsonPath('data.status', 'fully_applied');

    $expected = [
        '2026-06-03' => ['0.00', '10000000.00'],
        '2026-06-07' => ['14430000.00', '10000000.00'],
        '2026-06-08' => ['9990000.00', '6000000.00'],
        '2026-06-11' => ['6656666.67', '2996997.00'],
        '2026-06-12' => ['11096666.67', '6996997.00'],
        '2026-06-14' => ['11096666.67', '6996997.00'],
        '2026-06-15' => ['3330000.00', '0.00'],
    ];

    foreach ($expected as $asOf => [$receivables, $unapplied]) {
        expect(cdpLedgerBalance('11200', $asOf))->toBe($receivables, "11200 per {$asOf}")
            ->and(getJson("/api/reports/ar-aging?as_of_date={$asOf}")->assertOk()->json('summary.totals.amount_due'))->toBe($receivables, "aging per {$asOf}")
            ->and(getJson("/api/reports/ar-aging?as_of_date={$asOf}&currency_mode=base")->assertOk()->json('summary.totals.amount_due'))->toBe($receivables)
            ->and(bcmul(cdpLedgerBalance('21320', $asOf), '-1', 2))->toBe($unapplied, "21320 per {$asOf}")
            ->and(cdpUnappliedNet($asOf))->toBe($unapplied, "uang muka per {$asOf}");
    }

    // PPN keluaran akhirnya hanya PPN kedua faktur: PPN uang muka sudah dilepas seluruhnya.
    expect(cdpLedgerBalance('21300', '2026-06-15'))->toBe('-1430000.00');
});

test('the aging dashboard and the business health check follow the same date rule', function () {
    $downPayment = cdpConfirmed($this->branch, ['dp_date' => '2026-05-02']);
    $invoice = cdpInvoice($downPayment, '5000000.00', ['invoice_date' => '2026-05-04', 'due_date' => '2026-05-10']);
    cdpApply($downPayment, $invoice, '2000000.00', ['application_date' => '2026-05-20'])->assertCreated();
    cdpReverse(cdpLastAllocation())->assertOk();
    cdpApply($downPayment, $invoice, '500000.00')->assertCreated();

    foreach (['2026-05-19' => 5000000, '2026-05-20' => 3000000, '2026-06-14' => 3000000, '2026-06-15' => 4500000] as $asOf => $due) {
        foreach (['original', 'base'] as $mode) {
            $data = getJson("/api/aging-dashboard?as_of_date={$asOf}&currency_mode={$mode}")->assertOk();

            expect($data->json('ar_summary.total_outstanding'))->toEqual($due)
                ->and($data->json('top_overdue_customers.0.outstanding_amount'))->toEqual($due);
        }
    }

    $snapshot = app(BhcMetricContext::class)->build($this->branch->company_id, $this->branch->id, '2026-05-01', '2026-05-31');
    expect($snapshot->receivablesTotal)->toBe('3000000.00');
});

test('foreign currency applications convert at the invoice rate in base mode', function () {
    $downPayment = CustomerDownPayment::factory()->confirmed()->create(['branch_id' => $this->branch->id, 'currency' => 'USD', 'exchange_rate' => '15500']);
    $invoice = cdpInvoice($downPayment, '100.00', ['currency' => 'USD', 'exchange_rate' => '16000', 'status' => 'partially_paid']);
    // API masih menolaknya; laporan tidak boleh salah bila baris seperti ini nanti ada.
    CustomerDownPaymentAllocation::factory()->create([
        'customer_down_payment_id' => $downPayment->id,
        'customer_invoice_id' => $invoice->id,
        'application_date' => '2026-06-12',
        'amount' => '40.00',
        'net_amount' => '40.00',
    ]);

    $row = getJson('/api/reports/ar-aging?as_of_date=2026-06-12&currency_mode=base')->assertOk()->json('data.0.amounts');

    expect($row['down_payment_applied'])->toBe('640000.00')
        ->and((float) $row['amount_due'])->toBe(960000.0);
});

test('report rows, totals, and exports list the applied down payment, so each row adds up', function () {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '5000000.00');
    cdpApply($downPayment, $invoice, '1500000.00')->assertCreated();
    $amounts = [
        'grand_total' => '5000000.00',
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'down_payment_applied' => '1500000.00',
        'amount_due' => '3500000.00',
    ];
    $columns = ['Grand Total', 'Amount Received', 'Credit Note Amount', 'Down Payment Applied', 'Amount Due'];

    foreach (['ar-aging', 'ar-outstanding', 'customer-statement'] as $report) {
        $response = getJson("/api/reports/{$report}?sort_by=down_payment_applied")->assertOk();
        $exported = cdpExportRow("/api/reports/{$report}/export");

        expect($response->json('data.0.amounts'))->toBe($amounts, $report)
            ->and(array_map(fn (string $column): float => (float) $exported[$column], $columns))->toBe([5000000.0, 0.0, 0.0, 1500000.0, 3500000.0], $report);
    }

    foreach (['ar-aging', 'ar-outstanding'] as $report) {
        expect(getJson("/api/reports/{$report}")->json('summary.totals.down_payment_applied'))->toBe('1500000.00');
    }

    expect(getJson('/api/reports/customer-statement')->json('data.0.running_balance'))->toBe('3500000.00');

    $invoiceRow = cdpExportRow('/api/customer-invoices/export');
    expect((float) $invoiceRow['Down Payment Applied'])->toBe(1500000.0)
        ->and((float) $invoiceRow['Amount Due'])->toBe(3500000.0);
});

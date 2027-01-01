<?php

use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Support\Demo\DemoCalendar;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PurchasingMonthlyDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabaseSeededOnce;

use function Pest\Laravel\seed;

uses(RefreshDatabaseSeededOnce::class)->group('sample-data-seeders');

// Seed is shared across this file's tests; reset migration state so the next file re-migrates.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

/**
 * Jumlah jurnal posted per bulan jendela demo (#571).
 *
 * @return array<string, int> kunci 'YYYY-MM'
 */
function postedJournalsByMonth(): array
{
    return collect(DemoCalendar::months())
        ->mapWithKeys(fn ($month) => [
            $month->format('Y-m') => JournalEntry::query()
                ->where('status', 'posted')
                ->whereBetween('entry_date', [
                    $month->copy()->startOfMonth()->toDateString(),
                    $month->copy()->endOfMonth()->toDateString(),
                ])
                ->count(),
        ])
        ->all();
}

it('has at least one posted journal in every month of the 13-month demo window', function () {
    $perMonth = postedJournalsByMonth();

    expect($perMonth)->toHaveCount(DemoCalendar::MONTHS);

    foreach ($perMonth as $month => $count) {
        expect($count)->toBeGreaterThan(0, "Bulan {$month} tidak punya jurnal posted");
    }
});

it('has invoices, bills, receipts and payments in every month of the window', function () {
    foreach (DemoCalendar::months() as $month) {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();

        expect(CustomerInvoice::query()->whereBetween('invoice_date', [$start, $end])->count())
            ->toBeGreaterThan(0, "Bulan {$month->format('Y-m')} tanpa invoice")
            ->and(SupplierBill::query()->whereBetween('bill_date', [$start, $end])->count())
            ->toBeGreaterThan(0, "Bulan {$month->format('Y-m')} tanpa tagihan supplier")
            ->and(ArReceipt::query()->whereBetween('receipt_date', [$start, $end])->count())
            ->toBeGreaterThan(0, "Bulan {$month->format('Y-m')} tanpa penerimaan")
            ->and(ApPayment::query()->whereBetween('payment_date', [$start, $end])->count())
            ->toBeGreaterThan(0, "Bulan {$month->format('Y-m')} tanpa pembayaran");
    }
});

it('has purchase orders and goods receipts in every month of the window', function () {
    foreach (DemoCalendar::months() as $month) {
        $start = $month->copy()->startOfMonth()->toDateString();
        $end = $month->copy()->endOfMonth()->toDateString();

        expect(PurchaseOrder::query()->whereBetween('order_date', [$start, $end])->count())
            ->toBeGreaterThan(0, "Bulan {$month->format('Y-m')} tanpa pesanan pembelian")
            ->and(GoodsReceipt::query()->whereBetween('receipt_date', [$start, $end])->count())
            ->toBeGreaterThan(0, "Bulan {$month->format('Y-m')} tanpa penerimaan barang");
    }
});

it('posts a goods receipt journal and stock movement for every confirmed receipt in the window', function () {
    $receipts = GoodsReceipt::query()
        ->where('status', 'confirmed')
        ->where(function ($query) {
            foreach (DemoCalendar::months() as $month) {
                $prefix = PurchasingMonthlyDemoSeeder::GR_PREFIX . $month->format('Ym');
                $query->orWhere('gr_number', 'like', $prefix . '-%');
            }
        })
        ->get();

    expect($receipts)->not->toBeEmpty();

    foreach ($receipts as $receipt) {
        expect($receipt->journal_entry_id)->not->toBeNull("GR {$receipt->gr_number} belum punya jurnal")
            ->and(StockMovement::query()
                ->where('reference_type', GoodsReceipt::class)
                ->where('reference_id', $receipt->id)
                ->exists())->toBeTrue("GR {$receipt->gr_number} belum punya pergerakan stok");
    }
});

it('never lets a monthly supplier return drive stock negative', function () {
    $negative = DB::table('stock_movements')
        ->where('balance_after', '<', 0)
        ->count();

    expect($negative)->toBe(0);
});

it('keeps the GL accounts receivable and payable equal to their subledgers', function () {
    $arSubledger = (float) CustomerInvoice::query()
        ->whereIn('status', ['sent', 'partially_paid', 'paid', 'overdue'])
        ->sum('amount_due');
    $apSubledger = (float) SupplierBill::query()
        ->whereIn('status', ['confirmed', 'partially_paid', 'paid', 'overdue'])
        ->sum('amount_due');

    $arGl = glNetForCode('11200', 'debit');
    $apGl = glNetForCode('21100', 'credit');

    expect(round($arGl, 2))->toBe(round($arSubledger, 2))
        ->and(round($apGl, 2))->toBe(round($apSubledger, 2));
});

it('keeps the posted ledger balanced across the whole window', function () {
    $totals = DB::table('journal_entry_lines')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.status', 'posted')
        ->selectRaw(
            'COALESCE(SUM(journal_entry_lines.debit),0) as dr, '
            . 'COALESCE(SUM(journal_entry_lines.credit),0) as cr',
        )
        ->first();

    expect(round((float) $totals->dr, 2))->toBe(round((float) $totals->cr, 2));
});

it('keeps the monthly AR and AP demo seeders idempotent', function () {
    // Dataset awal sudah di-seed sekali oleh RefreshDatabaseSeededOnce (Run 1); seed di bawah
    // dijalankan di dalam transaksi test (di-rollback) sebagai replay (Run 2) untuk uji idempotensi.
    $tables = [
        'customer_invoices', 'ar_receipts', 'supplier_bills', 'ap_payments', 'journal_entries',
        'purchase_orders', 'goods_receipts', 'supplier_returns', 'stock_movements',
    ];
    $before = collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();
    $monthsBefore = postedJournalsByMonth();

    seed(DatabaseSeeder::class);

    $after = collect($tables)->mapWithKeys(fn (string $t) => [$t => DB::table($t)->count()])->all();

    expect($after)->toBe($before)
        ->and(postedJournalsByMonth())->toBe($monthsBefore);
});

it('keeps FY 2025 closed while FY 2026 and the current fiscal year stay open', function () {
    $currentYear = (string) now()->year;

    // Tahun historis (sebelum 2026) ditutup; FY 2026 tetap terbuka sebagai basis data demo
    // dan fixtur 2026, bersama tahun berjalan saat rollover.
    expect(FiscalYear::query()->where('name', '2025')->value('status'))->toBe('closed')
        ->and(FiscalYear::query()->where('name', '2026')->value('status'))->toBe('open')
        ->and(FiscalYear::query()->where('name', $currentYear)->value('status'))->toBe('open');
});

it('archives the CoA of FY 2025 and keeps the FY 2026 and current year CoAs active', function () {
    $historicalYearId = FiscalYear::query()->where('name', '2025')->value('id');
    $baselineYearId = FiscalYear::query()->where('name', '2026')->value('id');
    $currentYearId = FiscalYear::query()->where('name', (string) now()->year)->value('id');

    expect(DB::table('coa_versions')->where('fiscal_year_id', $historicalYearId)->pluck('status')->unique()->all())
        ->toBe(['archived'])
        ->and(DB::table('coa_versions')->where('fiscal_year_id', $baselineYearId)->where('status', 'active')->exists())
        ->toBeTrue()
        ->and(DB::table('coa_versions')->where('fiscal_year_id', $currentYearId)->where('status', 'active')->exists())
        ->toBeTrue();
});

it('closes the historical fiscal year once and keeps its period closings unchanged on re-seed', function () {
    $historicalYearId = FiscalYear::query()->where('name', '2025')->value('id');
    $closingsBefore = DB::table('period_closings')->where('fiscal_year_id', $historicalYearId)
        ->orderBy('id')->get(['id', 'status', 'closing_type', 'period_month'])->all();
    $journalsBefore = JournalEntry::query()->count();

    seed(DatabaseSeeder::class);

    expect(DB::table('period_closings')->where('fiscal_year_id', $historicalYearId)
        ->orderBy('id')->get(['id', 'status', 'closing_type', 'period_month'])->all())
        ->toEqual($closingsBefore)
        ->and(JournalEntry::query()->count())->toBe($journalsBefore);
});

/**
 * Saldo GL satu akun aktif (COA aktif) dari jurnal posted.
 * $side 'debit' = dr-cr, 'credit' = cr-dr.
 */
function glNetForCode(string $code, string $side): float
{
    $row = DB::table('journal_entry_lines')
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->join('coa_versions', 'coa_versions.id', '=', 'accounts.coa_version_id')
        ->where('coa_versions.status', 'active')
        ->where('journal_entries.status', 'posted')
        ->where('accounts.code', $code)
        ->selectRaw(
            'COALESCE(SUM(journal_entry_lines.debit),0) as dr, '
            . 'COALESCE(SUM(journal_entry_lines.credit),0) as cr',
        )
        ->first();

    return $side === 'debit'
        ? (float) $row->dr - (float) $row->cr
        : (float) $row->cr - (float) $row->dr;
}

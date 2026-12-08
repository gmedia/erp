<?php

use App\Models\CashAdvance;
use App\Models\ExchangeRate;
use App\Models\ExpenseClaim;
use App\Models\FxRevaluation;
use App\Models\LandedCost;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use Database\Seeders\CashAdvanceExpenseClaimDemoSeeder;
use Database\Seeders\ExchangeRateDemoSeeder;
use Database\Seeders\FxRevaluationDemoSeeder;
use Database\Seeders\LandedCostDemoSeeder;
use Database\Seeders\PettyCashTransactionDemoSeeder;
use Database\Seeders\WmsLotSerialSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshDatabaseSeededOnce;

uses(RefreshDatabaseSeededOnce::class)->group('treasury');

// Seed dibagi antar test di berkas ini; reset state migrasi agar berkas berikutnya migrate ulang.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

/**
 * Tabel yang disentuh seeder demo #1161 beserta kolom teks yang terlihat pengguna.
 *
 * @var array<string, list<string>>
 */
const FX_TREASURY_VISIBLE_COLUMNS = [
    'exchange_rates' => ['source', 'notes'],
    'fx_revaluations' => ['revaluation_number', 'notes'],
    'fx_revaluation_lines' => ['document_number', 'partner_name'],
    'cash_advances' => ['advance_number', 'purpose', 'rejection_reason'],
    'expense_claims' => ['claim_number', 'notes', 'rejection_reason'],
    'expense_claim_lines' => ['description'],
    'petty_cash_transactions' => ['transaction_number', 'description'],
    'landed_costs' => ['landed_cost_number', 'notes'],
    'landed_cost_lines' => ['description'],
    'product_lots' => ['lot_number', 'notes'],
    'product_serials' => ['serial_number', 'notes'],
];

/**
 * @return array<string, int>
 */
function fxTreasuryCounts(): array
{
    $counts = [];

    foreach (array_keys(FX_TREASURY_VISIBLE_COLUMNS) as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    $counts['landed_cost_allocations'] = DB::table('landed_cost_allocations')->count();

    return $counts;
}

/**
 * @return list<string>
 */
function fxTreasuryStatuses(string $modelClass): array
{
    return $modelClass::query()->distinct()->pluck('status')->sort()->values()->all();
}

it('mengisi kurs komersial dan pajak KMK untuk USD, SGD, dan EUR terhadap IDR', function () {
    foreach (['USD', 'SGD', 'EUR'] as $currency) {
        foreach ([ExchangeRate::TYPE_COMMERCIAL_PSAK10, ExchangeRate::TYPE_TAX_KMK] as $type) {
            $rates = ExchangeRate::query()
                ->where('from_currency', $currency)
                ->where('to_currency', 'IDR')
                ->where('rate_type', $type)
                ->where('company_id', 1)
                ->get();

            expect($rates)->not->toBeEmpty("{$currency} {$type} harus punya kurs");
            expect($rates->every(fn (ExchangeRate $rate) => bccomp((string) $rate->rate, '0', 6) > 0))->toBeTrue();
        }
    }

    // Kurs pajak tidak pernah sama dengan kurs komersial pada periode yang sama.
    $usdMonth = ExchangeRate::query()->where('from_currency', 'USD')->orderBy('effective_from')->first()->effective_from;
    $commercial = ExchangeRate::query()->where('from_currency', 'USD')->where('rate_type', ExchangeRate::TYPE_COMMERCIAL_PSAK10)->whereDate('effective_from', $usdMonth)->value('rate');
    $tax = ExchangeRate::query()->where('from_currency', 'USD')->where('rate_type', ExchangeRate::TYPE_TAX_KMK)->whereDate('effective_from', $usdMonth)->value('rate');

    expect($commercial)->not->toBe($tax);
});

it('mengisi seluruh stage revaluasi FX beserta baris rinciannya', function () {
    expect(fxTreasuryStatuses(FxRevaluation::class))->toBe(['draft', 'posted', 'reversed']);

    foreach (FxRevaluation::query()->with('lines')->get() as $revaluation) {
        expect($revaluation->lines)->not->toBeEmpty();
        expect(bcsub((string) $revaluation->total_unrealized_gain, (string) $revaluation->total_unrealized_loss, 2))
            ->toBe((string) $revaluation->net_unrealized_fx);
        expect($revaluation->journal_entry_id)->toBeNull();
    }
});

it('mengisi seluruh stage uang muka dan klaim biaya dengan nominal konsisten', function () {
    expect(fxTreasuryStatuses(CashAdvance::class))
        ->toBe(['approved', 'cancelled', 'disbursed', 'draft', 'partially_settled', 'pending_approval', 'settled']);
    expect(fxTreasuryStatuses(ExpenseClaim::class))
        ->toBe(['approved', 'cancelled', 'draft', 'paid', 'pending_approval', 'posted', 'rejected']);

    foreach (ExpenseClaim::query()->with('lines')->get() as $claim) {
        expect($claim->lines)->not->toBeEmpty();
        expect(bcadd((string) $claim->lines->sum('amount'), '0', 2))->toBe((string) $claim->total_amount);
    }

    $settled = CashAdvance::query()->where('status', CashAdvance::STATUS_SETTLED)->firstOrFail();
    expect(bcadd((string) $settled->settled_amount, (string) $settled->returned_amount, 2))->toBe((string) $settled->amount);
});

it('mengisi stage kas kecil dan menjaga saldo dana sesuai transaksi diposting', function () {
    expect(fxTreasuryStatuses(PettyCashTransaction::class))->toBe(['cancelled', 'draft', 'posted']);

    $fund = PettyCashFund::query()->where('code', 'KK-PST-01')->firstOrFail();
    $expected = '0.00';

    foreach (PettyCashTransaction::query()->where('status', 'posted')->get() as $transaction) {
        $expected = in_array($transaction->type, ['opening', 'replenishment'], true)
            ? bcadd($expected, (string) $transaction->amount, 2)
            : bcsub($expected, (string) $transaction->amount, 2);
    }

    expect((string) $fund->current_balance)->toBe($expected);
    expect(bccomp((string) $fund->current_balance, (string) $fund->imprest_limit, 2))->toBeLessThanOrEqual(0);
});

it('mengisi stage landed cost; alokasi hanya pada dokumen yang pernah diposting dan totalnya sama', function () {
    expect(fxTreasuryStatuses(LandedCost::class))->toBe(['cancelled', 'draft', 'posted']);

    foreach (LandedCost::query()->with(['lines', 'allocations'])->get() as $landedCost) {
        expect($landedCost->lines)->not->toBeEmpty();

        if ($landedCost->status === LandedCost::STATUS_DRAFT) {
            expect($landedCost->allocations)->toBeEmpty();

            continue;
        }

        expect($landedCost->allocations)->not->toBeEmpty();
        expect(bcadd((string) $landedCost->allocations->sum('allocated_amount'), '0', 2))
            ->toBe((string) $landedCost->base_total_cost);
    }
});

it('mengisi seluruh stage lot dan nomor seri WMS', function () {
    expect(fxTreasuryStatuses(ProductLot::class))->toBe(['active', 'depleted', 'expired', 'quarantine']);
    expect(fxTreasuryStatuses(ProductSerial::class))->toBe(['dispatched', 'in_stock', 'reserved', 'returned', 'scrapped']);

    $depleted = ProductLot::query()->where('status', ProductLot::STATUS_DEPLETED)->firstOrFail();
    expect(bccomp((string) $depleted->qty_on_hand, '0', 2))->toBe(0);

    $expired = ProductLot::query()->where('status', ProductLot::STATUS_EXPIRED)->firstOrFail();
    expect($expired->expiry_date->isPast())->toBeTrue();
});

it('idempoten: seed ulang tidak menambah baris dan tidak menyentuh stok maupun jurnal', function () {
    $before = fxTreasuryCounts();
    $stockMovements = DB::table('stock_movements')->count();
    $journals = DB::table('journal_entries')->count();

    foreach ([
        ExchangeRateDemoSeeder::class,
        FxRevaluationDemoSeeder::class,
        CashAdvanceExpenseClaimDemoSeeder::class,
        PettyCashTransactionDemoSeeder::class,
        LandedCostDemoSeeder::class,
        WmsLotSerialSampleDataSeeder::class,
    ] as $seeder) {
        $this->seed($seeder);
    }

    expect(fxTreasuryCounts())->toBe($before);
    expect(DB::table('stock_movements')->count())->toBe($stockMovements);
    expect(DB::table('journal_entries')->count())->toBe($journals);

    // Dokumen demo ini tidak boleh merujuk jurnal apa pun.
    foreach (['fx_revaluations', 'expense_claims', 'petty_cash_transactions'] as $table) {
        expect(DB::table($table)->whereNotNull('journal_entry_id')->count())->toBe(0, $table);
    }
    expect(DB::table('cash_advances')->whereNotNull('disbursement_journal_entry_id')->count())->toBe(0);
});

it('idempoten pada db:seed penuh dua kali', function () {
    $before = fxTreasuryCounts();

    $this->seed();

    expect(fxTreasuryCounts())->toBe($before);
});

it('tidak memuat kata terlarang aturan 6 atau aturan 0 pada teks yang terlihat pengguna', function () {
    $forbidden = ['sample', 'dummy', 'test', 'contoh', 'lorem', 'gmedia'];

    foreach (FX_TREASURY_VISIBLE_COLUMNS as $table => $columns) {
        foreach ($columns as $column) {
            foreach (DB::table($table)->whereNotNull($column)->pluck($column) as $value) {
                foreach ($forbidden as $word) {
                    expect(strtolower((string) $value))->not->toContain($word, "{$table}.{$column}: {$value}");
                }
            }
        }
    }
});

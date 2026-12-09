<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Actions\CashAdvances\DisburseCashAdvanceAction;
use App\Actions\CashAdvances\SubmitCashAdvanceAction;
use App\Actions\Currency\PostFxRevaluationAction;
use App\Actions\Currency\ReverseFxRevaluationAction;
use App\Actions\ExpenseClaims\PayExpenseClaimAction;
use App\Actions\ExpenseClaims\PostExpenseClaimAction;
use App\Actions\ExpenseClaims\SubmitExpenseClaimAction;
use App\Actions\PettyCash\PostPettyCashTransactionAction;
use App\Actions\Wms\PostLandedCostAction;
use App\Events\ApprovalRequestApproved;
use App\Models\ApprovalRequest;
use App\Models\CashAdvance;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\ExchangeRate;
use App\Models\ExpenseClaim;
use App\Models\FxRevaluation;
use App\Models\LandedCost;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\SupplierBill;
use App\Models\User;
use App\Support\Demo\DemoCalendar;
use Database\Seeders\CashAdvanceExpenseClaimDemoSeeder;
use Database\Seeders\ExchangeRateDemoSeeder;
use Database\Seeders\FxRevaluationDemoSeeder;
use Database\Seeders\LandedCostDemoSeeder;
use Database\Seeders\PettyCashTransactionDemoSeeder;
use Database\Seeders\WmsLotSerialSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 * Jumlah dokumen transaksi besar yang tidak boleh berubah akibat seed ulang.
 *
 * @return array<string, int>
 */
function fxTreasuryGuardedCounts(): array
{
    return [
        'customer_invoices' => CustomerInvoice::query()->count(),
        'supplier_bills' => SupplierBill::query()->count(),
        // Skema tidak punya tabel inventory_valuations; pergerakan stok adalah sumber nilai persediaan.
        'stock_movements' => DB::table('stock_movements')->count(),
    ];
}

function fxTreasuryAdmin(): User
{
    return User::query()->where('email', config('app.admin'))->firstOrFail();
}

/**
 * Jalankan aksi produksi sebagai Admin di dalam transaksi yang selalu di-rollback.
 */
function fxTreasuryAsAdmin(callable $callback): void
{
    DB::beginTransaction();

    try {
        Auth::setUser(fxTreasuryAdmin());
        $callback();
    } finally {
        DB::rollBack();
        Auth::forgetUser();
    }
}

function fxTreasuryCashAccountId(): int
{
    return (int) DB::table('accounts')
        ->where('coa_version_id', DemoCalendar::currentCoaVersionId())
        ->where('code', '11110')
        ->value('id');
}

/**
 * Setujui satu-satunya approval request pending milik dokumen sebagai Admin.
 */
function fxTreasuryApprove(object $document): void
{
    $request = ApprovalRequest::query()
        ->where('approvable_type', $document->getMorphClass())
        ->where('approvable_id', $document->getKey())
        ->where('status', 'pending')
        ->firstOrFail();

    $adminId = (int) fxTreasuryAdmin()->id;

    app(ApproveApprovalRequestAction::class)->execute(
        $request,
        $request->steps()->where('status', 'pending')->firstOrFail(),
        $adminId,
        null,
    );

    // Aksi mengirim event lewat DB::afterCommit, yang tidak jalan di dalam transaksi rollback tes.
    // Kirim ulang secara eksplisit agar listener Mirror* mencerminkan status dokumen seperti produksi.
    ApprovalRequestApproved::dispatch($request->refresh(), $adminId, true);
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

it('memberi Kantor Pusat kurs komersial dan KMK aktif tanpa menyentuh USD yang dipakai E2E', function () {
    $headOfficeId = (int) DB::table('branches')->orderBy('id')->value('id');
    $today = now()->toDateString();

    foreach (['SGD', 'EUR', 'JPY'] as $currency) {
        foreach ([ExchangeRate::TYPE_COMMERCIAL_PSAK10, ExchangeRate::TYPE_TAX_KMK] as $type) {
            $active = ExchangeRate::query()
                ->where('branch_id', $headOfficeId)
                ->where('from_currency', $currency)
                ->where('rate_type', $type)
                ->whereDate('effective_from', '<=', $today)
                ->where(fn ($query) => $query->whereNull('effective_to')->orWhereDate('effective_to', '>=', $today))
                ->get();

            expect($active)->toHaveCount(1, "{$currency} {$type} harus aktif di Kantor Pusat");
            expect(bccomp((string) $active->first()->rate, '0', 6))->toBe(1);
        }
    }

    expect(ExchangeRate::query()->where('branch_id', $headOfficeId)->where('from_currency', 'USD')->exists())->toBeFalse();

    $before = ExchangeRate::query()->count();
    (new ExchangeRateDemoSeeder)->run();
    expect(ExchangeRate::query()->count())->toBe($before);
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
        $linesTotal = $claim->lines->reduce(
            fn (string $carry, $line): string => bcadd($carry, (string) $line->amount, 2),
            '0.00',
        );
        expect($linesTotal)->toBe((string) $claim->total_amount);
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
        $allocated = $landedCost->allocations->reduce(
            fn (string $carry, $allocation): string => bcadd($carry, (string) $allocation->allocated_amount, 2),
            '0.00',
        );
        expect($allocated)->toBe((string) $landedCost->base_total_cost);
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
    $guarded = fxTreasuryGuardedCounts();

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
    expect(fxTreasuryGuardedCounts())->toBe($guarded);
    expect(Company::query()->count())->toBe(1);

    // Dokumen demo ini tidak boleh merujuk jurnal apa pun.
    foreach (['fx_revaluations', 'expense_claims', 'petty_cash_transactions'] as $table) {
        expect(DB::table($table)->whereNotNull('journal_entry_id')->count())->toBe(0, $table);
    }
    expect(DB::table('cash_advances')->whereNotNull('disbursement_journal_entry_id')->count())->toBe(0);
});

it('idempoten pada db:seed penuh dua kali', function () {
    $before = fxTreasuryCounts();
    $guarded = fxTreasuryGuardedCounts();

    $this->seed();

    expect(fxTreasuryCounts())->toBe($before);
    expect(fxTreasuryGuardedCounts())->toBe($guarded);
    expect(Company::query()->count())->toBe(1);
});

it('tidak memuat kata terlarang aturan 6 atau aturan 0 pada teks yang terlihat pengguna', function () {
    $forbidden = ['sample', 'dummy', 'test', 'contoh', 'sampel', 'lorem', 'gmedia'];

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

it('menautkan seluruh model ber-ULID publik dengan ULID valid', function () {
    foreach ([
        ExchangeRate::class, FxRevaluation::class, CashAdvance::class, ExpenseClaim::class,
        PettyCashTransaction::class, LandedCost::class, ProductLot::class, ProductSerial::class,
    ] as $model) {
        $ulids = $model::query()->pluck('ulid');

        expect($ulids)->not->toBeEmpty($model);
        expect($ulids->every(fn ($ulid) => is_string($ulid) && Str::isUlid($ulid)))->toBeTrue($model);
    }
});

it('menempatkan seluruh dokumen actionable pada tahun fiskal terbuka saat ini', function () {
    $fiscalYear = DemoCalendar::currentFiscalYear();

    expect($fiscalYear)->not->toBeNull();

    $actionable = [
        'fx_revaluations' => [FxRevaluation::query()->where('status', 'draft'), 'revaluation_date'],
        'landed_costs' => [LandedCost::query()->where('status', 'draft'), 'cost_date'],
        'cash_advances' => [CashAdvance::query()->whereIn('status', ['draft', 'pending_approval', 'approved']), 'request_date'],
        'expense_claims' => [ExpenseClaim::query()->whereIn('status', ['draft', 'pending_approval', 'approved']), 'claim_date'],
        'petty_cash_transactions' => [PettyCashTransaction::query()->where('status', 'draft'), 'transaction_date'],
    ];

    foreach ($actionable as $table => [$query, $column]) {
        $rows = $query->get();

        expect($rows)->not->toBeEmpty($table);

        foreach ($rows as $row) {
            $date = $row->{$column}->toDateString();

            expect($date >= $fiscalYear->start_date->toDateString() && $date <= $fiscalYear->end_date->toDateString())
                ->toBeTrue("{$table} {$date} di luar tahun fiskal {$fiscalYear->name}");
        }
    }
});

it('menyiapkan alur persetujuan aktif dan approval request yang cocok untuk dokumen menunggu persetujuan', function () {
    foreach ([CashAdvance::class, ExpenseClaim::class] as $model) {
        expect(DB::table('approval_flows')->where('approvable_type', $model)->where('is_active', true)->count())->toBe(1);

        $document = $model::query()->where('status', 'pending_approval')->firstOrFail();
        $request = ApprovalRequest::query()->where('approvable_type', $model)->where('approvable_id', $document->id)->firstOrFail();

        expect($request->status)->toBe('pending');
        expect($request->steps()->where('status', 'pending')->count())->toBe(1);
        expect($document->forbidsSelfApprovalUserIds())->not->toContain((int) fxTreasuryAdmin()->id);
    }
});

it('menjaga kepemilikan klaim terhubung uang muka dan status settlement yang mungkin', function () {
    $claims = ExpenseClaim::query()->whereNotNull('cash_advance_id')->with('cashAdvance')->get();

    expect($claims)->not->toBeEmpty();

    foreach ($claims as $claim) {
        expect($claim->employee_id)->toBe($claim->cashAdvance->employee_id);
        expect($claim->branch_id)->toBe($claim->cashAdvance->branch_id);
        // Penyelesaian tanpa kelebihan reimburse langsung `paid` (PostExpenseClaimAction).
        expect($claim->status)->toBe(ExpenseClaim::STATUS_PAID);
        expect(bccomp((string) $claim->excess_reimburse_amount, '0', 2))->toBe(0);
    }

    // Klaim `posted` adalah standalone yang menunggu pembayaran.
    expect(ExpenseClaim::query()->where('status', 'posted')->whereNotNull('cash_advance_id')->count())->toBe(0);
});

it('draf revaluasi FX dapat diposting lalu dibalik tanpa error', function () {
    fxTreasuryAsAdmin(function () {
        $draft = FxRevaluation::query()->where('status', 'draft')->firstOrFail();

        $posted = app(PostFxRevaluationAction::class)->execute($draft->id);
        expect($posted->status)->toBe(FxRevaluation::STATUS_POSTED);
        expect($posted->journal_entry_id)->not->toBeNull();

        $reversed = app(ReverseFxRevaluationAction::class)->execute($posted->id);
        expect($reversed->status)->toBe(FxRevaluation::STATUS_REVERSED);
    });
});

it('draf transaksi kas kecil dapat diposting Admin tanpa 403 atau 422', function () {
    fxTreasuryAsAdmin(function () {
        $draft = PettyCashTransaction::query()->where('status', 'draft')->firstOrFail();

        $posted = app(PostPettyCashTransactionAction::class)->execute($draft);

        expect($posted->status)->toBe(PettyCashTransaction::STATUS_POSTED);
        expect($posted->journal_entry_id)->not->toBeNull();
    });
});

it('draf landed cost dapat diposting tanpa error', function () {
    fxTreasuryAsAdmin(function () {
        $draft = LandedCost::query()->where('status', 'draft')->firstOrFail();

        $posted = app(PostLandedCostAction::class)->execute($draft, (int) fxTreasuryAdmin()->id);

        expect($posted->status)->toBe(LandedCost::STATUS_POSTED);
        expect($posted->allocations()->count())->toBeGreaterThan(0);
    });
});

it('uang muka: ajukan draf, setujui, lalu cairkan tanpa error', function () {
    fxTreasuryAsAdmin(function () {
        $draft = CashAdvance::query()->where('status', 'draft')->firstOrFail();
        // Pengaju = pembuat draf (non-Admin); Admin menyetujui tanpa terhalang pemisahan tugas.
        Auth::setUser(User::query()->findOrFail($draft->created_by));
        $submitted = app(SubmitCashAdvanceAction::class)->execute($draft);
        Auth::setUser(fxTreasuryAdmin());
        expect($submitted->status)->toBe(CashAdvance::STATUS_PENDING_APPROVAL);
        fxTreasuryApprove($submitted);

        $pending = CashAdvance::query()->where('status', 'pending_approval')->where('id', '!=', $draft->id)->firstOrFail();
        fxTreasuryApprove($pending);
        expect($pending->refresh()->status)->toBe(CashAdvance::STATUS_APPROVED);

        $approved = $draft->refresh();
        expect($approved->status)->toBe(CashAdvance::STATUS_APPROVED);

        $disbursed = app(DisburseCashAdvanceAction::class)->execute($approved, fxTreasuryCashAccountId());
        expect($disbursed->status)->toBe(CashAdvance::STATUS_DISBURSED);
    });
});

it('klaim biaya: ajukan, setujui, posting, dan bayar tanpa error', function () {
    fxTreasuryAsAdmin(function () {
        $draft = ExpenseClaim::query()->where('status', 'draft')->firstOrFail();
        Auth::setUser(User::query()->findOrFail($draft->created_by));
        $submitted = app(SubmitExpenseClaimAction::class)->execute($draft);
        Auth::setUser(fxTreasuryAdmin());
        expect($submitted->status)->toBe(ExpenseClaim::STATUS_PENDING_APPROVAL);

        $pending = ExpenseClaim::query()->where('status', 'pending_approval')->where('id', '!=', $draft->id)->firstOrFail();
        fxTreasuryApprove($pending);
        expect($pending->refresh()->status)->toBe(ExpenseClaim::STATUS_APPROVED);

        $approved = ExpenseClaim::query()->where('status', 'approved')->firstOrFail();
        $posted = app(PostExpenseClaimAction::class)->execute($approved);
        expect($posted->status)->toBe(ExpenseClaim::STATUS_POSTED);

        $paid = app(PayExpenseClaimAction::class)->execute($posted, fxTreasuryCashAccountId(), '1.000000', now()->toDateString());
        expect($paid->status)->toBe(ExpenseClaim::STATUS_PAID);
    });
});

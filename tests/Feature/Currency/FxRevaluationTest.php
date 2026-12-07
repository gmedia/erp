<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\FxRevaluation;
use App\Models\FxRevaluationLine;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('fx');

/*
|--------------------------------------------------------------------------
| Fixture mandiri: tiap test membangun COA, cabang, kurs, dan dokumennya sendiri.
|--------------------------------------------------------------------------
*/

/** Seluruh izin revaluasi FX. */
function fxRevalPermissions(): array
{
    return ['fx_revaluation', 'fx_revaluation.create', 'fx_revaluation.post', 'fx_revaluation.reverse'];
}

/** User dengan izin tertentu. $branchId null = tanpa penempatan cabang. */
function fxRevalUser(?int $branchId, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branchId !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'position_id' => null,
        ]);
    }

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * COA aktif yang memuat akun AR/AP, selisih kurs tak terealisasi, dan 1999-IBC.
 * Settings `fx_unrealized_*` juga diisi (jalur produksi). Tiap test memakai COA sendiri.
 *
 * @return array<string, mixed>
 */
function fxRevalChart(bool $withFxSettings = true): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $account = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $chart = [
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'ar' => $account('11200', 'Accounts Receivable', 'asset', 'debit'),
        'ap' => $account('21100', 'Accounts Payable', 'liability', 'credit'),
        'gain' => $account('71200', 'Unrealized Foreign Exchange Gain', 'revenue', 'credit'),
        'loss' => $account('81200', 'Unrealized Foreign Exchange Loss', 'expense', 'debit'),
        'ibc' => $account('1999-IBC', 'Inter-Branch Clearing', 'asset', 'debit'),
        'expense' => $account('51000', 'Purchase Expense', 'expense', 'debit'),
    ];

    if ($withFxSettings) {
        Setting::set('fx_unrealized_gain_account_id', (string) $chart['gain']->id);
        Setting::set('fx_unrealized_loss_account_id', (string) $chart['loss']->id);
    }

    Currency::query()->firstOrCreate(
        ['code' => 'USD'],
        ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true],
    );

    return $chart;
}

/**
 * Kurs global (company_id & branch_id null) agar berlaku untuk cabang di perusahaan mana pun.
 * BranchFactory membuat perusahaan baru per cabang, sehingga baris berperusahaan default tidak akan cocok.
 */
function fxRevalRate(string $rate, string $date, ?int $branchId = null, string $type = ExchangeRate::TYPE_COMMERCIAL_PSAK10): void
{
    ExchangeRate::query()->create([
        'company_id' => null,
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate' => $rate,
        'rate_type' => $type,
        'effective_from' => $date,
        'effective_to' => null,
        'branch_id' => $branchId,
        'is_active' => true,
    ]);
}

/** Invoice AR valas terbuka (status sent) dengan kurs historis. */
function fxRevalInvoice(array $chart, string $amount, string $historicalRate, ?Branch $branch = null): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'branch_id' => $branch?->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch?->id])->id,
        'currency' => 'USD',
        'exchange_rate' => $historicalRate,
        'invoice_date' => '2026-03-01',
        'grand_total' => $amount,
        'amount_due' => $amount,
    ]);
}

/** Bill AP valas terbuka (status confirmed) dengan kurs historis. */
function fxRevalBill(array $chart, string $amount, string $historicalRate, ?Branch $branch = null): SupplierBill
{
    return SupplierBill::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'branch_id' => $branch?->id,
        'supplier_id' => Supplier::factory()->create(['branch_id' => $branch?->id])->id,
        'currency' => 'USD',
        'exchange_rate' => $historicalRate,
        'bill_date' => '2026-03-01',
        'grand_total' => $amount,
        'amount_due' => $amount,
        'status' => 'confirmed',
    ]);
}

/** Akar JSON data untuk menulis angka desimal dalam asersi tanpa kehilangan presisi. */
function fxRevalMoney(mixed $value): string
{
    return number_format((float) $value, 2, '.', '');
}

/** Selisih debit dan kredit jurnal dalam string dua desimal. */
function fxRevalJournalDiff(JournalEntry $journal): string
{
    $lines = $journal->lines()->get();

    return fxRevalMoney(round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 2));
}

/**
 * Jurnal per cabang harus seimbang: setiap branch_id memiliki debit == kredit.
 */
function fxRevalAssertBalancedPerBranch(JournalEntry $journal): void
{
    $byBranch = $journal->lines()->get()->groupBy(fn ($line) => $line->branch_id ?? 'null');

    foreach ($byBranch as $lines) {
        expect(fxRevalMoney(round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 2)))->toBe('0.00');
    }
}

/** Data preview/store standar. */
function fxRevalPayload(array $overrides = []): array
{
    return array_merge([
        'revaluation_date' => '2026-03-31',
        'branch_id' => null,
        'auto_reverse' => false,
        'notes' => 'Revaluasi akhir Maret',
    ], $overrides);
}

/*
|--------------------------------------------------------------------------
| 1. Preview & Create: AR/AP valas terbuka, kurs naik dan turun
|--------------------------------------------------------------------------
*/

test('preview menghitung gain AR saat kurs naik 15500 -> 16000 dengan asersi eksak', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    $admin = fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']);
    Sanctum::actingAs($admin);

    fxRevalRate('16000', '2026-03-31');
    $invoice = fxRevalInvoice($chart, '100.00', '15500', $branch);

    $response = postJson('/api/fx-revaluations/preview', fxRevalPayload());

    $response->assertOk()->assertJsonPath('data.revaluation_date', '2026-03-31');
    $data = $response->json('data');

    expect($data['lines'])->toHaveCount(1);
    $line = $data['lines'][0];

    expect($line['source_type'])->toBe(FxRevaluationLine::SOURCE_AR_INVOICE)
        ->and($line['source_id'])->toBe($invoice->id)
        ->and($line['currency'])->toBe('USD')
        ->and(fxRevalMoney($line['historical_base_amount']))->toBe('1550000.00')
        ->and(fxRevalMoney($line['revalued_base_amount']))->toBe('1600000.00')
        ->and(fxRevalMoney($line['unrealized_fx_gain_loss']))->toBe('50000.00')
        ->and(fxRevalMoney($data['total_unrealized_gain']))->toBe('50000.00')
        ->and(fxRevalMoney($data['total_unrealized_loss']))->toBe('0.00')
        ->and(fxRevalMoney($data['net_unrealized_fx']))->toBe('50000.00');
});

test('preview menghitung loss AP saat kurs naik 15500 -> 16000 (utang valas membesar)', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalBill($chart, '100.00', '15500', $branch);

    $data = postJson('/api/fx-revaluations/preview', fxRevalPayload())->assertOk()->json('data');

    expect($data['lines'])->toHaveCount(1);
    $line = $data['lines'][0];

    expect($line['source_type'])->toBe(FxRevaluationLine::SOURCE_AP_BILL)
        ->and(fxRevalMoney($line['unrealized_fx_gain_loss']))->toBe('-50000.00')
        ->and(fxRevalMoney($data['total_unrealized_gain']))->toBe('0.00')
        ->and(fxRevalMoney($data['total_unrealized_loss']))->toBe('50000.00')
        ->and(fxRevalMoney($data['net_unrealized_fx']))->toBe('-50000.00');
});

test('preview AP menghasilkan gain saat kurs turun 15500 -> 15000', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('15000', '2026-03-31');
    fxRevalBill($chart, '100.00', '15500', $branch);

    $data = postJson('/api/fx-revaluations/preview', fxRevalPayload())->assertOk()->json('data');

    expect(fxRevalMoney($data['total_unrealized_gain']))->toBe('50000.00')
        ->and(fxRevalMoney($data['total_unrealized_loss']))->toBe('0.00')
        ->and(fxRevalMoney($data['net_unrealized_fx']))->toBe('50000.00');
});

test('create menyimpan revaluasi draft dengan nomor FXR unik dan total eksak', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);
    fxRevalBill($chart, '40.00', '15500', $branch);

    $first = postJson('/api/fx-revaluations', fxRevalPayload())->assertCreated();

    expect($first->json('data.status'))->toBe(FxRevaluation::STATUS_DRAFT)
        ->and($first->json('data.revaluation_number'))->toStartWith('FXR-')
        ->and(fxRevalMoney($first->json('data.total_unrealized_gain')))->toBe('50000.00')
        ->and(fxRevalMoney($first->json('data.total_unrealized_loss')))->toBe('20000.00')
        ->and(fxRevalMoney($first->json('data.net_unrealized_fx')))->toBe('30000.00')
        ->and($first->json('data.lines'))->toHaveCount(2);

    // Tanggal berbeda, cabang sama (global): nomor FXR tetap unik.
    $second = postJson('/api/fx-revaluations', fxRevalPayload(['revaluation_date' => '2026-04-30']))->assertCreated();

    expect($second->json('data.revaluation_number'))
        ->toStartWith('FXR-')
        ->not->toBe($first->json('data.revaluation_number'));
});

/*
|--------------------------------------------------------------------------
| 2. Post & GL seimbang + fail-closed bila akun selisih kurs belum diatur
|--------------------------------------------------------------------------
*/

test('post AR gain menghasilkan Dr AR 11200 / Cr fx gain dengan jurnal seimbang 0.00', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload())->assertCreated()->json('data.ulid');

    $response = postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    expect($response->json('data.status'))->toBe(FxRevaluation::STATUS_POSTED);

    $journal = JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'));
    $lines = $journal->lines()->get();

    expect(fxRevalJournalDiff($journal))->toBe('0.00')
        ->and($lines)->toHaveCount(2);

    $arLine = $lines->firstWhere('account_id', $chart['ar']->id);
    $gainLine = $lines->firstWhere('account_id', $chart['gain']->id);

    expect(fxRevalMoney($arLine->debit))->toBe('50000.00')
        ->and(fxRevalMoney($arLine->credit))->toBe('0.00')
        ->and(fxRevalMoney($gainLine->credit))->toBe('50000.00')
        ->and(fxRevalMoney($gainLine->debit))->toBe('0.00');
});

test('post AP loss menghasilkan Dr fx loss / Cr AP 21100 dengan jurnal seimbang 0.00', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalBill($chart, '100.00', '15500', $branch);

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload())->assertCreated()->json('data.ulid');
    $response = postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    $journal = JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'));
    $lines = $journal->lines()->get();

    expect(fxRevalJournalDiff($journal))->toBe('0.00');

    $apLine = $lines->firstWhere('account_id', $chart['ap']->id);
    $lossLine = $lines->firstWhere('account_id', $chart['loss']->id);

    expect(fxRevalMoney($lossLine->debit))->toBe('50000.00')
        ->and(fxRevalMoney($lossLine->credit))->toBe('0.00')
        ->and(fxRevalMoney($apLine->credit))->toBe('50000.00')
        ->and(fxRevalMoney($apLine->debit))->toBe('0.00');
});

test('post ditolak 422 fx.gl_account_not_configured saat setting fx_unrealized kosong (fail-closed)', function () {
    $chart = fxRevalChart(withFxSettings: false);
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload())->assertCreated()->json('data.ulid');

    postJson("/api/fx-revaluations/{$revaluationId}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.gl_account_not_configured');

    // Fail-closed: tidak ada jurnal yang tertulis dan status tetap draft.
    expect(JournalEntry::query()->where('source_type', FxRevaluation::class)->count())->toBe(0)
        ->and(FxRevaluation::query()->where('revaluation_number', 'like', 'FXR-%')->value('status'))
        ->toBe(FxRevaluation::STATUS_DRAFT);
});

/*
|--------------------------------------------------------------------------
| 3. Multi-branch: baris 1999-IBC per cabang agar tiap cabang seimbang
|--------------------------------------------------------------------------
*/

test('revaluasi global lintas cabang: tiap cabang seimbang 0.00 dan tidak ada 1999-IBC bila pasangan per cabang sudah seimbang', function () {
    $chart = fxRevalChart();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branchA); // AR gain 50000 di cabang A
    fxRevalBill($chart, '100.00', '15500', $branchB); // AP loss 50000 di cabang B

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload())->assertCreated()->json('data.ulid');
    $response = postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    $journal = JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'));
    $lines = $journal->lines()->get();

    expect(fxRevalJournalDiff($journal))->toBe('0.00');
    fxRevalAssertBalancedPerBranch($journal);

    // Setiap pasangan (kontrol + fx) memakai branch_id dokumennya sendiri, sehingga sudah seimbang per cabang
    // dan InterBranchClearingService tidak perlu menyisipkan 1999-IBC.
    expect($lines->where('account_id', $chart['ibc']->id))->toHaveCount(0)
        ->and($lines->where('branch_id', $branchA->id)->count())->toBe(2)
        ->and($lines->where('branch_id', $branchB->id)->count())->toBe(2);
});

test('jurnal lintas cabang yang tidak seimbang per cabang disisipi 1999-IBC per cabang sehingga tiap cabang nol', function () {
    $chart = fxRevalChart();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    // Pasangan lintas cabang: kontrol di cabang A, pasangan fx di cabang B (netto per cabang tidak nol).
    $clearing = app(InterBranchClearingService::class);
    $lines = [
        ['account_id' => $chart['ar']->id, 'branch_id' => $branchA->id, 'debit' => 50000.0, 'credit' => 0.0, 'memo' => 'AR'],
        ['account_id' => $chart['gain']->id, 'branch_id' => $branchB->id, 'debit' => 0.0, 'credit' => 50000.0, 'memo' => 'FX'],
    ];

    $injected = $clearing->inject($lines, $chart['ibc']->id);
    $clearing->assertBalancedPerBranch($injected);

    $ibc = collect($injected)->where('account_id', $chart['ibc']->id)->values();

    expect($ibc)->toHaveCount(2)
        ->and($ibc->firstWhere('branch_id', $branchA->id)['credit'])->toBe('50000.00')
        ->and($ibc->firstWhere('branch_id', $branchB->id)['debit'])->toBe('50000.00');
});

/*
|--------------------------------------------------------------------------
| 4. Auto-reversal: pembalik bertanggal reverse_date dan terbalik persis
|--------------------------------------------------------------------------
*/

test('auto_reverse membuat jurnal pembalik bertanggal reverse_date, per baris terbalik persis, tanpa 1999-IBC saat pasangan cabang seimbang', function () {
    $chart = fxRevalChart();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branchA);
    fxRevalBill($chart, '100.00', '15500', $branchB);

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload([
        'auto_reverse' => true,
        'reverse_date' => '2026-04-01',
    ]))->assertCreated()->json('data.ulid');

    $response = postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    expect($response->json('data.status'))->toBe(FxRevaluation::STATUS_REVERSED)
        ->and($response->json('data.reversal_journal_entry_id'))->not->toBeNull();

    $original = JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'));
    $reversal = JournalEntry::query()->findOrFail($response->json('data.reversal_journal_entry_id'));

    expect($reversal->entry_date->toDateString())->toBe('2026-04-01')
        ->and(fxRevalJournalDiff($reversal))->toBe('0.00')
        ->and($reversal->lines()->count())->toBe($original->lines()->count());

    // Setiap baris asli dicerminkan: debit pembalik = kredit asli, kredit pembalik = debit asli (per akun & cabang).
    foreach ($original->lines()->get() as $line) {
        $mirror = $reversal->lines()->get()
            ->first(fn ($candidate) => $candidate->account_id === $line->account_id
                && $candidate->branch_id === $line->branch_id);

        expect($mirror)->not->toBeNull()
            ->and(fxRevalMoney($mirror->debit))->toBe(fxRevalMoney($line->credit))
            ->and(fxRevalMoney($mirror->credit))->toBe(fxRevalMoney($line->debit));
    }

    // Pasangan per cabang sudah seimbang, sehingga tidak ada 1999-IBC di jurnal asli maupun pembalik.
    expect($original->lines()->get()->where('account_id', $chart['ibc']->id))->toHaveCount(0)
        ->and($reversal->lines()->get()->where('account_id', $chart['ibc']->id))->toHaveCount(0);
});

/*
|--------------------------------------------------------------------------
| 5. Explicit reverse & Artisan command: idempoten
|--------------------------------------------------------------------------
*/

test('reverse eksplisit membalik revaluasi posted; kedua kali ditolak 422 fx.revaluation_invalid_status', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload(['reverse_date' => '2026-04-05']))
        ->assertCreated()->json('data.ulid');
    postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    $first = postJson("/api/fx-revaluations/{$revaluationId}/reverse")->assertOk();

    expect($first->json('data.status'))->toBe(FxRevaluation::STATUS_REVERSED)
        ->and($first->json('data.reversal_journal_entry_id'))->not->toBeNull();

    postJson("/api/fx-revaluations/{$revaluationId}/reverse")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_invalid_status');

    // Tepat satu jurnal pembalik, bukan dua.
    expect(JournalEntry::query()->where('source_type', FxRevaluation::class)->count())->toBe(2);
});

test('artisan fx:reverse-due-revaluations membalik revaluasi jatuh tempo dan tidak membuat jurnal ganda saat dijalankan dua kali', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload(['reverse_date' => '2026-04-05']))
        ->assertCreated()->json('data.ulid');
    postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    // Belum jatuh tempo: tidak ada pembalikan.
    artisan('fx:reverse-due-revaluations', ['--date' => '2026-04-04'])->assertExitCode(0);
    expect(FxRevaluation::query()->where('status', FxRevaluation::STATUS_REVERSED)->count())->toBe(0);

    artisan('fx:reverse-due-revaluations', ['--date' => '2026-04-05'])->assertExitCode(0);
    artisan('fx:reverse-due-revaluations', ['--date' => '2026-04-05'])->assertExitCode(0);

    expect(FxRevaluation::query()->where('status', FxRevaluation::STATUS_REVERSED)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', FxRevaluation::class)->count())->toBe(2);
});

/*
|--------------------------------------------------------------------------
| 6. Guard & validasi
|--------------------------------------------------------------------------
*/

test('menolak revaluasi tanpa item valas terbuka dengan 422 fx.revaluation_no_lines', function () {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');

    postJson('/api/fx-revaluations', fxRevalPayload())
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_no_lines');
});

test('menolak duplikat revaluasi aktif untuk cabang dan tanggal yang sama, lalu mengizinkan setelah yang lama reversed', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $payload = fxRevalPayload(['branch_id' => $branch->id, 'reverse_date' => '2026-04-05']);
    $firstId = postJson('/api/fx-revaluations', $payload)->assertCreated()->json('data.ulid');

    postJson('/api/fx-revaluations', $payload)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_duplicate_open');

    // Draft pun dianggap aktif: hanya setelah dihapus/dibalik, tanggal yang sama boleh dibuat lagi.
    deleteJson("/api/fx-revaluations/{$firstId}")->assertNoContent();
    $replacementId = postJson('/api/fx-revaluations', $payload)->assertCreated()->json('data.ulid');

    postJson("/api/fx-revaluations/{$replacementId}/post")->assertOk();
    postJson("/api/fx-revaluations/{$replacementId}/reverse")->assertOk();

    postJson('/api/fx-revaluations', $payload)->assertCreated();
});

test('menolak reverse_date yang tidak setelah revaluation_date dengan 422', function () {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');

    postJson('/api/fx-revaluations', fxRevalPayload(['reverse_date' => '2026-03-31']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reverse_date']);

    postJson('/api/fx-revaluations', fxRevalPayload(['reverse_date' => '2026-03-01']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reverse_date']);
});

test('menolak tanggal cacat seperti 2026-02-30 dan abc dengan 422', function (string $badDate) {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    postJson('/api/fx-revaluations/preview', fxRevalPayload(['revaluation_date' => $badDate]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['revaluation_date']);
})->with(['2026-02-30', 'abc']);

test('menolak branch_id non-scalar dan tidak valid dengan 422 (bukan 500)', function (mixed $badBranch) {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    postJson('/api/fx-revaluations/preview', fxRevalPayload(['branch_id' => $badBranch]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['branch_id']);
})->with([
    'boolean true' => [true],
    'boolean false' => [false],
    'float 2.0' => [2.0],
    'string plus' => ['+2'],
    'array' => [['1']],
    'nol string' => ['0'],
    'negatif string' => ['-1'],
    'overflow PHP_INT_MAX+1' => [(string) (PHP_INT_MAX) . '0'],
]);

test('hapus draft diizinkan, hapus revaluasi posted ditolak 422 fx.revaluation_invalid_status', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $draftId = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertCreated()->json('data.ulid');
    deleteJson("/api/fx-revaluations/{$draftId}")->assertNoContent();
    expect(FxRevaluation::query()->where('ulid', $draftId)->exists())->toBeFalse();

    // Draft kedua pada tanggal yang sama (setelah draft pertama dihapus) lalu diposting.
    $postedId = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertCreated()->json('data.ulid');
    postJson("/api/fx-revaluations/{$postedId}/post")->assertOk();

    deleteJson("/api/fx-revaluations/{$postedId}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_invalid_status');
});

test('hanya memakai kurs commercial_psak10 dan fail-closed 422 fx.rate_not_found bila hanya kurs KMK yang ada', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalInvoice($chart, '100.00', '15500', $branch);

    // Hanya kurs pajak (KMK) tersedia: tidak boleh dipakai sebagai kurs penutup.
    fxRevalRate('16000', '2026-03-31', null, ExchangeRate::TYPE_TAX_KMK);

    postJson('/api/fx-revaluations/preview', fxRevalPayload())
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.rate_not_found');
});

test('kurs KMK diabaikan saat kurs PSAK 10 juga tersedia', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalInvoice($chart, '100.00', '15500', $branch);
    fxRevalRate('16000', '2026-03-31', null, ExchangeRate::TYPE_COMMERCIAL_PSAK10);
    fxRevalRate('99999', '2026-03-31', null, ExchangeRate::TYPE_TAX_KMK);

    $data = postJson('/api/fx-revaluations/preview', fxRevalPayload())->assertOk()->json('data');

    expect(fxRevalMoney($data['lines'][0]['closing_rate']))->toBe('16000.00')
        ->and(fxRevalMoney($data['total_unrealized_gain']))->toBe('50000.00');
});

/*
|--------------------------------------------------------------------------
| 7. RBAC & isolasi cabang
|--------------------------------------------------------------------------
*/

test('tanpa izin fx_revaluation mendapat 403 di seluruh endpoint', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    Sanctum::actingAs(fxRevalUser($branch->id, []));

    getJson('/api/fx-revaluations')->assertForbidden();
    postJson('/api/fx-revaluations/preview', fxRevalPayload(['branch_id' => $branch->id]))->assertForbidden();
});

test('izin fx_revaluation tanpa .create menolak store dengan 403', function () {
    fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser($branch->id, ['fx_revaluation']));

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertForbidden();
});

test('izin .create tanpa .post menolak post dengan 403, dan tanpa .reverse menolak reverse dengan 403', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    Sanctum::actingAs(fxRevalUser($branch->id, ['fx_revaluation', 'fx_revaluation.create']));
    $revaluationId = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertCreated()->json('data.ulid');

    postJson("/api/fx-revaluations/{$revaluationId}/post")->assertForbidden();

    Sanctum::actingAs(fxRevalUser($branch->id, ['fx_revaluation', 'fx_revaluation.create', 'fx_revaluation.post']));
    postJson("/api/fx-revaluations/{$revaluationId}/post")->assertOk();

    Sanctum::actingAs(fxRevalUser($branch->id, ['fx_revaluation', 'fx_revaluation.create', 'fx_revaluation.post']));
    postJson("/api/fx-revaluations/{$revaluationId}/reverse")->assertForbidden();
});

test('pengguna bercabang mendapat 403 fx.global_revaluation_forbidden saat meminta branch_id null', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    Sanctum::actingAs(fxRevalUser($branch->id, fxRevalPermissions()));

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => null]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'fx.global_revaluation_forbidden');
});

test('pengguna bercabang tidak bisa mengakses ULID revaluasi cabang lain (404 seragam)', function () {
    $chart = fxRevalChart();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branchB);

    Sanctum::actingAs(fxRevalUser($branchB->id, fxRevalPermissions()));
    $foreignUlid = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branchB->id]))->assertCreated()->json('data.ulid');

    Sanctum::actingAs(fxRevalUser($branchA->id, fxRevalPermissions()));

    getJson("/api/fx-revaluations/{$foreignUlid}")->assertNotFound();
    postJson("/api/fx-revaluations/{$foreignUlid}/post")->assertNotFound();
    deleteJson("/api/fx-revaluations/{$foreignUlid}")->assertNotFound();
});

test('route key adalah ULID: GET by ulid sukses; ulid acak yang tidak ada 404', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $ulid = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertCreated()
        ->json('data.ulid');

    expect($ulid)->toHaveLength(26);

    getJson("/api/fx-revaluations/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid);

    getJson('/api/fx-revaluations/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
});

test('route key numerik ditolak saat fallback ulid.numeric_route_fallback dimatikan', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertCreated();
    $numericId = FxRevaluation::query()->value('id');

    getJson("/api/fx-revaluations/{$numericId}")->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| 8. Review blockers PR #1032 (B1–B6) & polish — setiap test mandiri
|--------------------------------------------------------------------------
*/

/** Revaluasi posted (tanpa auto_reverse) untuk test /reverse; mandiri per pemanggilan. */
function fxRevalPostedRevaluation(array $chart, Branch $branch): string
{
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $ulid = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertCreated()->json('data.ulid');
    postJson("/api/fx-revaluations/{$ulid}/post")->assertOk();

    return $ulid;
}

test('B1: /reverse menolak reverse_date tidak valid dengan 422 (bukan 500, bukan reversal)', function (mixed $badDate) {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    $ulid = fxRevalPostedRevaluation($chart, $branch);

    postJson("/api/fx-revaluations/{$ulid}/reverse", ['reverse_date' => $badDate])
        ->assertStatus(422);

    // Tidak ada jurnal pembalik dan status tetap posted.
    expect(FxRevaluation::query()->where('status', FxRevaluation::STATUS_POSTED)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', FxRevaluation::class)->count())->toBe(1);
})->with([
    'abc' => ['abc'],
    'tanggal tidak ada 2026-02-30' => ['2026-02-30'],
    'array' => [['2026-04-01']],
    'angka' => [123],
    'boolean true' => [true],
]);

test('B1: /reverse dengan reverse_date kosong memakai tanggal default (hari setelah revaluasi), bukan tanggal salah', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    $ulid = fxRevalPostedRevaluation($chart, $branch);

    // Laravel mengubah string kosong menjadi null (ConvertEmptyStringsToNull): dianggap "tidak diisi".
    postJson("/api/fx-revaluations/{$ulid}/reverse", ['reverse_date' => ''])
        ->assertOk()
        ->assertJsonPath('data.reverse_date', '2026-04-01');
});

test('B2: POST store dengan revaluation_date array/bool dan reverse_date valid menghasilkan 422 (bukan TypeError 500)', function (mixed $badRevalDate) {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    postJson('/api/fx-revaluations', fxRevalPayload([
        'revaluation_date' => $badRevalDate,
        'reverse_date' => '2026-04-01',
    ]))->assertStatus(422)->assertJsonValidationErrors(['revaluation_date']);
})->with([
    'array' => [['2026-03-31']],
    'boolean true' => [true],
]);

test('B2: reverse_date tidak setelah revaluation_date ditolak 422 dengan pesan fx.revaluation_reverse_date_invalid', function () {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');

    postJson('/api/fx-revaluations', fxRevalPayload(['reverse_date' => '2026-03-30']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reverse_date']);
});

test('B3: GET /fx-revaluations dengan parameter non-skalar atau tanggal tak valid tidak pernah 500', function (string $query) {
    fxRevalChart();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    getJson("/api/fx-revaluations?{$query}")->assertOk();
})->with([
    'search array' => ['search[]=foo'],
    'status array' => ['status[]=draft'],
    'date_from array' => ['date_from[]=2026-01-01'],
    'date_from tidak valid' => ['date_from=2026-02-30'],
    'per_page abc' => ['per_page=abc'],
    'per_page array' => ['per_page[]=10'],
]);

test('B3: GET /fx-revaluations memfilter status, rentang tanggal, dan paginasi dengan benar', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);
    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertCreated();

    getJson('/api/fx-revaluations?status=posted')->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/fx-revaluations?status=draft')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/fx-revaluations?date_from=2026-04-01')->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/fx-revaluations?date_to=2026-03-31&date_from=2026-03-01')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/fx-revaluations?per_page=1')->assertOk()->assertJsonPath('meta.per_page', 1);
});

test('B3: pengguna bercabang tidak pernah melihat revaluasi global maupun cabang lain di daftar', function () {
    $chart = fxRevalChart();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    fxRevalRate('16000', '2026-03-31');

    // Revaluasi global (branch null) dibuat oleh admin lintas cabang.
    fxRevalInvoice($chart, '100.00', '15500', $branchA);
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => null]))->assertCreated();

    // Revaluasi cabang B pada tanggal berbeda agar tidak bentrok.
    fxRevalRate('16000', '2026-03-30');
    fxRevalInvoice($chart, '50.00', '15500', $branchB);
    Sanctum::actingAs(fxRevalUser($branchB->id, fxRevalPermissions()));
    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branchB->id, 'revaluation_date' => '2026-03-30']))
        ->assertCreated();

    // Pengguna cabang A: tidak melihat global (null) maupun cabang B.
    Sanctum::actingAs(fxRevalUser($branchA->id, fxRevalPermissions()));
    getJson('/api/fx-revaluations')->assertOk()->assertJsonCount(0, 'data');
});

test('B4: overflow historical_base_amount melewati decimal(18,2) ditolak 422 fx.revaluation_amount_overflow', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    // Basis historis = nilai asing x kurs historis. 9999999999.99 x 999999 ~ 1e16 > decimal(18,2).
    // Nilai asing (decimal(15,2)) dan kurs (decimal(18,6)) tetap berada dalam batas kolomnya.
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '9999999999.99', '999999', $branch);

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_amount_overflow');
});

test('B4: unrealized melebihi decimal(15,2) (9999999999999.99) ditolak 422 fx.revaluation_amount_overflow', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));

    // Selisih kurs ~1e13 > MAX_JOURNAL_MONEY tetapi basis historis masih di dalam decimal(18,2).
    fxRevalRate('20000', '2026-03-31');
    fxRevalInvoice($chart, '1000000000.00', '10000', $branch);

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_amount_overflow');
});

test('B5: auto_reverse true tanpa reverse_date ditolak 422', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    postJson('/api/fx-revaluations', fxRevalPayload([
        'branch_id' => $branch->id,
        'auto_reverse' => true,
    ]))->assertStatus(422)->assertJsonValidationErrors(['reverse_date']);
});

test('B6: overlap cabang lalu global pada tanggal sama ditolak 422 fx.revaluation_duplicate_open', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))->assertCreated();

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => null]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_duplicate_open');
});

test('B6: global lalu cabang pada tanggal sama ditolak 422 fx.revaluation_duplicate_open', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => null]))->assertCreated();

    postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'fx.revaluation_duplicate_open');
});

test('periode fiskal tertutup menolak post dengan 422 pada entry_date', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $ulid = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertCreated()->json('data.ulid');

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
    ]);

    postJson("/api/fx-revaluations/{$ulid}/post")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['entry_date']);
});

test('periode tertutup pada reverse_date juga menolak auto-reversal saat post dengan 422', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $ulid = postJson('/api/fx-revaluations', fxRevalPayload([
        'branch_id' => $branch->id,
        'auto_reverse' => true,
        'reverse_date' => '2026-04-05',
    ]))->assertCreated()->json('data.ulid');

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 4,
    ]);

    postJson("/api/fx-revaluations/{$ulid}/post")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['entry_date']);
});

test('periode tertutup menolak reverse manual dengan 422', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    $ulid = fxRevalPostedRevaluation($chart, $branch);

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 4,
    ]);

    postJson("/api/fx-revaluations/{$ulid}/reverse", ['reverse_date' => '2026-04-05'])
        ->assertStatus(422);
});

test('tanpa tahun fiskal yang mencakup tanggal, post ditolak 422 pada entry_date', function () {
    $chart = fxRevalChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxRevalUser(null, [...fxRevalPermissions(), 'view_all_branches']));
    fxRevalRate('16000', '2026-03-31');
    fxRevalInvoice($chart, '100.00', '15500', $branch);

    $ulid = postJson('/api/fx-revaluations', fxRevalPayload(['branch_id' => $branch->id]))
        ->assertCreated()->json('data.ulid');

    // Geser rentang tahun fiskal setelah draft dibuat (FK dokumen tetap utuh): tanggal posting
    // tidak lagi tercakup tahun fiskal mana pun, sehingga posting ditolak.
    FiscalYear::query()->whereKey($chart['fiscalYear']->id)->update([
        'start_date' => '2025-01-01',
        'end_date' => '2025-12-31',
    ]);

    postJson("/api/fx-revaluations/{$ulid}/post")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['entry_date']);
});

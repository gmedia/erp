<?php

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\IntercompanyEliminationRule;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\Consolidation\ConsolidationGroupResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('multi-entity');

/**
 * @param  array<int, string>  $permissions
 */
function cnsUser(Company $company, array $permissions = ['view_all_companies', 'consolidation_report', 'consolidation_report.run']): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * @param  array<string, Account>  $accounts
 * @param  array<int, array{0: string, 1: string, 2: string}>  $lines  [kode akun, debit, kredit]
 */
function cnsPost(Company $company, FiscalYear $fiscalYear, array $accounts, string $date, array $lines, string $status = 'posted', string $type = 'general'): JournalEntry
{
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => $date,
        'status' => $status,
        'journal_type' => $type,
        'branch_id' => null,
    ]);

    foreach ($lines as [$code, $debit, $credit]) {
        $entry->lines()->create(['account_id' => $accounts[$code]->id, 'debit' => $debit, 'credit' => $credit]);
    }

    return $entry;
}

/**
 * Dunia konsolidasi mandiri: induk IDR (A) + anak USD 80% (B), kurs USD/IDR 15.000 (1 Jan), 16.000 (30 Jun),
 * 17.000 (1 Sep, SETELAH as_of), kurs akuisisi 14.000, dan jurnal posted yang seimbang di tiap entitas.
 *
 * @return array<string, mixed>
 */
function cnsWorld(): array
{
    $idr = Currency::query()->firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true]);
    $usd = Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'Dolar Amerika', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true]);

    $parent = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $parent->update(['base_currency_id' => $idr->id, 'is_active' => true, 'parent_company_id' => null]);
    $sub = Company::factory()->create([
        'base_currency_id' => $usd->id,
        'parent_company_id' => $parent->id,
        'ownership_percentage' => '80.00',
        'consolidation_method' => 'full',
        'acquisition_date' => '2026-01-01',
        'acquisition_exchange_rate' => '14000.000000',
        'is_active' => true,
    ]);

    $fiscalYear = FiscalYear::factory()->create(['name' => 'FY-2026-cns', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $definitions = [
        '11110' => ['Kas', 'asset', 'debit'],
        '11900' => ['Piutang Antar Perusahaan', 'asset', 'debit'],
        '12500' => ['Investasi pada Entitas Anak', 'asset', 'debit'],
        '13000' => ['Persediaan', 'asset', 'debit'],
        '21100' => ['Utang Usaha', 'liability', 'credit'],
        '21900' => ['Utang Antar Perusahaan', 'liability', 'credit'],
        '31000' => ['Modal Disetor', 'equity', 'credit'],
        '33000' => ['Selisih Kurs Penjabaran (CTA)', 'equity', 'credit'],
        '34000' => ['Kepentingan Non-Pengendali (NCI)', 'equity', 'credit'],
        '41000' => ['Pendapatan', 'revenue', 'credit'],
        '41950' => ['Pendapatan Antar Perusahaan', 'revenue', 'credit'],
        '51000' => ['Beban Operasional', 'expense', 'debit'],
        '51950' => ['Beban Antar Perusahaan', 'expense', 'debit'],
    ];
    $accounts = [];
    foreach ($definitions as $code => [$name, $type, $normal]) {
        $accounts[$code] = Account::query()->firstOrCreate(
            ['coa_version_id' => $coa->id, 'code' => $code],
            ['name' => $name, 'type' => $type, 'normal_balance' => $normal, 'level' => 3, 'is_active' => true],
        );
    }

    foreach (['2026-01-01' => '15000.000000', '2026-06-30' => '16000.000000', '2026-09-01' => '17000.000000'] as $date => $rate) {
        ExchangeRate::factory()->create(['company_id' => $parent->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => $rate, 'effective_from' => $date]);
    }

    // Entitas anak (USD): modal 1.000, pendapatan 800, beban 300, utang usaha 200, pinjaman antar perusahaan 100,
    // beban antar perusahaan 40 => kas 1.760.
    cnsPost($sub, $fiscalYear, $accounts, '2026-01-15', [['11110', '1000.00', '0.00'], ['31000', '0.00', '1000.00']]);
    cnsPost($sub, $fiscalYear, $accounts, '2026-03-10', [['11110', '800.00', '0.00'], ['41000', '0.00', '800.00']]);
    cnsPost($sub, $fiscalYear, $accounts, '2026-04-10', [['51000', '300.00', '0.00'], ['11110', '0.00', '300.00']]);
    cnsPost($sub, $fiscalYear, $accounts, '2026-05-10', [['11110', '200.00', '0.00'], ['21100', '0.00', '200.00']]);
    cnsPost($sub, $fiscalYear, $accounts, '2026-05-20', [['11110', '100.00', '0.00'], ['21900', '0.00', '100.00']]);
    cnsPost($sub, $fiscalYear, $accounts, '2026-06-01', [['51950', '40.00', '0.00'], ['11110', '0.00', '40.00']]);

    // Entitas induk (IDR): modal 50 jt, investasi 14 jt, pendapatan 2 jt, beban 0,5 jt,
    // piutang antar perusahaan 1,6 jt, pendapatan antar perusahaan 0,62 jt => kas 36,52 jt.
    cnsPost($parent, $fiscalYear, $accounts, '2026-01-02', [['11110', '50000000.00', '0.00'], ['31000', '0.00', '50000000.00']]);
    cnsPost($parent, $fiscalYear, $accounts, '2026-01-20', [['12500', '14000000.00', '0.00'], ['11110', '0.00', '14000000.00']]);
    cnsPost($parent, $fiscalYear, $accounts, '2026-03-01', [['11110', '2000000.00', '0.00'], ['41000', '0.00', '2000000.00']]);
    cnsPost($parent, $fiscalYear, $accounts, '2026-04-01', [['51000', '500000.00', '0.00'], ['11110', '0.00', '500000.00']]);
    cnsPost($parent, $fiscalYear, $accounts, '2026-05-20', [['11900', '1600000.00', '0.00'], ['11110', '0.00', '1600000.00']]);
    cnsPost($parent, $fiscalYear, $accounts, '2026-06-01', [['11110', '620000.00', '0.00'], ['41950', '0.00', '620000.00']]);

    return ['idr' => $idr, 'usd' => $usd, 'parent' => $parent, 'sub' => $sub, 'fiscalYear' => $fiscalYear, 'coa' => $coa, 'accounts' => $accounts];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function cnsPayload(array $world, array $overrides = []): array
{
    return [
        'parent_company_id' => $world['parent']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'as_of_date' => '2026-06-30',
        'reporting_currency_id' => $world['idr']->id,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $world
 */
function cnsRun(array $world): string
{
    Sanctum::actingAs(cnsUser($world['parent']));
    $response = postJson('/api/consolidation-runs', cnsPayload($world))->assertCreated();

    return (string) $response->json('data.ulid');
}

describe('Konsolidasi PSAK 10 + NCI 34000', function () {
    it('menjabarkan anak USD 80% dan menjaga persamaan neraca tepat 0,00 dengan NCI 34000', function () {
        $world = cnsWorld();
        Sanctum::actingAs(cnsUser($world['parent']));

        $response = postJson('/api/consolidation-runs', cnsPayload($world))
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed');

        expect($response->json('data.run_number'))->toStartWith('CNS-2026-');

        // Snapshot kurs: induk 1,000000; anak closing 16.000, rata-rata 15.500, historis (akuisisi) 14.000.
        $snapshots = collect($response->json('data.rate_snapshots'))->keyBy('company_id');
        expect($snapshots[$world['parent']->id]['closing_rate'])->toBe('1.000000')
            ->and($snapshots[$world['parent']->id]['ownership_percentage'])->toBe('100.0000')
            ->and($snapshots[$world['sub']->id]['closing_rate'])->toBe('16000.000000')
            ->and($snapshots[$world['sub']->id]['average_rate'])->toBe('15500.000000')
            ->and($snapshots[$world['sub']->id]['historical_rate'])->toBe('14000.000000')
            ->and($snapshots[$world['sub']->id]['ownership_percentage'])->toBe('80.0000')
            ->and($snapshots[$world['sub']->id]['functional_currency_code'])->toBe('USD')
            ->and($snapshots[$world['sub']->id]['reporting_currency_code'])->toBe('IDR');

        $report = $response->json('data.report');

        // Per entitas: aset = liabilitas + ekuitas historis + laba berjalan + CTA tepat 0,00.
        foreach ($report['entities'] as $entity) {
            $totals = $entity['totals'];
            $right = bcadd(bcadd($totals['liabilities'], $totals['historical_equity'], 2), bcadd($totals['cye'], $totals['cta'], 2), 2);
            expect(bcsub($totals['assets'], $right, 2))->toBe('0.00');
            // Bagian pengendali + NCI = ekuitas total entitas tepat.
            expect(bcadd($entity['split']['controlling_equity'], $entity['split']['nci_equity'], 2))->toBe($totals['total_equity']);
        }

        $subEntity = collect($report['entities'])->firstWhere('company_id', $world['sub']->id);
        expect($subEntity['totals']['assets'])->toBe('28160000.00')
            ->and($subEntity['totals']['cye'])->toBe('7130000.00')
            ->and($subEntity['totals']['cta'])->toBe('2230000.00')
            ->and($subEntity['split']['nci_equity'])->toBe('4672000.00')
            ->and($subEntity['split']['nci_net_income'])->toBe('1426000.00');

        $balanceSheet = $report['balance_sheet'];
        expect($balanceSheet['total_assets'])->toBe('78680000.00')
            ->and($balanceSheet['total_liabilities'])->toBe('3200000.00')
            ->and($balanceSheet['non_controlling_interest']['code'])->toBe('34000')
            ->and($balanceSheet['non_controlling_interest']['balance'])->toBe('4672000.00')
            ->and($balanceSheet['controlling_equity'])->toBe('70808000.00')
            ->and($balanceSheet['balance_diff'])->toBe('0.00');

        $cta = collect($balanceSheet['equity'])->firstWhere('code', '33000');
        expect($cta['balance'])->toBe('1784000.00');

        // Aset = Liabilitas + Ekuitas pengendali (incl. CTA & CYE) + NCI.
        $rhs = bcadd(bcadd($balanceSheet['total_liabilities'], $balanceSheet['controlling_equity'], 2), $balanceSheet['non_controlling_interest']['balance'], 2);
        expect(bcsub($balanceSheet['total_assets'], $rhs, 2))->toBe('0.00');

        $incomeStatement = $report['income_statement'];
        expect($incomeStatement['consolidated_net_income'])->toBe('9250000.00')
            ->and($incomeStatement['net_income_attributable_to_nci'])->toBe('1426000.00')
            ->and($incomeStatement['net_income_attributable_to_owners'])->toBe('7824000.00')
            ->and(bcadd($incomeStatement['net_income_attributable_to_owners'], $incomeStatement['net_income_attributable_to_nci'], 2))->toBe($incomeStatement['consolidated_net_income']);

        expect($report['trial_balance']['difference'])->toBe('0.00');

        $summary = $response->json('data.summary');
        expect($summary['balance_diff'])->toBe('0.00')
            ->and($summary['nci_equity'])->toBe('4672000.00')
            ->and($summary['nci_net_income'])->toBe('1426000.00')
            ->and($summary['controlling_cta'])->toBe('1784000.00')
            ->and($summary['controlling_cye'])->toBe('7824000.00')
            ->and($summary['total_equity_and_nci'])->toBe('75480000.00');
    });

    it('mengeliminasi otomatis 11900/21900 dan 41950/51950 serta menyimpannya sebagai baris otomatis', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        $run = ConsolidationRun::query()->where('ulid', $ulid)->firstOrFail();
        $automatic = $run->eliminations()->where('is_automatic', true)->orderBy('id')->get();

        expect($automatic)->toHaveCount(2);

        $balance = $automatic->firstWhere('elimination_type', 'auto_ic_balance');
        expect($balance->debit_account_code)->toBe('21900')
            ->and($balance->credit_account_code)->toBe('11900')
            ->and($balance->amount)->toBe('1600000.00');

        $pnl = $automatic->firstWhere('elimination_type', 'auto_ic_pnl');
        expect($pnl->debit_account_code)->toBe('41950')
            ->and($pnl->credit_account_code)->toBe('51950')
            ->and($pnl->amount)->toBe('620000.00');

        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');
        $codes = collect($report['balance_sheet']['assets'])->pluck('code')->all();
        expect($codes)->not->toContain('11900');
        expect(collect($report['balance_sheet']['liabilities'])->pluck('code')->all())->not->toContain('21900');
        expect($report['summary']['total_eliminations'])->toBe('2220000.00');
    });

    it('menghormati aturan eliminasi aktif tambahan dari intercompany_elimination_rules', function () {
        $world = cnsWorld();
        IntercompanyEliminationRule::query()->create([
            'name' => 'Aturan piutang pinjaman', 'rule_type' => 'receivable_payable',
            'source_account_code' => '11900', 'target_account_code' => '21900', 'is_active' => false,
        ]);
        $ulid = cnsRun($world);

        // Aturan non-aktif tidak menggandakan eliminasi bawaan.
        expect(ConsolidationRun::query()->where('ulid', $ulid)->firstOrFail()->eliminations()->where('is_automatic', true)->count())->toBe(2);
    });

    it('mengecualikan jurnal posted setelah as_of_date dan jurnal non-posted', function () {
        $world = cnsWorld();

        cnsPost($world['sub'], $world['fiscalYear'], $world['accounts'], '2026-08-01', [['11110', '5000.00', '0.00'], ['41000', '0.00', '5000.00']]);
        cnsPost($world['sub'], $world['fiscalYear'], $world['accounts'], '2026-06-15', [['11110', '7000.00', '0.00'], ['41000', '0.00', '7000.00']], 'draft');
        cnsPost($world['parent'], $world['fiscalYear'], $world['accounts'], '2026-07-01', [['11110', '9000000.00', '0.00'], ['41000', '0.00', '9000000.00']]);

        $ulid = cnsRun($world);
        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');

        expect($report['balance_sheet']['total_assets'])->toBe('78680000.00')
            ->and($report['income_statement']['consolidated_net_income'])->toBe('9250000.00')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00');
    });

    it('laba rugi hanya dalam tahun fiskal; laba tahun lalu dilipat ke ekuitas sehingga neraca tetap seimbang', function () {
        $world = cnsWorld();

        // Laba tahun sebelumnya (2025) milik induk: tidak masuk laba rugi, tetapi masuk ekuitas.
        cnsPost($world['parent'], $world['fiscalYear'], $world['accounts'], '2025-12-15', [['11110', '3000000.00', '0.00'], ['41000', '0.00', '3000000.00']]);

        $ulid = cnsRun($world);
        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');

        expect($report['income_statement']['consolidated_net_income'])->toBe('9250000.00')
            ->and($report['balance_sheet']['total_assets'])->toBe('81680000.00')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00');
    });

    it('snapshot kurs imutabel: mengubah exchange_rates kemudian tidak mengubah run historis, termasuk recompute', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        $before = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data');

        ExchangeRate::query()->update(['rate' => '99999.000000']);
        ExchangeRate::factory()->create(['company_id' => $world['parent']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '12345.000000', 'effective_from' => '2026-06-30', 'effective_to' => null, 'rate_type' => 'tax_kmk']);
        $world['sub']->update(['acquisition_exchange_rate' => '1.000000']);

        $after = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data');
        expect($after['rate_snapshots'])->toBe($before['rate_snapshots'])
            ->and($after['report'])->toBe($before['report'])
            ->and($after['summary'])->toBe($before['summary']);

        $recomputed = postJson("/api/consolidation-runs/{$ulid}/recompute")->assertOk()->json('data');
        expect($recomputed['rate_snapshots'])->toBe($before['rate_snapshots'])
            ->and($recomputed['summary'])->toBe($before['summary'])
            ->and($recomputed['report']['balance_sheet']['balance_diff'])->toBe('0.00');
    });

    it('gagal tertutup 422 bila kurs tidak ada, dan menerima override kurs eksplisit > 0', function () {
        $world = cnsWorld();
        ExchangeRate::query()->delete();
        Sanctum::actingAs(cnsUser($world['parent']));

        postJson('/api/consolidation-runs', cnsPayload($world))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'consolidation.exchange_rate_missing');

        postJson('/api/consolidation-runs', cnsPayload($world, ['rate_overrides' => [$world['sub']->id => ['closing_rate' => '0']]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rate_overrides.' . $world['sub']->id . '.closing_rate']);

        postJson('/api/consolidation-runs', cnsPayload($world, ['rate_overrides' => [$world['sub']->id => ['closing_rate' => '1e5']]]))
            ->assertStatus(422);

        $response = postJson('/api/consolidation-runs', cnsPayload($world, ['rate_overrides' => [$world['sub']->id => [
            'closing_rate' => '16000', 'average_rate' => '15500', 'historical_rate' => '14000',
        ]]]))->assertCreated();

        expect($response->json('data.report.balance_sheet.balance_diff'))->toBe('0.00')
            ->and($response->json('data.report.balance_sheet.non_controlling_interest.balance'))->toBe('4672000.00');
    });

    it('menolak run duplikat untuk lingkup yang sama dengan 422', function () {
        $world = cnsWorld();
        cnsRun($world);

        postJson('/api/consolidation-runs', cnsPayload($world))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'consolidation.run_already_exists');

        expect(ConsolidationRun::query()->count())->toBe(1);
    });

    it('validasi: as_of_date di luar tahun fiskal 422 dan input array tidak pernah 500', function () {
        $world = cnsWorld();
        Sanctum::actingAs(cnsUser($world['parent']));

        postJson('/api/consolidation-runs', cnsPayload($world, ['as_of_date' => '2027-01-31']))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'consolidation.as_of_date_outside_fiscal_year');

        postJson('/api/consolidation-runs', cnsPayload($world, ['parent_company_id' => [1], 'fiscal_year_id' => [[1]], 'reporting_currency_id' => ['x']]))
            ->assertStatus(422);

        foreach ([true, '1e0', '-1', '0', '01', 1.5] as $badId) {
            postJson('/api/consolidation-runs', cnsPayload($world, ['parent_company_id' => $badId]))->assertStatus(422);
            postJson('/api/consolidation-runs', cnsPayload($world, ['fiscal_year_id' => $badId]))->assertStatus(422);
            postJson('/api/consolidation-runs', cnsPayload($world, ['reporting_currency_id' => $badId]))->assertStatus(422);
        }

        foreach (['2026-02-30', '2026-1-5', '1e3', true, ['2026-01-31']] as $badDate) {
            postJson('/api/consolidation-runs', cnsPayload($world, ['as_of_date' => $badDate]))->assertStatus(422);
        }
    });

    it('eliminasi manual (laba belum terealisasi) diterapkan, bisa dihapus, dan neraca tetap seimbang', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        $response = postJson("/api/consolidation-runs/{$ulid}/eliminations", [
            'elimination_type' => 'manual_unrealized_profit',
            'debit_account_code' => '41000',
            'credit_account_code' => '13000',
            'amount' => '100000.00',
            'description' => 'Laba belum terealisasi pada persediaan akhir',
        ])->assertCreated();

        $report = $response->json('data.report');
        expect($report['income_statement']['consolidated_net_income'])->toBe('9150000.00')
            ->and($report['income_statement']['net_income_attributable_to_nci'])->toBe('1426000.00')
            ->and($report['income_statement']['net_income_attributable_to_owners'])->toBe('7724000.00')
            ->and($report['balance_sheet']['total_assets'])->toBe('78580000.00')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00')
            ->and($report['summary']['total_eliminations'])->toBe('2320000.00')
            ->and($response->json('data.eliminations'))->toHaveCount(3);

        $manual = ConsolidationElimination::query()->where('is_automatic', false)->firstOrFail();

        // Recompute menerapkan ulang eliminasi manual di atas eliminasi otomatis.
        $recomputed = postJson("/api/consolidation-runs/{$ulid}/recompute")->assertOk();
        expect($recomputed->json('data.report.income_statement.consolidated_net_income'))->toBe('9150000.00')
            ->and(ConsolidationElimination::query()->where('is_automatic', true)->count())->toBe(2);

        deleteJson("/api/consolidation-runs/{$ulid}/eliminations/{$manual->ulid}")
            ->assertOk()
            ->assertJsonPath('data.report.income_statement.consolidated_net_income', '9250000.00');

        // Eliminasi otomatis tidak boleh dihapus manual.
        $auto = ConsolidationElimination::query()->where('is_automatic', true)->firstOrFail();
        deleteJson("/api/consolidation-runs/{$ulid}/eliminations/{$auto->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'consolidation.elimination_not_manual');
    });

    it('validasi eliminasi manual: akun harus ada, berbeda, nominal > 0 tanpa notasi ilmiah', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        $base = ['elimination_type' => 'manual_other', 'debit_account_code' => '41000', 'credit_account_code' => '13000', 'amount' => '10.00'];

        postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'amount' => '0'])->assertStatus(422);
        postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'amount' => '1e5'])->assertStatus(422);
        postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'credit_account_code' => '41000'])->assertStatus(422);
        postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'debit_account_code' => 'TIDAK-ADA'])->assertStatus(422);
        postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'debit_account_code' => ['x']])->assertStatus(422);
        postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'elimination_type' => 'auto_ic_balance'])->assertStatus(422);

        foreach ([true, '1e0', '-1', '0', ['1']] as $badId) {
            postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'source_company_id' => $badId])->assertStatus(422);
            postJson("/api/consolidation-runs/{$ulid}/eliminations", [...$base, 'target_company_id' => $badId])->assertStatus(422);
        }
    });

    it('menolak 422 menghapus perusahaan yang dipakai run atau eliminasi konsolidasi (FK restrict)', function () {
        $world = cnsWorld();
        cnsRun($world);
        Sanctum::actingAs(createTestUserWithPermissions(['company', 'company.delete', 'view_all_companies']));

        deleteJson("/api/companies/{$world['parent']->ulid}")->assertStatus(422);

        $standalone = Company::factory()->create(['is_active' => true]);
        $eliminationOnly = Company::factory()->create(['is_active' => true]);
        $run = ConsolidationRun::query()->firstOrFail();
        $run->eliminations()->create([
            'elimination_type' => 'manual_other', 'debit_account_code' => '41000', 'credit_account_code' => '13000',
            'amount' => '10.00', 'is_automatic' => false, 'source_company_id' => $eliminationOnly->id,
        ]);

        deleteJson("/api/companies/{$eliminationOnly->ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'company.has_consolidation');
        deleteJson("/api/companies/{$standalone->ulid}")->assertNoContent();
    });

    it('run terkunci imutabel: recompute, eliminasi, dan lock ulang ditolak 422', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        postJson("/api/consolidation-runs/{$ulid}/lock")->assertOk()->assertJsonPath('data.status', 'locked');

        $manualPayload = ['elimination_type' => 'manual_other', 'debit_account_code' => '41000', 'credit_account_code' => '13000', 'amount' => '10.00'];
        $auto = ConsolidationElimination::query()->where('is_automatic', true)->firstOrFail();

        foreach ([
            fn () => postJson("/api/consolidation-runs/{$ulid}/recompute"),
            fn () => postJson("/api/consolidation-runs/{$ulid}/eliminations", $manualPayload),
            fn () => deleteJson("/api/consolidation-runs/{$ulid}/eliminations/{$auto->ulid}"),
            fn () => postJson("/api/consolidation-runs/{$ulid}/lock"),
        ] as $call) {
            $call()->assertStatus(422)->assertJsonPath('error_code', 'consolidation.run_locked');
        }

        expect(ConsolidationRun::query()->where('ulid', $ulid)->firstOrFail()->locked_at)->not->toBeNull();
    });

    it('index terpaginasi dan route key ULID; id numerik tidak dipakai di URL', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        getJson('/api/consolidation-runs?per_page=5')
            ->assertOk()
            ->assertJsonPath('data.0.ulid', $ulid)
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonPath('data.0.reporting_currency.code', 'IDR');

        getJson('/api/consolidation-runs/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    });
});

describe('Hak akses konsolidasi', function () {
    it('pengguna tanpa view_all_companies atau tanpa izin konsolidasi mendapat 403', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        Sanctum::actingAs(cnsUser($world['parent'], ['consolidation_report', 'consolidation_report.run']));
        getJson('/api/consolidation-runs')->assertForbidden();
        getJson("/api/consolidation-runs/{$ulid}")->assertForbidden();
        postJson('/api/consolidation-runs', cnsPayload($world))->assertForbidden();
        getJson("/api/consolidation-runs/{$ulid}/export")->assertForbidden();

        Sanctum::actingAs(cnsUser($world['parent'], ['view_all_companies']));
        getJson('/api/consolidation-runs')->assertForbidden();

        // Hanya baca: dapat melihat tetapi tidak dapat menjalankan atau mengunci.
        Sanctum::actingAs(cnsUser($world['parent'], ['view_all_companies', 'consolidation_report']));
        getJson('/api/consolidation-runs')->assertOk();
        postJson('/api/consolidation-runs', cnsPayload($world))->assertForbidden();
        postJson("/api/consolidation-runs/{$ulid}/lock")->assertForbidden();
        postJson("/api/consolidation-runs/{$ulid}/recompute")->assertForbidden();
    });

    it('izin ditegakkan sebelum validasi FormRequest: payload tidak valid tanpa izin tetap 403, bukan 422', function () {
        $world = cnsWorld();
        $ulid = cnsRun($world);

        Sanctum::actingAs(cnsUser($world['parent'], ['consolidation_report', 'consolidation_report.run']));
        postJson('/api/consolidation-runs', ['parent_company_id' => [1], 'as_of_date' => '1e3'])->assertForbidden();
        postJson("/api/consolidation-runs/{$ulid}/eliminations", ['amount' => '1e5'])->assertForbidden();
        getJson("/api/consolidation-runs/{$ulid}/export?format=exe")->assertForbidden();

        Sanctum::actingAs(cnsUser($world['parent'], ['view_all_companies', 'consolidation_report']));
        postJson("/api/consolidation-runs/{$ulid}/eliminations", ['amount' => '1e5'])->assertForbidden();
    });
});

describe('Ekspor konsolidasi', function () {
    it('mengekspor CSV, XLSX, dan PDF untuk ketiga laporan dengan 200', function () {
        Storage::fake('public');
        $world = cnsWorld();
        $ulid = cnsRun($world);

        foreach (['trial_balance', 'income_statement', 'balance_sheet'] as $statement) {
            foreach (['csv', 'xlsx', 'pdf'] as $format) {
                $response = getJson("/api/consolidation-runs/{$ulid}/export?format={$format}&statement={$statement}")
                    ->assertOk()
                    ->assertJsonStructure(['url', 'filename']);

                $filename = (string) $response->json('filename');
                expect($filename)->toEndWith(".{$format}");
                Storage::disk('public')->assertExists('exports/' . $filename);
            }
        }

        $pdf = getJson("/api/consolidation-runs/{$ulid}/export?format=pdf&statement=balance_sheet")->json('filename');
        expect(Storage::disk('public')->get('exports/' . $pdf))->toStartWith('%PDF-1.4');

        $csv = getJson("/api/consolidation-runs/{$ulid}/export?format=csv&statement=balance_sheet")->json('filename');
        expect(Storage::disk('public')->get('exports/' . $csv))->toContain('Kepentingan Non-Pengendali')->toContain('34000');

        getJson("/api/consolidation-runs/{$ulid}/export?format=exe")->assertStatus(422);
        getJson("/api/consolidation-runs/{$ulid}/export?statement=nope")->assertStatus(422);
    });
});

describe('Hierarki grup', function () {
    it('menelusuri multi-tingkat dengan kepemilikan efektif, aman dari siklus, dan hanya anak aktif', function () {
        $world = cnsWorld();
        $grandchild = Company::factory()->create([
            'base_currency_id' => $world['usd']->id, 'parent_company_id' => $world['sub']->id,
            'ownership_percentage' => '50.00', 'consolidation_method' => 'full', 'is_active' => true,
        ]);
        Company::factory()->create([
            'base_currency_id' => $world['usd']->id, 'parent_company_id' => $world['parent']->id,
            'ownership_percentage' => '30.00', 'consolidation_method' => 'equity', 'is_active' => true,
        ]);
        Company::factory()->create([
            'base_currency_id' => $world['usd']->id, 'parent_company_id' => $world['parent']->id,
            'ownership_percentage' => '60.00', 'consolidation_method' => 'full', 'is_active' => false,
        ]);

        // Siklus data lama: induk menjadi anak dari cucu.
        DB::table('companies')->where('id', $world['parent']->id)->update(['parent_company_id' => $grandchild->id]);

        $entries = collect(app(ConsolidationGroupResolver::class)->resolve($world['parent']->fresh()));

        expect($entries->pluck('company.id')->unique()->count())->toBe($entries->count())
            ->and($entries->firstWhere('company.id', $world['sub']->id)['effective_ownership'])->toBe('80.0000')
            ->and($entries->firstWhere('company.id', $grandchild->id)['effective_ownership'])->toBe('40.0000')
            ->and($entries)->toHaveCount(4); // induk + anak + cucu + anak metode equity (non-aktif dikecualikan)
    });

    it('run hanya mengonsolidasikan entitas bermetode full', function () {
        $world = cnsWorld();
        $equity = Company::factory()->create([
            'base_currency_id' => $world['usd']->id, 'parent_company_id' => $world['parent']->id,
            'ownership_percentage' => '30.00', 'consolidation_method' => 'equity', 'is_active' => true,
        ]);

        $ulid = cnsRun($world);
        $ids = collect(getJson("/api/consolidation-runs/{$ulid}")->json('data.rate_snapshots'))->pluck('company_id')->all();

        expect($ids)->toContain($world['parent']->id, $world['sub']->id)->not->toContain($equity->id);
    });
});

describe('Carry-forward multi-tahun dan jurnal legacy', function () {
    it('saldo neraca dengan jurnal OPENING-FY terhitung tepat 1x, bukan 2x', function () {
        $world = cnsWorld();
        $fy2025 = FiscalYear::factory()->create(['name' => 'FY-2025-cns', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'status' => 'open']);

        // Tahun lalu (FY2025): kas 3 jt dari modal 3 jt; lalu dipindahkan ke FY2026 lewat jurnal saldo awal.
        cnsPost($world['parent'], $fy2025, $world['accounts'], '2025-06-01', [['11110', '3000000.00', '0.00'], ['31000', '0.00', '3000000.00']]);
        cnsPost($world['parent'], $world['fiscalYear'], $world['accounts'], '2026-01-01', [['11110', '3000000.00', '0.00'], ['31000', '0.00', '3000000.00']], 'posted', 'system')
            ->update(['reference' => 'OPENING-FY-' . $world['fiscalYear']->id]);

        $ulid = cnsRun($world);
        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');

        // Dasar 78.680.000 + 3.000.000 tepat sekali (bukan 84.680.000).
        expect($report['balance_sheet']['total_assets'])->toBe('81680000.00')
            ->and($report['income_statement']['consolidated_net_income'])->toBe('9250000.00')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00');
    });

    it('jurnal legacy company_id NULL ikut terhitung untuk perusahaan default', function () {
        $world = cnsWorld();
        expect($world['parent']->id)->toBe(app(CompanyScopeResolver::class)->defaultCompanyId());

        $legacy = cnsPost($world['parent'], $world['fiscalYear'], $world['accounts'], '2026-05-01', [['11110', '1000000.00', '0.00'], ['41000', '0.00', '1000000.00']]);
        DB::table('journal_entries')->where('id', $legacy->id)->update(['company_id' => null]);

        $ulid = cnsRun($world);
        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');

        expect($report['balance_sheet']['total_assets'])->toBe('79680000.00')
            ->and($report['income_statement']['consolidated_net_income'])->toBe('10250000.00')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00');
    });
});

describe('Kurs historis dan rata-rata PSAK 10', function () {
    it('historis memakai kurs PSAK 10 pada acquisition_date saat acquisition_exchange_rate kosong (bukan kurs terlama)', function () {
        $world = cnsWorld();
        $world['sub']->update(['acquisition_exchange_rate' => null, 'acquisition_date' => '2026-03-15']);
        ExchangeRate::factory()->create(['company_id' => $world['parent']->id, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15500.000000', 'effective_from' => '2026-03-01']);

        Sanctum::actingAs(cnsUser($world['parent']));
        $snapshots = collect(postJson('/api/consolidation-runs', cnsPayload($world))->assertCreated()->json('data.rate_snapshots'))->keyBy('company_id');

        expect($snapshots[$world['sub']->id]['historical_rate'])->toBe('15500.000000');
    });

    it('rata-rata mengabaikan rate <= 0 dan mengutamakan kurs perusahaan atas global pada tanggal yang sama', function () {
        $world = cnsWorld();
        $parentId = $world['parent']->id;
        $base = ['from_currency' => 'USD', 'to_currency' => 'IDR'];

        // Baris global pada 1 Jan (kalah dari baris perusahaan 15.000), global murni pada 1 Apr (17.000), dan rate 0 diabaikan.
        ExchangeRate::factory()->create([...$base, 'company_id' => null, 'rate' => '99999.000000', 'effective_from' => '2026-01-01']);
        ExchangeRate::factory()->create([...$base, 'company_id' => null, 'rate' => '17000.000000', 'effective_from' => '2026-04-01']);
        ExchangeRate::factory()->create([...$base, 'company_id' => $parentId, 'rate' => '0.000000', 'effective_from' => '2026-02-01']);

        Sanctum::actingAs(cnsUser($world['parent']));
        $snapshots = collect(postJson('/api/consolidation-runs', cnsPayload($world))->assertCreated()->json('data.rate_snapshots'))->keyBy('company_id');

        // (15.000 + 17.000 + 16.000) / 3 = 16.000
        expect($snapshots[$world['sub']->id]['average_rate'])->toBe('16000.000000');
    });
});

describe('Eliminasi otomatis saldo antar perusahaan bertanda', function () {
    it('saldo kontra negatif kedua sisi tereliminasi bersih ke 0 (tidak digandakan)', function () {
        $world = cnsWorld();
        $accounts = $world['accounts'];

        // 11900 induk: +1,6 jt -> -1,6 jt; 21900 anak: 100 USD -> -100 USD (x16.000 = -1,6 jt).
        cnsPost($world['parent'], $world['fiscalYear'], $accounts, '2026-06-10', [['11110', '3200000.00', '0.00'], ['11900', '0.00', '3200000.00']]);
        cnsPost($world['sub'], $world['fiscalYear'], $accounts, '2026-06-10', [['21900', '200.00', '0.00'], ['11110', '0.00', '200.00']]);

        $ulid = cnsRun($world);
        $run = ConsolidationRun::query()->where('ulid', $ulid)->firstOrFail();
        $balance = $run->eliminations()->where('elimination_type', 'auto_ic_balance')->firstOrFail();

        expect($balance->amount)->toBe('1600000.00')
            ->and($balance->debit_account_code)->toBe('11900')
            ->and($balance->credit_account_code)->toBe('21900');

        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');
        expect(collect($report['balance_sheet']['assets'])->pluck('code')->all())->not->toContain('11900')
            ->and(collect($report['balance_sheet']['liabilities'])->pluck('code')->all())->not->toContain('21900')
            ->and($report['balance_sheet']['balance_diff'])->toBe('0.00');
    });

    it('saldo bertanda berlawanan (+ dan -) tidak dieliminasi sehingga tidak digandakan', function () {
        $world = cnsWorld();

        // 21900 anak menjadi -100 USD (-1,6 jt) sementara 11900 induk tetap +1,6 jt.
        cnsPost($world['sub'], $world['fiscalYear'], $world['accounts'], '2026-06-10', [['21900', '200.00', '0.00'], ['11110', '0.00', '200.00']]);

        $ulid = cnsRun($world);
        $run = ConsolidationRun::query()->where('ulid', $ulid)->firstOrFail();

        expect($run->eliminations()->where('elimination_type', 'auto_ic_balance')->count())->toBe(0);

        $report = getJson("/api/consolidation-runs/{$ulid}")->assertOk()->json('data.report');
        $assets = collect($report['balance_sheet']['assets'])->keyBy('code');
        $liabilities = collect($report['balance_sheet']['liabilities'])->keyBy('code');

        expect($assets['11900']['balance'])->toBe('1600000.00')
            ->and($liabilities['21900']['balance'])->toBe('-1600000.00');
    });
});

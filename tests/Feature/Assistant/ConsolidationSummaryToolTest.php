<?php

use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\User;
use App\Services\Assistant\Tools\ConsolidationSummaryTool;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use App\Services\Assistant\Tools\ToolRegistry;
use Database\Seeders\MultiEntityDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/** Registri berisi hanya tool konsolidasi; setiap test membangun registri sendiri (mandiri). */
function cstRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(ConsolidationSummaryTool::class));

    return $registry;
}

/**
 * @param  list<string>  $permissions
 */
function cstUser(array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $ids = array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id,
        $permissions,
    );

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

function cstBothPermissions(): User
{
    return cstUser(['view_all_companies', 'consolidation_report']);
}

/**
 * Run konsolidasi minimal dengan summary_json yang dikendalikan test (angka tetap, tanpa mesin konsolidasi).
 *
 * @param  array<string, string>  $summary
 */
function cstRun(array $summary, string $asOfDate = '2026-06-30', string $status = 'completed'): ConsolidationRun
{
    static $sequence = 0;
    $sequence++;

    $parent = Company::query()->orderBy('id')->firstOrFail();
    $idr = Currency::query()->firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true]);
    $fiscalYear = FiscalYear::query()->firstOrCreate(['name' => 'FY-cst'], ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);

    return ConsolidationRun::query()->create([
        'run_number' => sprintf('CNS-2026-%06d', $sequence),
        'parent_company_id' => $parent->id,
        'fiscal_year_id' => $fiscalYear->id,
        'as_of_date' => $asOfDate,
        'reporting_currency_id' => $idr->id,
        'status' => $status,
        'rate_snapshots' => [['company_id' => $parent->id], ['company_id' => $parent->id + 1]],
        'summary_json' => $summary,
    ]);
}

/** @return array<string, string> */
function cstSummary(): array
{
    return [
        'total_assets' => '9007199254740993.10',
        'total_liabilities' => '4000000000.05',
        'controlling_equity' => '4500000000.00',
        'controlling_cta' => '125000.50',
        'controlling_cye' => '750000000.25',
        'nci_equity' => '500000000.00',
        'nci_net_income' => '50000000.00',
        'total_equity_and_nci' => '5000000000.00',
        'balance_diff' => '0.00',
        'total_eliminations' => '1500000.00',
    ];
}

test('dual gate: tanpa view_all_companies ditolak 403', function () {
    cstRegistry()->invoke('consolidation_summary', cstUser(['consolidation_report']), []);
})->throws(ApiErrorException::class);

test('dual gate: tanpa consolidation_report ditolak 403', function () {
    cstRegistry()->invoke('consolidation_summary', cstUser(['view_all_companies']), []);
})->throws(ApiErrorException::class);

test('dual gate: tanpa izin sama sekali atau tanpa employee ditolak 403', function (bool $withEmployee) {
    $user = $withEmployee ? cstUser([]) : User::factory()->create();

    expect(fn () => cstRegistry()->invoke('consolidation_summary', $user, []))->toThrow(ApiErrorException::class);
})->with([[true], [false]]);

test('dual gate: tool tidak tampil di toolsForUser kecuali kedua izin dimiliki', function () {
    $registry = cstRegistry();
    $names = fn (User $user): array => array_column(array_column($registry->toolsForUser($user), 'function'), 'name');

    expect($names(cstUser(['view_all_companies'])))->toBe([])
        ->and($names(cstUser(['consolidation_report'])))->toBe([])
        ->and($names(cstBothPermissions()))->toBe(['consolidation_summary']);
});

test('dual gate: user dengan kedua izin berhasil', function () {
    cstRun(cstSummary());

    $result = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), []);

    expect($result->data['latest_run']['run_number'])->toStartWith('CNS-2026-')
        ->and($result->rowCount)->toBeGreaterThanOrEqual(1);
});

test('total agregat memakai BCMath murni tanpa kehilangan presisi float', function () {
    cstRun(cstSummary());

    $totals = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), [])->data['latest_run']['totals'];

    // 9007199254740993.10 melampaui 2^53: cast float akan membulatkannya. String BCMath harus utuh.
    expect($totals['total_assets'])->toBe('9007199254740993.10')
        ->and($totals['total_liabilities'])->toBe('4000000000.05')
        ->and($totals['controlling_equity'])->toBe('4500000000.00')
        ->and($totals['cta_33000'])->toBe('125000.50')
        ->and($totals['nci_34000'])->toBe('500000000.00')
        ->and($totals['net_income_controlling'])->toBe('750000000.25')
        ->and($totals['net_income_nci'])->toBe('50000000.00')
        ->and($totals['total_equity_and_nci'])->toBe('5000000000.00')
        ->and($totals['balance_diff'])->toBe('0.00')
        ->and($totals['total_eliminations'])->toBe('1500000.00');
});

test('nilai summary non-numerik atau notasi ilmiah menjadi 0.00', function () {
    cstRun([...cstSummary(), 'total_assets' => '1e5', 'total_liabilities' => 'abc', 'nci_equity' => '']);

    $totals = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), [])->data['latest_run']['totals'];

    expect($totals['total_assets'])->toBe('0.00')
        ->and($totals['total_liabilities'])->toBe('0.00')
        ->and($totals['nci_34000'])->toBe('0.00');
});

test('run diurutkan terbaru dulu, dibatasi limit, dan menyertakan jumlah eliminasi', function () {
    $oldest = cstRun(cstSummary(), '2026-03-31');
    cstRun(cstSummary(), '2026-06-30', 'locked');
    cstRun(cstSummary(), '2026-05-31');

    ConsolidationElimination::query()->create([
        'consolidation_run_id' => $oldest->id,
        'elimination_type' => ConsolidationElimination::TYPE_MANUAL_OTHER,
        'debit_account_code' => '41000',
        'credit_account_code' => '51000',
        'amount' => '10.00',
        'description' => 'Penyesuaian eliminasi',
        'is_automatic' => false,
    ]);

    $data = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), ['limit' => 2])->data;

    expect(array_column($data['consolidation_runs'], 'as_of_date'))->toBe(['2026-06-30', '2026-05-31'])
        ->and($data['latest_run']['status'])->toBe('locked')
        ->and($data['latest_run']['reporting_currency_code'])->toBe('IDR')
        ->and($data['latest_run']['entity_count'])->toBe(2);

    $all = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), [])->data['consolidation_runs'];
    $withManual = collect($all)->firstWhere('as_of_date', '2026-03-31');

    expect($withManual['elimination_counts'])->toBe(['automatic' => 0, 'manual' => 1]);
});

test('belum ada run: daftar kosong, latest_run null, rekonsiliasi nol, dan tidak error', function () {
    $data = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), [])->data;

    expect($data['consolidation_runs'])->toBe([])
        ->and($data['latest_run'])->toBeNull()
        ->and($data['entities']['active_count'])->toBe(Company::query()->where('is_active', true)->count())
        ->and($data['intercompany_reconciliation']['pair_count'])->toBe(0)
        ->and($data['intercompany_reconciliation']['matched_count'])->toBe(0)
        ->and($data['intercompany_reconciliation']['mismatch_count'])->toBe(0)
        ->and($data['intercompany_reconciliation']['pairs'])->toBe([]);
});

test('jumlah entitas aktif tidak menghitung perusahaan nonaktif', function () {
    $active = Company::query()->where('is_active', true)->count();
    Company::factory()->create(['is_active' => true]);
    Company::factory()->create(['is_active' => false]);

    $entities = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), [])->data['entities'];

    expect($entities['active_count'])->toBe($active + 1)
        ->and($entities['total_count'])->toBe($active + 2);
});

test('rekonsiliasi pasangan antar perusahaan: cocok vs tidak cocok dari data demo', function () {
    $this->seed(MultiEntityDemoSeeder::class);

    $data = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), [])->data;
    $rec = $data['intercompany_reconciliation'];

    // Pasangan IDR-IDR cocok persis; pasangan lintas SGD selisih translasi kurs.
    expect($rec['pair_count'])->toBe(4)
        ->and($rec['matched_count'])->toBe(2)
        ->and($rec['mismatch_count'])->toBe(2)
        ->and($data['entities']['active_count'])->toBeGreaterThanOrEqual(4)
        ->and($data['latest_run']['status'])->toBe('completed')
        ->and($data['latest_run']['totals']['balance_diff'])->toBe('0.00');

    $matched = collect($rec['pairs'])->where('status', 'matched');
    expect($matched)->toHaveCount(2)
        ->and($matched->pluck('receivable_payable_variance')->unique()->all())->toBe(['0.00']);
});

test('nol PII: hanya kode entitas dan agregat, tanpa data pribadi atau identitas pajak', function () {
    $this->seed(MultiEntityDemoSeeder::class);
    Company::query()->where('code', 'NDS')->update(['tax_id' => '01.234.567.8-901.000']);

    $user = cstBothPermissions();
    $json = (string) json_encode(cstRegistry()->invoke('consolidation_summary', $user, [])->data, JSON_UNESCAPED_UNICODE);

    expect($json)->not->toContain('01.234.567.8-901.000')
        ->and($json)->not->toContain($user->email)
        ->and($json)->not->toContain($user->name)
        ->and($json)->not->toMatch('/npwp|tax_id|email|phone|telepon|nik|address|alamat|employee/i')
        ->and($json)->not->toContain('Nusantara Distribusi Sejahtera');
});

test('argumen tak dikenal atau tidak valid ditolak', function (array $args) {
    cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), $args);
})->with([
    'kunci tak dikenal' => [['bebas' => 1]],
    'limit nol' => [['limit' => 0]],
    'limit melebihi maksimum' => [['limit' => 11]],
    'as_of_date bukan tanggal' => [['as_of_date' => '30/06/2026']],
])->throws(ValidationException::class);

test('as_of_date kosong, spasi, atau null jatuh ke tanggal bersih tanpa error SQL', function (mixed $value) {
    $data = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), ['as_of_date' => $value])->data;

    expect($data['intercompany_reconciliation']['as_of_date'])->toBe(now()->toDateString());
})->with([
    'string kosong' => [''],
    'hanya spasi' => ['   '],
    'null' => [null],
]);

test('as_of_date valid dengan spasi di tepi di-trim', function () {
    $data = cstRegistry()->invoke('consolidation_summary', cstBothPermissions(), ['as_of_date' => ' 2026-06-30 '])->data;

    expect($data['intercompany_reconciliation']['as_of_date'])->toBe('2026-06-30');
});

test('skema ketat, scopeMode none, dan kedua izin terdaftar sebagai metadata', function () {
    $tool = app(ConsolidationSummaryTool::class);
    $schema = $tool->inputSchema();

    expect($tool->name())->toBe('consolidation_summary')
        ->and($tool->scopeMode())->toBe('none')
        ->and($tool->permissionsAny())->toBe(['view_all_companies', 'consolidation_report'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and(array_keys($schema['properties']))->toBe(['limit', 'as_of_date']);
});

test('terdaftar di registri produksi, selector, dan katalog tautan dengan gerbang ganda', function () {
    expect(app(ToolRegistry::class)->get('consolidation_summary'))->toBeInstanceOf(ConsolidationSummaryTool::class);

    $definitions = [
        ['type' => 'function', 'function' => ['name' => 'consolidation_summary', 'description' => 'x', 'parameters' => ['type' => 'object']]],
        ['type' => 'function', 'function' => ['name' => 'stock_on_hand', 'description' => 'x', 'parameters' => ['type' => 'object']]],
    ];
    $pick = fn (string $question, ?string $page = null): array => array_column(array_column((new ContextualToolSelector)->select($definitions, $question, $page), 'function'), 'name');

    expect($pick('Bagaimana ringkasan konsolidasi grup?')[0])->toBe('consolidation_summary')
        ->and($pick('berapa NCI dan eliminasi antar perusahaan')[0])->toBe('consolidation_summary')
        ->and($pick('halo', '/reports/consolidation')[0])->toBe('consolidation_summary')
        ->and($pick('halo', '/accounting/intercompany')[0])->toBe('consolidation_summary')
        ->and($pick('halo', '/companies')[0])->toBe('consolidation_summary');

    $catalog = app(ReportLinkCatalog::class);
    $both = cstBothPermissions();

    expect($catalog->buildLink($both, 'consolidation', ['run' => '01HZXAMPLEULID0000000000AA']))->toBe('/reports/consolidation?run=01HZXAMPLEULID0000000000AA')
        ->and($catalog->buildLink(cstUser(['consolidation_report']), 'consolidation'))->toBeNull()
        ->and($catalog->buildLink(cstUser(['view_all_companies']), 'consolidation'))->toBeNull()
        ->and($catalog->buildLink(cstUser(['intercompany_transaction']), 'intercompany'))->toBe('/accounting/intercompany')
        ->and($catalog->buildLink(cstUser([]), 'intercompany'))->toBeNull();
});

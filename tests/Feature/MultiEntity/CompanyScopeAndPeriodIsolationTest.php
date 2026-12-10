<?php

use App\Actions\AccountBalances\RecalculateAccountBalancesAction;
use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\JournalEntries\PostJournalAction;
use App\Actions\JournalEntries\UpdateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\PeriodClosings\ClosePeriodAction;
use App\Actions\PeriodClosings\ReopenPeriodAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Middleware\ResolveCompanyContext;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Access\BranchScopeResolver;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('multi-entity');

/**
 * Pengguna dengan employment aktif di $company (opsional cabang) dan izin tertentu.
 *
 * @param  array<int, string>  $permissions
 */
function scopeUserIn(Company $company, array $permissions = [], ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

function defaultScopeCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
}

/**
 * Jurnal posted milik $company dengan satu baris pendapatan dan satu baris beban.
 *
 * @return array{revenue: Account, expense: Account}
 */
function postScopedJournal(Company $company, FiscalYear $fiscalYear, CoaVersion $coa, string $date, string $revenue, string $expense): array
{
    $revenueAccount = Account::query()->firstOrCreate(
        ['coa_version_id' => $coa->id, 'code' => '41000'],
        ['name' => 'Pendapatan', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 1, 'is_active' => true],
    );
    $expenseAccount = Account::query()->firstOrCreate(
        ['coa_version_id' => $coa->id, 'code' => '51000'],
        ['name' => 'Beban', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 1, 'is_active' => true],
    );

    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => $date,
        'status' => 'posted',
        'journal_type' => 'general',
        'branch_id' => null,
    ]);
    $entry->lines()->create(['account_id' => $revenueAccount->id, 'debit' => '0.00', 'credit' => $revenue]);
    $entry->lines()->create(['account_id' => $expenseAccount->id, 'debit' => $expense, 'credit' => '0.00']);

    return ['revenue' => $revenueAccount, 'expense' => $expenseAccount];
}

function scopeFiscalYear(): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => 'FY-2026-scope',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    return [$fiscalYear, $coa];
}

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum'])->get('api/_probe/active-company', function (Request $request) {
        return response()->json([
            'attribute' => $request->attributes->get('active_company_id'),
            'controller' => (new class
            {
                use ResolvesCompanyScope;

                public function value(Request $request): int
                {
                    return $this->activeCompanyId($request);
                }
            })->value($request),
        ]);
    });
});

describe('CompanyScopeResolver & ResolveCompanyContext', function () {
    it('single-company: resolusi deterministik ke perusahaan default tanpa header', function () {
        $default = defaultScopeCompany();
        $user = scopeUserIn($default);
        Sanctum::actingAs($user);

        getJson('/api/_probe/active-company')
            ->assertOk()
            ->assertJsonPath('attribute', $default->id)
            ->assertJsonPath('controller', $default->id);
    });

    it('user tanpa employment jatuh ke perusahaan default (is_default) lalu MIN(id)', function () {
        $default = defaultScopeCompany();
        Company::factory()->create();
        $user = User::factory()->create();
        Employee::factory()->create(['user_id' => $user->id]);
        Sanctum::actingAs($user);

        getJson('/api/_probe/active-company')->assertOk()->assertJsonPath('attribute', $default->id);

        Company::query()->update(['is_default' => false]);
        $resolver = app(CompanyScopeResolver::class);
        expect($resolver->defaultCompanyId())->toBe((int) Company::query()->min('id'));
    });

    it('dua request berturut-turut pada container yang sama tidak membocorkan state (Octane)', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        $admin = scopeUserIn($companyA, ['view_all_companies']);
        Sanctum::actingAs($admin);

        getJson('/api/_probe/active-company', ['X-Company-Id' => (string) $companyA->id])
            ->assertOk()->assertJsonPath('attribute', $companyA->id);
        getJson('/api/_probe/active-company', ['X-Company-Id' => (string) $companyB->id])
            ->assertOk()->assertJsonPath('attribute', $companyB->id)->assertJsonPath('controller', $companyB->id);
        // Request ketiga tanpa header kembali ke perusahaan milik user, bukan sisa request sebelumnya.
        getJson('/api/_probe/active-company')
            ->assertOk()->assertJsonPath('attribute', $companyA->id);

        $resolver = app(CompanyScopeResolver::class);
        $first = Request::create('/x', 'GET', [], [], [], ['HTTP_X_COMPANY_ID' => (string) $companyB->id]);
        $second = Request::create('/x', 'GET');
        expect($resolver->resolve($first, $admin))->toBe($companyB->id)
            ->and($resolver->resolve($second, $admin))->toBe($companyA->id)
            ->and((new ReflectionClass($resolver))->getStaticProperties())->toBe([]);
    });

    it('user tanpa view_all_companies yang meminta perusahaan lain ditolak 403 (header & query)', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        Sanctum::actingAs(scopeUserIn($companyA));

        getJson('/api/_probe/active-company', ['X-Company-Id' => (string) $companyB->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        $request = Request::create('/x', 'GET', ['company_id' => (string) $companyB->id]);
        expect(fn () => app(CompanyScopeResolver::class)->resolve($request, User::query()->latest('id')->first()))
            ->toThrow(ApiErrorException::class);

        getJson('/api/_probe/active-company', ['X-Company-Id' => (string) $companyA->id])->assertOk();
    });

    it('menolak header tidak valid atau perusahaan tidak ada (fail-closed, tanpa fallback diam-diam)', function () {
        Sanctum::actingAs(scopeUserIn(defaultScopeCompany(), ['view_all_companies']));

        getJson('/api/_probe/active-company', ['X-Company-Id' => '999999'])->assertForbidden();
        getJson('/api/_probe/active-company', ['X-Company-Id' => 'abc'])->assertForbidden();
        getJson('/api/_probe/active-company', ['X-Company-Id' => '1e3'])->assertForbidden();
    });

    it('user dengan view_all_companies boleh beralih ke perusahaan lain', function () {
        $companyB = Company::factory()->create();
        Sanctum::actingAs(scopeUserIn(defaultScopeCompany(), ['view_all_companies']));

        getJson('/api/_probe/active-company', ['X-Company-Id' => (string) $companyB->id])
            ->assertOk()->assertJsonPath('attribute', $companyB->id);
    });

    it('abortUnlessCompanyInScope menolak record perusahaan lain', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        $user = scopeUserIn($companyA);
        $request = Request::create('/x', 'GET');
        $request->setUserResolver(fn () => $user);
        Sanctum::actingAs($user);

        $guard = new class
        {
            use ResolvesCompanyScope;

            public function check(Request $request, ?int $companyId): void
            {
                $this->abortUnlessCompanyInScope($request, $companyId);
            }
        };

        $guard->check($request, $companyA->id);
        $guard->check($request, null);
        expect(fn () => $guard->check($request, $companyB->id))->toThrow(ApiErrorException::class);
    });

    it('legacy site: store period-closing memakai perusahaan aktif request', function () {
        $companyB = Company::factory()->create();
        [$fiscalYear, $coa] = scopeFiscalYear();
        $retained = Account::factory()->create(['coa_version_id' => $coa->id]);
        Sanctum::actingAs(scopeUserIn(defaultScopeCompany(), ['period_closing', 'period_closing.create', 'view_all_companies']));

        postJson('/api/period-closings', [
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 3,
            'period_year' => 2026,
            'closing_type' => 'monthly',
            'retained_earnings_account_id' => $retained->id,
        ], ['X-Company-Id' => (string) $companyB->id])->assertCreated();

        expect(PeriodClosing::query()->latest('id')->value('company_id'))->toBe($companyB->id);
    });
});

describe('BranchScopeResolver dibatasi perusahaan aktif', function () {
    it('daftar cabang dan resolusi dibatasi ke company_id aktif', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        $admin = scopeUserIn($companyA, ['view_all_branches', 'view_all_companies']);
        $resolver = app(BranchScopeResolver::class);

        expect($resolver->allowedBranchIds($admin, $companyA->id))->toContain($branchA->id)->not->toContain($branchB->id)
            ->and($resolver->allowedBranchIds($admin, $companyB->id))->toBe([$branchB->id])
            ->and($resolver->resolve($admin, $branchA->id, companyId: $companyA->id))->toBe($branchA->id)
            ->and($resolver->resolve($admin, null, companyId: $companyA->id))->toBeNull()
            ->and(fn () => $resolver->resolve($admin, $branchB->id, companyId: $companyA->id))->toThrow(ApiErrorException::class);
    });

    it('user terikat satu cabang hanya mendapat cabangnya; tanpa companyId perilaku lama tidak berubah', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        $user = scopeUserIn($companyA, [], $branchA);
        $resolver = app(BranchScopeResolver::class);

        expect($resolver->allowedBranchIds($user, $companyA->id))->toBe([$branchA->id])
            ->and($resolver->resolve($user, $branchB->id))->toBe($branchA->id)
            ->and($resolver->resolve($user, null, true, $companyA->id))->toBe($branchA->id)
            ->and($resolver->constrainToCompany(null, $companyA->id))->toBeNull()
            ->and($resolver->constrainToCompany($branchB->id, null))->toBe($branchB->id);
    });
});

describe('Penutupan periode & saldo per perusahaan', function () {
    it('penutupan bulan Company A tidak mengunci posting Company B', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear] = scopeFiscalYear();
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        PeriodClosing::factory()->closed()->create([
            'company_id' => $companyA->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 3,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ]);
        $guard = app(AssertPeriodOpenForPostingAction::class);

        expect(fn () => $guard->execute($fiscalYear->id, '2026-03-15', $companyA->id))
            ->toThrow(ValidationException::class);
        $guard->execute($fiscalYear->id, '2026-03-15', $companyB->id);
        $guard->execute($fiscalYear->id, '2026-03-15', null, $branchB->id);
        // Tanpa company/branch: perusahaan default (A) -> backward-compatible, terkunci.
        expect($guard->isLocked($fiscalYear->id, Carbon::parse('2026-03-15')))->toBeTrue()
            ->and($guard->isLocked($fiscalYear->id, Carbon::parse('2026-04-15'), $companyA->id))->toBeFalse();
    });

    it('penutupan tahunan Company A tidak mengunci Company B dan tidak menolkan P&L Company B', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear, $coa] = scopeFiscalYear();
        $retained = Account::factory()->create(['coa_version_id' => $coa->id, 'type' => 'equity', 'normal_balance' => 'credit']);
        postScopedJournal($companyA, $fiscalYear, $coa, '2026-02-10', '1000.00', '400.00');
        postScopedJournal($companyB, $fiscalYear, $coa, '2026-02-11', '5000.00', '1000.00');
        $this->actingAs(User::factory()->create());

        $closing = PeriodClosing::factory()->annual()->create([
            'company_id' => $companyA->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_year' => 2026,
            'retained_earnings_account_id' => $retained->id,
            'status' => 'draft',
        ]);

        $closed = app(ClosePeriodAction::class)->execute($closing);

        $entry = JournalEntry::query()->findOrFail($closed->closing_journal_entry_id);
        expect($entry->company_id)->toBe($companyA->id)
            ->and((float) $closed->net_income)->toBe(600.0);

        $companyBLines = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entries.company_id', $companyB->id)
            ->where('journal_entries.journal_type', 'closing')
            ->count();
        expect($companyBLines)->toBe(0);

        $guard = app(AssertPeriodOpenForPostingAction::class);
        expect(fn () => $guard->execute($fiscalYear->id, '2026-06-01', $companyA->id))
            ->toThrow(ValidationException::class);
        $guard->execute($fiscalYear->id, '2026-06-01', $companyB->id);
    });

    it('RecalculateAccountBalancesAction menghitung & menyimpan saldo per perusahaan', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear, $coa] = scopeFiscalYear();
        $accounts = postScopedJournal($companyA, $fiscalYear, $coa, '2026-03-10', '1000.00', '400.00');
        postScopedJournal($companyB, $fiscalYear, $coa, '2026-03-12', '5000.00', '1000.00');
        $action = app(RecalculateAccountBalancesAction::class);

        $action->execute($fiscalYear->id, 3, 2026, $companyA->id);
        $action->execute($fiscalYear->id, 3, 2026, $companyB->id);

        $balance = fn (Company $company, Account $account) => AccountBalance::query()
            ->where('company_id', $company->id)
            ->where('account_id', $account->id)
            ->where('period_month', 3)
            ->firstOrFail();

        expect((float) $balance($companyA, $accounts['revenue'])->credit_total)->toBe(1000.0)
            ->and((float) $balance($companyB, $accounts['revenue'])->credit_total)->toBe(5000.0)
            ->and((float) $balance($companyA, $accounts['expense'])->closing_balance)->toBe(400.0)
            ->and((float) $balance($companyB, $accounts['expense'])->closing_balance)->toBe(1000.0)
            ->and(AccountBalance::query()->where('account_id', $accounts['revenue']->id)->count())->toBe(2);

        // Hitung ulang idempoten per perusahaan (tidak menduplikasi baris, tidak menimpa perusahaan lain).
        $action->execute($fiscalYear->id, 3, 2026, $companyA->id);
        expect(AccountBalance::query()->where('account_id', $accounts['revenue']->id)->count())->toBe(2)
            ->and((float) $balance($companyB, $accounts['revenue'])->credit_total)->toBe(5000.0);
    });

    it('tanpa companyId saldo dihitung untuk perusahaan default (single-company tidak berubah)', function () {
        $default = defaultScopeCompany();
        [$fiscalYear, $coa] = scopeFiscalYear();
        $accounts = postScopedJournal($default, $fiscalYear, $coa, '2026-05-10', '700.00', '200.00');

        app(RecalculateAccountBalancesAction::class)->execute($fiscalYear->id, 5, 2026);

        $row = AccountBalance::query()->where('account_id', $accounts['revenue']->id)->where('period_month', 5)->firstOrFail();
        expect($row->company_id)->toBe($default->id)->and((float) $row->closing_balance)->toBe(700.0);
    });
});

describe('Mata uang fungsional pada FX services', function () {
    it('no-op untuk perusahaan IDR (default) dan menurunkan fungsional dari base currency', function () {
        $idr = Currency::query()->firstOrCreate(
            ['code' => 'IDR'],
            ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
        );
        $company = Company::factory()->create(['base_currency_id' => $idr->id]);
        $fx = app(DocumentFxCalculator::class);

        expect(DocumentFxCalculator::functionalCurrencyFor(null))->toBe('IDR')
            ->and(DocumentFxCalculator::functionalCurrencyFor($company->id))->toBe('IDR')
            ->and(DocumentFxCalculator::functionalCurrencyFor(Company::factory()->create(['base_currency_id' => null])->id))->toBe('IDR')
            ->and($fx->resolveCommercialRate('IDR', '2026-03-01'))->toBe('1.000000')
            ->and($fx->resolveCommercialRate('idr', '2026-03-01', null, $company->id, '1', 'IDR'))->toBe('1.000000')
            ->and($fx->computeTotals('IDR', '1.000000', '100.00', '11.00', '111.00'))->toBe([
                'exchange_rate' => '1.000000',
                'base_subtotal' => '100.00',
                'base_tax_amount' => '11.00',
                'base_grand_total' => '111.00',
            ])
            ->and(fn () => $fx->resolveCommercialRate('IDR', '2026-03-01', null, null, '2'))->toThrow(ApiErrorException::class)
            ->and(fn () => $fx->computeTotals('IDR', '2.000000', '1.00', '0.00', '1.00'))->toThrow(ApiErrorException::class);
    });

    it('faktur USD pada entitas anak berfungsional USD berkurs 1.000000 tanpa konversi ganda', function () {
        $usd = Currency::query()->firstOrCreate(
            ['code' => 'USD'],
            ['name' => 'Dolar Amerika', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true],
        );
        $subsidiary = Company::factory()->create(['base_currency_id' => $usd->id]);
        $functional = DocumentFxCalculator::functionalCurrencyFor($subsidiary->id);
        $fx = app(DocumentFxCalculator::class);

        expect($functional)->toBe('USD')
            ->and($fx->resolveCommercialRate('USD', '2026-03-01', null, $subsidiary->id, null, $functional))->toBe('1.000000')
            ->and($fx->resolveCommercialRate('USD', '2026-03-01', null, $subsidiary->id, '1.000000', $functional))->toBe('1.000000')
            ->and($fx->computeTotals('USD', '1.000000', '100.00', '11.00', '111.00', $functional))->toBe([
                'exchange_rate' => '1.000000',
                'base_subtotal' => '100.00',
                'base_tax_amount' => '11.00',
                'base_grand_total' => '111.00',
            ])
            ->and(fn () => $fx->resolveCommercialRate('USD', '2026-03-01', null, $subsidiary->id, '16000', $functional))->toThrow(ApiErrorException::class)
            ->and(fn () => $fx->computeTotals('USD', '16000.000000', '1.00', '0.00', '1.00', $functional))->toThrow(ApiErrorException::class);
    });

    it('ConvertsJournalLinesToBaseCurrency: no-op untuk IDR, tanpa konversi ganda untuk mata uang fungsional', function () {
        $converter = new class
        {
            use ConvertsJournalLinesToBaseCurrency;

            public function foreign(?string $currency, ?string $functional = null): bool
            {
                return $this->isForeignCurrency($currency, $functional);
            }

            public function converter(?string $currency, string $rate, ?string $functional = null): ?callable
            {
                return $this->baseConverterFor($currency, $rate, '2026-03-01', $functional);
            }
        };

        expect($converter->foreign(null))->toBeFalse()
            ->and($converter->foreign('IDR'))->toBeFalse()
            ->and($converter->foreign('USD'))->toBeTrue()
            ->and($converter->foreign('USD', 'USD'))->toBeFalse()
            ->and($converter->foreign('IDR', 'USD'))->toBeTrue()
            ->and($converter->converter('IDR', '1.000000'))->toBeNull()
            ->and($converter->converter('USD', '1.000000', 'USD'))->toBeNull()
            ->and($converter->converter('USD', '16000', 'IDR')(2))->toBe(32000.0)
            ->and($converter->converter('USD', '16000')(2))->toBe(32000.0)
            ->and($converter->converter('SGD', '0.75', 'USD')(100))->toBe(75.0);
    });
});

describe('Hardening review PR #1109 (T4D-PR3a)', function () {
    it('(a) perusahaan non-aktif ditolak 403 company.scope_forbidden tanpa data oracle', function () {
        $inactive = Company::factory()->create(['is_active' => false]);
        Sanctum::actingAs(scopeUserIn(defaultScopeCompany(), ['view_all_companies']));

        getJson('/api/_probe/active-company', ['X-Company-Id' => (string) $inactive->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        getJson('/api/_probe/active-company', ['X-Company-Id' => '999999'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('(b) query array, leading-zero, dan header kosong + ?company_id= diperlakukan fail-closed tanpa HTTP 500', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();

        Sanctum::actingAs(scopeUserIn($companyA, ['view_all_companies']));
        getJson('/api/_probe/active-company?company_id[]=1')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        getJson('/api/_probe/active-company', ['X-Company-Id' => '0' . $companyA->id])->assertForbidden();
        getJson('/api/_probe/active-company', ['X-Company-Id' => '0'])->assertForbidden();

        // Header kosong = tidak ada header: jatuh ke ?company_id= dan konteks tetap satu sumber.
        getJson('/api/_probe/active-company?company_id=' . $companyB->id, ['X-Company-Id' => ''])
            ->assertOk()
            ->assertJsonPath('controller', $companyB->id);

        $resolver = app(CompanyScopeResolver::class);
        $request = Request::create('/x', 'GET', ['company_id' => (string) $companyB->id], [], [], ['HTTP_X_COMPANY_ID' => '']);
        $admin = User::query()->latest('id')->first();
        expect($resolver->resolve($request, $admin))->toBe($companyB->id)
            ->and($request->attributes->get(CompanyScopeResolver::ATTRIBUTE))->toBe($companyB->id);
    });

    it('(c) PostJournalAction & UpdateJournalEntryAction mengunci periode per perusahaan dua arah', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear, $coa] = scopeFiscalYear();
        $accounts = postScopedJournal($companyB, $fiscalYear, $coa, '2026-02-01', '10.00', '10.00');
        $this->actingAs(User::factory()->create());

        $draft = function (Company $company, string $date) use ($fiscalYear, $accounts): JournalEntry {
            $entry = JournalEntry::factory()->create([
                'company_id' => $company->id,
                'fiscal_year_id' => $fiscalYear->id,
                'entry_date' => $date,
                'status' => 'draft',
                'journal_type' => 'general',
                'branch_id' => null,
            ]);
            $entry->lines()->create(['account_id' => $accounts['expense']->id, 'debit' => '25.00', 'credit' => '0.00']);
            $entry->lines()->create(['account_id' => $accounts['revenue']->id, 'debit' => '0.00', 'credit' => '25.00']);

            return $entry;
        };
        $payload = fn (string $date): array => [
            'entry_date' => $date,
            'description' => 'Penyesuaian periode',
            'lines' => [
                ['account_id' => $accounts['expense']->id, 'debit' => '25.00', 'credit' => '0.00'],
                ['account_id' => $accounts['revenue']->id, 'debit' => '0.00', 'credit' => '25.00'],
            ],
        ];

        // Company A closed Maret: Company B tetap bisa posting & update (tidak ada false-lock).
        PeriodClosing::factory()->closed()->create([
            'company_id' => $companyA->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 3,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ]);
        $postable = $draft($companyB, '2026-03-15');
        $result = app(PostJournalAction::class)->execute([$postable->id]);
        expect($result['success'])->toBe(1)->and($result['failures'])->toBe([])
            ->and($postable->refresh()->status)->toBe('posted');
        app(UpdateJournalEntryAction::class)->execute($draft($companyB, '2026-03-16'), $payload('2026-03-17'));

        // Company B closed Maret: posting & update Company B diblokir (tidak ada bypass).
        PeriodClosing::factory()->closed()->create([
            'company_id' => $companyB->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 3,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ]);
        $blocked = $draft($companyB, '2026-03-20');
        $result = app(PostJournalAction::class)->execute([$blocked->id]);
        expect($result['success'])->toBe(0)->and($result['failures'])->toHaveKey($blocked->id)
            ->and($blocked->refresh()->status)->toBe('draft');
        expect(fn () => app(UpdateJournalEntryAction::class)->execute($draft($companyB, '2026-03-21'), $payload('2026-03-22')))
            ->toThrow(ValidationException::class);
        expect(fn () => app(UpdateJournalEntryAction::class)->execute($draft($companyB, '2026-04-02'), $payload('2026-03-25')))
            ->toThrow(ValidationException::class);
    });

    it('(d) ReopenPeriodAction Company B membuat jurnal pembalik di ledger Company B', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear, $coa] = scopeFiscalYear();
        $retained = Account::factory()->create(['coa_version_id' => $coa->id, 'type' => 'equity', 'normal_balance' => 'credit']);
        postScopedJournal($companyB, $fiscalYear, $coa, '2026-02-11', '5000.00', '1000.00');
        $this->actingAs(User::factory()->create());

        $closing = PeriodClosing::factory()->annual()->create([
            'company_id' => $companyB->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_year' => 2026,
            'retained_earnings_account_id' => $retained->id,
            'status' => 'draft',
        ]);
        $closed = app(ClosePeriodAction::class)->execute($closing);
        $original = JournalEntry::query()->findOrFail($closed->closing_journal_entry_id);
        expect($original->company_id)->toBe($companyB->id);

        app(ReopenPeriodAction::class)->execute($closed);

        $reversal = JournalEntry::query()->where('reference', 'PC-' . $closing->id . '-REOPEN')->firstOrFail();
        expect($reversal->company_id)->toBe($companyB->id)
            ->and(JournalEntry::query()->where('company_id', $companyA->id)->where('reference', 'PC-' . $closing->id . '-REOPEN')->count())->toBe(0)
            ->and($closing->refresh()->status)->toBe('reopened');
    });

    it('(e) PeriodClosingController terisolasi lintas perusahaan: index terfilter, show/close/reopen 403', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear] = scopeFiscalYear();
        $closingA = PeriodClosing::factory()->closed()->create([
            'company_id' => $companyA->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 1,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ]);
        $closingB = PeriodClosing::factory()->closed()->create([
            'company_id' => $companyB->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 2,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ]);

        Sanctum::actingAs(scopeUserIn($companyA, ['period_closing', 'period_closing.edit']));

        $ids = collect(getJson('/api/period-closings')->assertOk()->json('data'))->pluck('id')->all();
        expect($ids)->toContain($closingA->id)->not->toContain($closingB->id);

        getJson("/api/period-closings/{$closingA->id}")->assertOk();
        getJson("/api/period-closings/{$closingB->id}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/period-closings/{$closingB->id}/close")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/period-closings/{$closingB->id}/reopen")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        expect($closingB->refresh()->status)->toBe('closed');

        // view_all_companies + X-Company-Id: B melihat hanya miliknya.
        Sanctum::actingAs(scopeUserIn($companyA, ['period_closing', 'period_closing.edit', 'view_all_companies']));
        $idsB = collect(getJson('/api/period-closings', ['X-Company-Id' => (string) $companyB->id])->assertOk()->json('data'))->pluck('id')->all();
        expect($idsB)->toContain($closingB->id)->not->toContain($closingA->id);
        getJson("/api/period-closings/{$closingA->id}", ['X-Company-Id' => (string) $companyB->id])->assertForbidden();
    });

    it('(f) BranchScopeResolver: tanpa user kosong; view_all_branches tanpa view_all_companies tidak membaca cabang perusahaan lain', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
        $user = scopeUserIn($companyA, ['view_all_branches']);
        $resolver = app(BranchScopeResolver::class);

        expect($resolver->allowedBranchIds(null, $companyA->id))->toBe([])
            ->and($resolver->allowedBranchIds($user, $companyB->id))->toBe([])
            ->and($resolver->allowedBranchIds($user, $companyA->id))->toContain($branchA->id)->not->toContain($branchB->id);

        // applyScope tanpa branchId tetap dibatasi ke cabang yang diizinkan di perusahaan aktif.
        $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id]);
        $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);
        $scoped = fn (?int $companyId, ?User $who) => $resolver
            ->applyScope(Warehouse::query(), null, Warehouse::class, $companyId, $who)
            ->pluck('id')->all();
        $legacy = $resolver->applyScope(Warehouse::query(), null, Warehouse::class)->pluck('id')->all();

        expect($scoped($companyB->id, $user))->toBe([])
            ->and($scoped($companyA->id, null))->toBe([])
            ->and($scoped($companyA->id, $user))->toContain($warehouseA->id)->not->toContain($warehouseB->id)
            ->and($legacy)->toContain($warehouseA->id)->toContain($warehouseB->id);

        $e = null;
        try {
            $resolver->resolve($user, $branchB->id, companyId: $companyA->id);
        } catch (ApiErrorException $e) {
        }
        expect($e)->toBeInstanceOf(ApiErrorException::class)->and($e->errorCode)->toBe('company.scope_forbidden');
    });

    it('(g) baris period_closings lama dengan company_id null tetap mengunci posting (fail-closed) sementara Company A tetap terisolasi dari Company B', function () {
        $companyA = defaultScopeCompany();
        $companyB = Company::factory()->create();
        [$fiscalYear] = scopeFiscalYear();

        PeriodClosing::factory()->closed()->create([
            'company_id' => $companyA->id,
            'fiscal_year_id' => $fiscalYear->id,
            'period_month' => 3,
            'period_year' => 2026,
            'closing_type' => 'monthly',
        ]);

        DB::table('period_closings')->insert([
            'ulid' => PublicUlidColumn::generate(),
            'company_id' => null,
            'fiscal_year_id' => $fiscalYear->id,
            'closing_type' => 'monthly',
            'period_year' => 2026,
            'period_month' => 4,
            'status' => 'closed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $guard = app(AssertPeriodOpenForPostingAction::class);

        expect($guard->isLocked($fiscalYear->id, Carbon::parse('2026-03-15'), $companyB->id))->toBeFalse()
            ->and($guard->isLocked($fiscalYear->id, Carbon::parse('2026-04-15'), $companyA->id))->toBeTrue()
            ->and($guard->isLocked($fiscalYear->id, Carbon::parse('2026-04-15'), $companyB->id))->toBeTrue()
            ->and(fn () => $guard->execute($fiscalYear->id, '2026-04-15', $companyB->id))
            ->toThrow(ValidationException::class);
    });

    it('(h) ResolveCompanyContext untuk user tanpa currentEmployment hanya menambah paling banyak 1 query di luar pemuatan employee', function () {
        $default = defaultScopeCompany();
        $user = User::factory()->create();
        Employee::factory()->create(['user_id' => $user->id]);

        $middleware = app(ResolveCompanyContext::class);

        $user->load('employee');
        Sanctum::actingAs($user);
        $withLoadedEmployee = Request::create('/api/_probe/active-company', 'GET');
        $withLoadedEmployee->setUserResolver(fn () => $user);

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $middleware->handle($withLoadedEmployee, fn () => response()->noContent());
            $queriesWithEmployeeLoaded = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        expect($withLoadedEmployee->attributes->get(CompanyScopeResolver::ATTRIBUTE))->toBe($default->id)
            ->and($queriesWithEmployeeLoaded)->toBeLessThanOrEqual(1);

        $freshUser = User::query()->findOrFail($user->id);
        Sanctum::actingAs($freshUser);
        $withoutLoadedEmployee = Request::create('/api/_probe/active-company', 'GET');
        $withoutLoadedEmployee->setUserResolver(fn () => $freshUser);

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $middleware->handle($withoutLoadedEmployee, fn () => response()->noContent());
            $queriesWithoutEmployeeLoaded = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        expect($withoutLoadedEmployee->attributes->get(CompanyScopeResolver::ATTRIBUTE))->toBe($default->id)
            ->and($queriesWithoutEmployeeLoaded)->toBeLessThanOrEqual(2);
    });
});

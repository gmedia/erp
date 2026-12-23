<?php

use App\Actions\Intercompany\PostIntercompanyTransactionAction;
use App\Domain\Branch\BranchResolverRegistry;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Listeners\DispatchGenericNotification;
use App\Listeners\MirrorIntercompanyApprovalStatus;
use App\Models\Account;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\IntercompanyEliminationRule;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Support\DocumentNumberResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('multi-entity');

const IC_ALL_PERMISSIONS = [
    'intercompany_transaction',
    'intercompany_transaction.create',
    'intercompany_transaction.edit',
    'intercompany_transaction.delete',
    'intercompany_transaction.approve',
    'intercompany_transaction.post',
    'intercompany_transaction.reverse',
];

/**
 * Pengguna dengan employment aktif di $company dan izin tertentu.
 *
 * @param  array<int, string>  $permissions
 */
function icUser(Company $company, array $permissions = IC_ALL_PERMISSIONS, ?Branch $branch = null): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

function icAccount(CoaVersion $coa, string $code, string $type, string $normal, string $name): Account
{
    return Account::query()->firstOrCreate(
        ['coa_version_id' => $coa->id, 'code' => $code],
        ['name' => $name, 'type' => $type, 'normal_balance' => $normal, 'level' => 3, 'is_active' => true],
    );
}

/**
 * Dunia uji mandiri: dua perusahaan (A default, B baru), cabang masing-masing, COA aktif dengan
 * akun intercompany + setting GL, tahun fiskal 2026, mata uang IDR/USD.
 *
 * @return array<string, mixed>
 */
function icWorld(): array
{
    $idr = Currency::query()->firstOrCreate(['code' => 'IDR'], ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true]);
    $usd = Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'Dolar Amerika', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true]);

    $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $companyA->update(['base_currency_id' => $idr->id, 'is_active' => true]);
    $companyB = Company::factory()->create(['base_currency_id' => $idr->id]);
    $companyC = Company::factory()->create(['base_currency_id' => $idr->id]);

    $fiscalYear = FiscalYear::factory()->create(['name' => 'FY-2026-ic', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $accounts = [
        'receivable' => icAccount($coa, '11900', 'asset', 'debit', 'Piutang Antar Perusahaan'),
        'payable' => icAccount($coa, '21900', 'liability', 'credit', 'Utang Antar Perusahaan'),
        'revenue' => icAccount($coa, '41950', 'revenue', 'credit', 'Pendapatan Antar Perusahaan'),
        'expense' => icAccount($coa, '51950', 'expense', 'debit', 'Beban Antar Perusahaan'),
        'cashA' => icAccount($coa, '11110', 'asset', 'debit', 'Kas A'),
        'cashB' => icAccount($coa, '11120', 'asset', 'debit', 'Kas B'),
    ];

    foreach ([
        'intercompany_receivable_account_id' => 'receivable',
        'intercompany_payable_account_id' => 'payable',
        'intercompany_revenue_account_id' => 'revenue',
        'intercompany_expense_account_id' => 'expense',
    ] as $key => $accountKey) {
        Setting::query()->updateOrCreate(['key' => $key], ['group' => 'accounting', 'value' => (string) $accounts[$accountKey]->id, 'type' => 'string']);
    }

    return [
        'idr' => $idr,
        'usd' => $usd,
        'a' => $companyA,
        'b' => $companyB,
        'c' => $companyC,
        'branchA' => Branch::factory()->create(['company_id' => $companyA->id]),
        'branchB' => Branch::factory()->create(['company_id' => $companyB->id]),
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        ...$accounts,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function icPayload(array $world, array $overrides = []): array
{
    return [
        'source_company_id' => $world['a']->id,
        'target_company_id' => $world['b']->id,
        'transaction_type' => 'sale',
        'transaction_date' => '2026-06-15',
        'currency_id' => $world['idr']->id,
        'amount' => '1500000.00',
        'description' => 'Penjualan jasa antar entitas',
        'reference' => 'REF-IC-001',
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function icTransaction(array $world, string $status = 'draft', array $overrides = []): IntercompanyTransaction
{
    static $sequence = 0;
    $sequence++;

    return IntercompanyTransaction::query()->create([
        'transaction_number' => sprintf('IC-2026-T%05d', $sequence),
        ...icPayload($world),
        'status' => $status,
        ...$overrides,
    ]);
}

/**
 * Transaksi approved siap diposting.
 *
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function icApproved(array $world, array $overrides = []): IntercompanyTransaction
{
    return icTransaction($world, 'approved', $overrides);
}

/**
 * @return array{debit: string, credit: string}
 */
function icJournalTotals(int $journalId): array
{
    $journal = JournalEntry::query()->with('lines')->findOrFail($journalId);

    return [
        'debit' => (string) $journal->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00'),
        'credit' => (string) $journal->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00'),
    ];
}

function icCloseMonth(array $world, Company $company, int $month = 6): PeriodClosing
{
    return PeriodClosing::factory()->closed()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'period_month' => $month,
        'period_year' => 2026,
        'retained_earnings_account_id' => $world['receivable']->id,
    ]);
}

function icPosted(array $world): IntercompanyTransaction
{
    $tx = icApproved($world);
    postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk();

    return $tx->refresh();
}

function eliminationPayload(array $overrides = []): array
{
    return [
        'name' => 'Eliminasi piutang-utang',
        'rule_type' => 'receivable_payable',
        'source_account_code' => '11900',
        'target_account_code' => '21900',
        ...$overrides,
    ];
}

describe('CRUD, validasi domain, dan isolasi perusahaan', function () {
    it('membuat, melihat, mengubah, mendaftar, dan menghapus draft via ULID dengan nomor IC', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        $created = postJson('/api/intercompany-transactions', icPayload($world, ['source_branch_id' => $world['branchA']->id, 'target_branch_id' => $world['branchB']->id]))
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.amount', '1500000.00');

        expect($created->json('data.transaction_number'))->toMatch('/\AIC-\d{4}-\d{6}\z/');
        $ulid = (string) $created->json('data.ulid');

        getJson("/api/intercompany-transactions/{$ulid}")->assertOk()->assertJsonPath('data.source_company.id', $world['a']->id);

        putJson("/api/intercompany-transactions/{$ulid}", ['amount' => '2000000.50', 'description' => 'Revisi'])
            ->assertOk()
            ->assertJsonPath('data.amount', '2000000.50')
            ->assertJsonPath('data.target_company_id', $world['b']->id);

        getJson('/api/intercompany-transactions?status=draft&per_page=15')->assertOk()->assertJsonCount(1, 'data');

        deleteJson("/api/intercompany-transactions/{$ulid}")->assertNoContent();
        expect(IntercompanyTransaction::query()->count())->toBe(0);
    });

    it('menerbitkan nomor IC berurutan', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        $first = postJson('/api/intercompany-transactions', icPayload($world))->assertCreated()->json('data.transaction_number');
        $second = postJson('/api/intercompany-transactions', icPayload($world))->assertCreated()->json('data.transaction_number');

        expect($first)->toBe('IC-2026-000001')->and($second)->toBe('IC-2026-000002');
    });

    it('menolak perusahaan sumber = target dengan 422 intercompany.same_company_not_allowed', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['target_company_id' => $world['a']->id]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany.same_company_not_allowed');

        $draft = icTransaction($world);
        putJson("/api/intercompany-transactions/{$draft->ulid}", ['target_company_id' => $world['a']->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany.same_company_not_allowed');
    });

    it('menolak perusahaan tidak aktif', function () {
        $world = icWorld();
        $world['b']->update(['is_active' => false]);
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany.company_inactive');
    });

    it('menolak cabang yang bukan milik perusahaan sumber atau target', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['source_branch_id' => $world['branchB']->id]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany.branch_company_mismatch');

        postJson('/api/intercompany-transactions', icPayload($world, ['target_branch_id' => $world['branchA']->id]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany.branch_company_mismatch');

        expect(IntercompanyTransaction::query()->count())->toBe(0);
    });

    it('menolak nominal nol, negatif, notasi ilmiah, overflow, dan array tanpa HTTP 500', function (mixed $amount) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['amount' => $amount]))->assertStatus(422)->assertJsonValidationErrors('amount');
    })->with(['0', '0.00', '-5', '1e5', '1.234', '99999999999999', '']);

    it('menolak nominal bertipe array tanpa HTTP 500', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['amount' => ['1']]))->assertStatus(422)->assertJsonValidationErrors('amount');
    });

    it('menolak id perusahaan bertipe array tanpa HTTP 500', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['source_company_id' => [1], 'target_company_id' => $world['a']->id, 'currency_id' => ['x']]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['source_company_id', 'currency_id']);
    });

    it('mewajibkan akun lawan untuk loan dan transfer', function (string $type) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['transaction_type' => $type]))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany.counterpart_account_required');

        postJson('/api/intercompany-transactions', icPayload($world, [
            'transaction_type' => $type,
            'source_counterpart_account_id' => $world['cashA']->id,
            'target_counterpart_account_id' => $world['cashB']->id,
        ]))->assertCreated();
    })->with(['loan', 'transfer']);

    it('hanya menghapus draft dan hanya mengubah draft', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $posted = icTransaction($world, 'posted');

        deleteJson("/api/intercompany-transactions/{$posted->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_draft');
        putJson("/api/intercompany-transactions/{$posted->ulid}", ['amount' => '1.00'])->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_draft');
    });

    it('menolak pengguna tanpa izin (403)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a'], ['intercompany_transaction']));

        postJson('/api/intercompany-transactions', icPayload($world))->assertForbidden();
        getJson('/api/intercompany-transactions')->assertOk();
    });

    it('menyembunyikan pasangan perusahaan ketiga: 404 dan daftar kosong', function () {
        $world = icWorld();
        $unrelated = icTransaction($world, 'draft', ['source_company_id' => $world['b']->id, 'target_company_id' => $world['c']->id]);
        $own = icTransaction($world);
        $asCompanyB = icUser($world['b']);
        $asCompanyA = icUser($world['a']);

        Sanctum::actingAs($asCompanyA);
        getJson("/api/intercompany-transactions/{$unrelated->ulid}")->assertNotFound();
        putJson("/api/intercompany-transactions/{$unrelated->ulid}", ['amount' => '1.00'])->assertNotFound();
        deleteJson("/api/intercompany-transactions/{$unrelated->ulid}")->assertNotFound();
        postJson("/api/intercompany-transactions/{$unrelated->ulid}/submit")->assertNotFound();
        getJson("/api/intercompany-transactions/{$own->ulid}")->assertOk();
        expect(collect(getJson('/api/intercompany-transactions')->json('data'))->pluck('id')->all())->toBe([$own->id]);

        // Perusahaan target ikut berhak melihat dokumen yang menjadikannya target.
        Sanctum::actingAs($asCompanyB);
        getJson("/api/intercompany-transactions/{$own->ulid}")->assertOk();
    });

    it('mengizinkan admin lintas perusahaan melihat semua pasangan', function () {
        $world = icWorld();
        $unrelated = icTransaction($world, 'draft', ['source_company_id' => $world['b']->id, 'target_company_id' => $world['c']->id]);
        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'view_all_companies']));

        getJson("/api/intercompany-transactions/{$unrelated->ulid}")->assertOk();
    });

    it('menolak pengguna terbatas membuat dokumen antara dua perusahaan lain (403)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['source_company_id' => $world['b']->id, 'target_company_id' => $world['c']->id]))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('pengguna tanpa view_all_companies tetap bisa memilih perusahaan lawan dan menyimpan transaksi (#1944)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        // Permintaan yang sama dengan dropdown perusahaan di IntercompanyTransactionFormDialog.
        $pick = fn (Company $company): int => getJson("/api/companies/options?is_active=1&search={$company->code}&per_page=50")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->json('data.0.id');

        postJson('/api/intercompany-transactions', icPayload($world, [
            'source_company_id' => $pick($world['a']),
            'target_company_id' => $pick($world['b']),
        ]))
            ->assertCreated()
            ->assertJsonPath('data.source_company_id', $world['a']->id)
            ->assertJsonPath('data.target_company_id', $world['b']->id);
    });

    it('menegakkan cakupan perusahaan SEBELUM validasi: payload tidak valid tetap 403, bukan 422', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, [
            'source_company_id' => $world['b']->id,
            'target_company_id' => $world['c']->id,
            'amount' => '-5',
            'currency_id' => 999999,
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $own = icTransaction($world);
        putJson("/api/intercompany-transactions/{$own->ulid}", ['source_company_id' => $world['b']->id, 'target_company_id' => $world['c']->id, 'amount' => 'abc'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('membatasi pengguna ber-cabang ke cabangnya sendiri dan menolak id non-polos tanpa 500', function () {
        $world = icWorld();
        $otherBranchA = Branch::factory()->create(['company_id' => $world['a']->id]);
        Sanctum::actingAs(icUser($world['a'], IC_ALL_PERMISSIONS, $world['branchA']));

        postJson('/api/intercompany-transactions', icPayload($world, ['source_branch_id' => $otherBranchA->id]))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson('/api/intercompany-transactions', icPayload($world, ['source_branch_id' => $world['branchA']->id]))->assertCreated();

        foreach ([[1], true, '1e3', '-1', ['x' => 1]] as $bad) {
            postJson('/api/intercompany-transactions', icPayload($world, ['source_branch_id' => $bad]))->assertStatus(422);
            postJson('/api/intercompany-transactions', icPayload($world, ['source_company_id' => $bad, 'target_company_id' => $world['a']->id]))->assertStatus(422);
        }
    });

    it('menolak hapus perusahaan, cabang, dan akun yang dirujuk transaksi antar perusahaan (422 in-use)', function () {
        $world = icWorld();
        icTransaction($world, 'draft', [
            'source_branch_id' => $world['branchA']->id,
            'target_branch_id' => $world['branchB']->id,
            'source_counterpart_account_id' => $world['cashA']->id,
            'target_counterpart_account_id' => $world['cashB']->id,
        ]);
        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'company', 'company.delete', 'branch', 'branch.delete', 'account', 'account.delete', 'view_all_companies']));

        deleteJson("/api/branches/{$world['branchA']->id}")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.in_use');
        deleteJson("/api/accounts/{$world['cashA']->id}")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.in_use');

        icTransaction($world, 'draft', ['target_company_id' => $world['c']->id]);
        deleteJson("/api/companies/{$world['c']->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.in_use');

        expect(Branch::query()->whereKey($world['branchA']->id)->exists())->toBeTrue()
            ->and(Account::query()->whereKey($world['cashA']->id)->exists())->toBeTrue();
        expect(IntercompanyTransaction::referencesMaster('company', $world['a']->id))->toBeTrue()
            ->and(IntercompanyTransaction::referencesMaster('company', 987654))->toBeFalse();
    });
});

describe('ApprovalFlow, 5 registri, dan SoD', function () {
    it('terdaftar di kelima registri polimorfik', function () {
        $world = icWorld();
        $tx = icTransaction($world, 'draft', ['source_branch_id' => $world['branchA']->id]);

        // 1. BranchResolverRegistry
        expect(app(BranchResolverRegistry::class)->isRegistered(IntercompanyTransaction::class))->toBeTrue()
            ->and(app(BranchResolverRegistry::class)->resolve($tx))->toBe($world['branchA']->id);

        // 2. DocumentNumberResolver
        expect(app(DocumentNumberResolver::class)->resolve(IntercompanyTransaction::class, $tx->id))->toBe($tx->transaction_number);

        // 3. EventServiceProvider
        $listeners = app('events')->getListeners(ApprovalRequestApproved::class);
        expect(collect($listeners)->isNotEmpty())->toBeTrue();
        expect(file_get_contents(app_path('Providers/EventServiceProvider.php')))->toContain('MirrorIntercompanyApprovalStatus::class');

        // 4. DispatchGenericNotification::targetUrlFor() memakai ULID
        $user = icUser($world['a']);
        $request = ApprovalRequest::factory()->create(['approvable_type' => IntercompanyTransaction::class, 'approvable_id' => $tx->id, 'submitted_by' => $user->id]);
        $listener = app(DispatchGenericNotification::class);
        $method = new ReflectionMethod($listener, 'targetUrlFor');
        $method->setAccessible(true);
        expect($method->invoke($listener, $request))->toBe('/accounting/intercompany/' . $tx->ulid);

        // 5. EntityApprovalHistoryController::$entityMap (ULID)
        Sanctum::actingAs(icUser($world['a'], ['pipeline']));
        getJson('/api/entity-states/intercompany_transaction/' . $tx->ulid . '/approvals')->assertOk();
    });

    it('SoD: forbidsSelfApprovalUserIds berisi submitted_by dan created_by tanpa duplikat dan null', function () {
        $tx = new IntercompanyTransaction(['created_by' => 7, 'submitted_by' => 7]);
        expect($tx->forbidsSelfApprovalUserIds())->toBe([7]);

        $tx = new IntercompanyTransaction(['created_by' => 7, 'submitted_by' => 9]);
        expect($tx->forbidsSelfApprovalUserIds())->toEqualCanonicalizing([7, 9]);

        expect((new IntercompanyTransaction)->forbidsSelfApprovalUserIds())->toBe([]);
    });

    it('alur approval: submit membuat request, approve final -> approved, reject -> draft', function () {
        $world = icWorld();
        $creator = icUser($world['a']);
        $approver = icUser($world['b'], ['intercompany_transaction', 'intercompany_transaction.approve']);

        $flow = ApprovalFlow::factory()->create(['approvable_type' => IntercompanyTransaction::class, 'is_active' => true]);
        ApprovalFlowStep::factory()->create(['approval_flow_id' => $flow->id, 'step_order' => 1, 'approver_type' => 'user', 'approver_user_id' => $approver->id]);

        Sanctum::actingAs($creator);
        $ulid = postJson('/api/intercompany-transactions', icPayload($world))->assertCreated()->json('data.ulid');
        postJson("/api/intercompany-transactions/{$ulid}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');

        $tx = IntercompanyTransaction::query()->where('ulid', $ulid)->firstOrFail();
        $request = ApprovalRequest::query()->where('approvable_type', IntercompanyTransaction::class)->where('approvable_id', $tx->id)->firstOrFail();
        expect($request->branch_id)->toBeNull();

        // Pembuat tidak boleh menyetujui lewat inbox/aksi langsung selagi alur aktif.
        postJson("/api/intercompany-transactions/{$ulid}/approve")->assertStatus(403);

        Sanctum::actingAs($approver);
        postJson("/api/intercompany-transactions/{$ulid}/approve")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.approval_flow_active');
        postJson("/api/my-approvals/{$request->id}/approve", ['comments' => 'OK'])->assertOk();

        $tx->refresh();
        expect($tx->status)->toBe('approved')->and($tx->approved_by)->toBe($approver->id)->and($tx->approved_at)->not->toBeNull();
    });

    it('listener mirror: reject mengembalikan ke draft, persetujuan perantara tidak mengubah, dokumen cancelled tidak dibangkitkan', function () {
        $world = icWorld();
        $submitter = icUser($world['a']);
        $approver = icUser($world['b']);
        $listener = app(MirrorIntercompanyApprovalStatus::class);

        $makeRequest = function (IntercompanyTransaction $tx) use ($submitter): ApprovalRequest {
            return ApprovalRequest::factory()->create([
                'approvable_type' => IntercompanyTransaction::class,
                'approvable_id' => $tx->id,
                'submitted_by' => $submitter->id,
                'status' => 'pending',
            ]);
        };

        $rejected = icTransaction($world, 'pending_approval');
        $listener->handle(new ApprovalRequestRejected($makeRequest($rejected), $approver->id, 'Nilai tidak sesuai'));
        expect($rejected->fresh()->status)->toBe('draft');

        $intermediate = icTransaction($world, 'pending_approval');
        $listener->handle(new ApprovalRequestApproved($makeRequest($intermediate), $approver->id, false));
        expect($intermediate->fresh()->status)->toBe('pending_approval')->and($intermediate->fresh()->approved_by)->toBeNull();

        $cancelled = icTransaction($world, 'cancelled');
        $listener->handle(new ApprovalRequestApproved($makeRequest($cancelled), $approver->id, true));
        expect($cancelled->fresh()->status)->toBe('cancelled');
    });

    it('SoD inbox: pengaju/pembuat tidak melihat step, approver lain melihat', function () {
        $world = icWorld();
        $creator = icUser($world['a']);
        $other = icUser($world['b']);
        $tx = icTransaction($world, 'pending_approval', ['created_by' => $creator->id, 'submitted_by' => $creator->id]);

        $request = ApprovalRequest::factory()->create(['approvable_type' => IntercompanyTransaction::class, 'approvable_id' => $tx->id, 'status' => 'pending', 'current_step_order' => 1, 'submitted_by' => $creator->id]);

        foreach ([$creator, $other] as $user) {
            $flowStep = ApprovalFlowStep::factory()->create(['approver_type' => 'user', 'approver_user_id' => $user->id, 'step_order' => 1]);
            ApprovalRequestStep::factory()->create(['approval_request_id' => $request->id, 'approval_flow_step_id' => $flowStep->id, 'step_order' => 1, 'status' => 'pending']);
        }

        expect(ApprovalRequestStep::query()->pendingInboxForUser($creator->id)->count())->toBe(0)
            ->and(ApprovalRequestStep::query()->pendingInboxForUser($other->id)->count())->toBe(1);
    });

    it('SoD dibawa ke inbox lewat created_by walau submitted_by berbeda', function () {
        $world = icWorld();
        $creator = icUser($world['a']);
        $submitter = icUser($world['a']);
        $tx = icTransaction($world, 'pending_approval', ['created_by' => $creator->id, 'submitted_by' => $submitter->id]);
        $request = ApprovalRequest::factory()->create(['approvable_type' => IntercompanyTransaction::class, 'approvable_id' => $tx->id, 'status' => 'pending', 'current_step_order' => 1, 'submitted_by' => $submitter->id]);
        $flowStep = ApprovalFlowStep::factory()->create(['approver_type' => 'user', 'approver_user_id' => $creator->id, 'step_order' => 1]);
        ApprovalRequestStep::factory()->create(['approval_request_id' => $request->id, 'approval_flow_step_id' => $flowStep->id, 'step_order' => 1, 'status' => 'pending']);

        expect(ApprovalRequestStep::query()->pendingInboxForUser($creator->id)->count())->toBe(0);
    });

    it('persetujuan langsung tanpa flow tetap menegakkan SoD', function () {
        $world = icWorld();
        $creator = icUser($world['a'], [...IC_ALL_PERMISSIONS]);
        $approver = icUser($world['b'], ['intercompany_transaction', 'intercompany_transaction.approve']);

        Sanctum::actingAs($creator);
        $ulid = postJson('/api/intercompany-transactions', icPayload($world))->assertCreated()->json('data.ulid');

        postJson("/api/intercompany-transactions/{$ulid}/approve")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_pending_approval');
        postJson("/api/intercompany-transactions/{$ulid}/submit")->assertOk();
        postJson("/api/intercompany-transactions/{$ulid}/approve")->assertForbidden()->assertJsonPath('error_code', 'approval.self_approval_forbidden');
        expect(IntercompanyTransaction::query()->where('ulid', $ulid)->value('status'))->toBe('pending_approval');

        Sanctum::actingAs($approver);
        postJson("/api/intercompany-transactions/{$ulid}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        postJson("/api/intercompany-transactions/{$ulid}/post")->assertForbidden(); // approver tidak punya izin post
    });

    it('cancel membatalkan dokumen belum diposting dan menolak yang sudah diposting', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        $pending = icTransaction($world, 'pending_approval');
        postJson("/api/intercompany-transactions/{$pending->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $posted = icTransaction($world, 'posted');
        postJson("/api/intercompany-transactions/{$posted->ulid}/cancel")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_cancellable');
    });
});

describe('Posting jurnal cermin berpasangan', function () {
    it('hanya memposting dokumen approved (SoD persetujuan tidak dilewati)', function (string $status) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icTransaction($world, $status);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_approved');
        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(0);
    })->with(['draft', 'pending_approval', 'posted', 'cancelled']);

    it('sale: Entitas A Dr 11900 / Cr 41950, Entitas B Dr 51950 / Cr 21900, seimbang dan ber-company_id', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icApproved($world, ['source_branch_id' => $world['branchA']->id, 'target_branch_id' => $world['branchB']->id]);

        $response = postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $tx->refresh();

        $source = JournalEntry::query()->with('lines.account')->findOrFail($tx->source_journal_entry_id);
        $target = JournalEntry::query()->with('lines.account')->findOrFail($tx->target_journal_entry_id);

        expect($source->company_id)->toBe($world['a']->id)
            ->and($target->company_id)->toBe($world['b']->id)
            ->and($source->status)->toBe('posted')
            ->and($source->source_type)->toBe(IntercompanyTransaction::class)
            ->and($tx->posted_by)->not->toBeNull()
            ->and($tx->posted_at)->not->toBeNull()
            ->and($response->json('data.source_journal_entry_id'))->toBe($source->id);

        $sourceLines = $source->lines->mapWithKeys(fn ($line): array => [$line->account->code => [(string) $line->debit, (string) $line->credit]]);
        $targetLines = $target->lines->mapWithKeys(fn ($line): array => [$line->account->code => [(string) $line->debit, (string) $line->credit]]);

        expect($sourceLines->all())->toBe(['11900' => ['1500000.00', '0.00'], '41950' => ['0.00', '1500000.00']])
            ->and($targetLines->all())->toBe(['51950' => ['1500000.00', '0.00'], '21900' => ['0.00', '1500000.00']])
            ->and(icJournalTotals($source->id))->toBe(['debit' => '1500000.00', 'credit' => '1500000.00'])
            ->and(icJournalTotals($target->id))->toBe(['debit' => '1500000.00', 'credit' => '1500000.00']);
    });

    it('recharge memakai override akun lawan yang valid pada kedua sisi', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $revenue = icAccount($world['coa'], '41960', 'revenue', 'credit', 'Pendapatan Jasa Manajemen');
        $expense = icAccount($world['coa'], '51960', 'expense', 'debit', 'Beban Jasa Manajemen');
        $tx = icApproved($world, ['transaction_type' => 'recharge', 'source_counterpart_account_id' => $revenue->id, 'target_counterpart_account_id' => $expense->id]);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk();
        $tx->refresh();

        expect(JournalEntry::query()->with('lines.account')->find($tx->source_journal_entry_id)->lines->pluck('account.code')->sort()->values()->all())->toBe(['11900', '41960'])
            ->and(JournalEntry::query()->with('lines.account')->find($tx->target_journal_entry_id)->lines->pluck('account.code')->sort()->values()->all())->toBe(['21900', '51960']);
    });

    it('loan/transfer memakai akun lawan: A Dr 11900 / Cr kas A, B Dr kas B / Cr 21900', function (string $type) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icApproved($world, ['transaction_type' => $type, 'source_counterpart_account_id' => $world['cashA']->id, 'target_counterpart_account_id' => $world['cashB']->id]);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk();
        $tx->refresh();

        $source = JournalEntry::query()->with('lines.account')->find($tx->source_journal_entry_id);
        $target = JournalEntry::query()->with('lines.account')->find($tx->target_journal_entry_id);

        expect($source->lines->firstWhere('account.code', '11900')->debit)->toBe('1500000.00')
            ->and($source->lines->firstWhere('account.code', '11110')->credit)->toBe('1500000.00')
            ->and($target->lines->firstWhere('account.code', '11120')->debit)->toBe('1500000.00')
            ->and($target->lines->firstWhere('account.code', '21900')->credit)->toBe('1500000.00');
    })->with(['loan', 'transfer']);

    it('menolak akun lawan nonaktif, induk, atau dari COA lain tanpa jurnal sebagian', function (string $problem) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $bad = icAccount($world['coa'], '11130', 'asset', 'debit', 'Kas Bermasalah');

        match ($problem) {
            'inactive' => $bad->update(['is_active' => false]),
            'parent' => Account::query()->create(['coa_version_id' => $world['coa']->id, 'parent_id' => $bad->id, 'code' => '11131', 'name' => 'Anak', 'type' => 'asset', 'normal_balance' => 'debit', 'level' => 4, 'is_active' => true]),
            'foreign_coa' => $bad->update(['coa_version_id' => CoaVersion::factory()->create(['status' => 'archived'])->id]),
        };

        $tx = icApproved($world, ['transaction_type' => 'loan', 'source_counterpart_account_id' => $bad->id, 'target_counterpart_account_id' => $world['cashB']->id]);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.counterpart_account_invalid');
        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(0)
            ->and($tx->fresh()->status)->toBe('approved');
    })->with(['inactive', 'parent', 'foreign_coa']);

    it('fail-closed bila setting GL intercompany belum diatur, tanpa jurnal sebagian', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        Setting::query()->where('key', 'intercompany_payable_account_id')->update(['value' => '999999']);
        $tx = icApproved($world);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertStatus(422)->assertJsonPath('error_code', 'accounting.gl_setting_not_configured');
        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(0)
            ->and($tx->fresh()->status)->toBe('approved');
    });

    it('mengonversi nominal ke mata uang fungsional tiap entitas sehingga kedua jurnal seimbang', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $world['b']->update(['base_currency_id' => $world['usd']->id]);
        ExchangeRate::factory()->create([
            'company_id' => null,
            'from_currency' => 'USD',
            'to_currency' => 'IDR',
            'rate' => '16000.000000',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
        ]);
        $tx = icApproved($world, ['currency_id' => $world['usd']->id, 'amount' => '1000.00']);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk();
        $tx->refresh();

        // A (IDR) = 1000 USD x 16000; B (USD) = 1:1.
        expect(icJournalTotals($tx->source_journal_entry_id))->toBe(['debit' => '16000000.00', 'credit' => '16000000.00'])
            ->and(icJournalTotals($tx->target_journal_entry_id))->toBe(['debit' => '1000.00', 'credit' => '1000.00'])
            ->and($tx->exchange_rate)->toBe('16000.000000');
    });

    it('periode tertutup di salah satu entitas menggagalkan KEDUA jurnal secara atomik', function (string $closedCompany) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        icCloseMonth($world, $world[$closedCompany]);
        $tx = icApproved($world);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertStatus(422);

        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(0)
            ->and($tx->fresh()->status)->toBe('approved')
            ->and($tx->fresh()->source_journal_entry_id)->toBeNull()
            ->and($tx->fresh()->target_journal_entry_id)->toBeNull();
    })->with(['a', 'b']);

    it('penutupan periode perusahaan ketiga tidak menghalangi posting', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        icCloseMonth($world, $world['c']);
        $tx = icApproved($world);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk();
    });

    it('menolak posting ganda (idempoten): kedua jurnal hanya terbit sekali', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icApproved($world);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk();
        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertStatus(422);

        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(2);
    });

    it('rollback seluruh transaksi bila jurnal kedua gagal (nol jurnal sebagian)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        // Cabang target dipindah ke perusahaan lain setelah dokumen dibuat: jurnal target harus gagal, jurnal sumber ikut batal.
        $tx = icApproved($world, ['source_branch_id' => $world['branchA']->id, 'target_branch_id' => $world['branchB']->id]);
        $world['branchB']->update(['company_id' => $world['c']->id]);

        expect(fn () => app(PostIntercompanyTransactionAction::class)->execute($tx))->toThrow(Exception::class);

        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(0)
            ->and($tx->fresh()->status)->toBe('approved');
    });
});

describe('Pembalikan berpasangan', function () {
    it('membalik kedua jurnal sehingga saldo kedua entitas nol dan mencatat metadata', function () {
        $world = icWorld();
        $actor = icUser($world['a']);
        Sanctum::actingAs($actor);
        $tx = icPosted($world);

        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'Salah entitas'])
            ->assertOk()
            ->assertJsonPath('data.status', 'reversed');
        $tx->refresh();

        expect($tx->source_reversal_journal_entry_id)->not->toBeNull()
            ->and($tx->target_reversal_journal_entry_id)->not->toBeNull()
            ->and($tx->reversed_by)->toBe($actor->id)
            ->and($tx->reversed_at)->not->toBeNull()
            ->and($tx->reversal_reason)->toBe('Salah entitas');

        foreach ([[$tx->source_journal_entry_id, $tx->source_reversal_journal_entry_id, $world['a']->id], [$tx->target_journal_entry_id, $tx->target_reversal_journal_entry_id, $world['b']->id]] as [$original, $reversal, $companyId]) {
            $reversalEntry = JournalEntry::query()->findOrFail($reversal);
            expect($reversalEntry->company_id)->toBe($companyId)
                ->and($reversalEntry->entry_date->toDateString())->toBe('2026-06-20');

            $net = JournalEntry::query()->with('lines')->whereIn('id', [$original, $reversal])->get()
                ->flatMap->lines
                ->reduce(fn (string $carry, $line): string => bcadd($carry, bcsub((string) $line->debit, (string) $line->credit, 2), 2), '0.00');
            expect($net)->toBe('0.00');
        }
    });

    it('hanya membalik dokumen posted dan menolak tanggal sebelum transaksi', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        $approved = icApproved($world);
        postJson("/api/intercompany-transactions/{$approved->ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_posted');

        $tx = icPosted($world);
        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-14', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error_code', 'intercompany.reversal_date_before_transaction');
        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-20'])->assertStatus(422)->assertJsonValidationErrors('reason');

        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'x'])->assertOk();
        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'x'])->assertStatus(422);
    });

    it('periode tertutup pada tanggal pembalik di salah satu entitas membatalkan kedua pembalikan', function (string $closedCompany) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icPosted($world);
        icCloseMonth($world, $world[$closedCompany], 7);

        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-07-10', 'reason' => 'Koreksi'])->assertStatus(422);

        expect($tx->fresh()->status)->toBe('posted')
            ->and($tx->fresh()->source_reversal_journal_entry_id)->toBeNull()
            ->and(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(2);
    })->with(['a', 'b']);
});

describe('Rekonsiliasi', function () {
    it('matched untuk pasangan yang sama saldo dan memberi total', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        icPosted($world);

        $response = getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30')->assertOk();

        expect($response->json('data.pairs'))->toHaveCount(1)
            ->and($response->json('data.pairs.0.status'))->toBe('matched')
            ->and($response->json('data.pairs.0.receivable_payable.receivable_balance'))->toBe('1500000.00')
            ->and($response->json('data.pairs.0.receivable_payable.payable_balance'))->toBe('1500000.00')
            ->and($response->json('data.pairs.0.revenue_expense.variance'))->toBe('0.00')
            ->and($response->json('data.totals.mismatch_count'))->toBe(0)
            ->and($response->json('data.pairs.0.source_company.id'))->toBe($world['a']->id);
    });

    it('mismatch dengan selisih bila satu sisi tidak seimbang (mis. jurnal sisi target diubah)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icPosted($world);

        $target = JournalEntry::query()->with('lines.account')->findOrFail($tx->target_journal_entry_id);
        $target->lines->firstWhere('account.code', '21900')->update(['credit' => '1400000.00']);

        $response = getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30')->assertOk();

        expect($response->json('data.pairs.0.status'))->toBe('mismatch')
            ->and($response->json('data.pairs.0.receivable_payable.status'))->toBe('mismatch')
            ->and($response->json('data.pairs.0.receivable_payable.variance'))->toBe('100000.00')
            ->and($response->json('data.pairs.0.revenue_expense.status'))->toBe('matched')
            ->and($response->json('data.totals.mismatch_count'))->toBe(1);
    });

    it('rentang tanggal menyaring dan dokumen yang sudah dibalik bernilai nol (matched)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icPosted($world);
        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'Koreksi'])->assertOk();

        $reversed = getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30')->assertOk();
        expect($reversed->json('data.pairs.0.receivable_payable.receivable_balance'))->toBe('0.00')
            ->and($reversed->json('data.pairs.0.status'))->toBe('matched');

        expect(getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-01')->json('data.pairs'))->toBe([]);
        expect(getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30&date_from=2026-07-01')->assertStatus(422));
    });

    it('hanya memuat pasangan yang melibatkan perusahaan aktif pengguna terbatas', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        icPosted($world);
        $bc = icApproved($world, ['source_company_id' => $world['b']->id, 'target_company_id' => $world['c']->id]);
        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'view_all_companies']));
        postJson("/api/intercompany-transactions/{$bc->ulid}/post")->assertOk();

        expect(getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30')->json('data.pairs'))->toHaveCount(2);

        Sanctum::actingAs(icUser($world['a']));
        $pairs = getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30')->assertOk()->json('data.pairs');
        expect($pairs)->toHaveCount(1)->and($pairs[0]['source_company']['id'])->toBe($world['a']->id);

        Sanctum::actingAs(icUser($world['c']));
        expect(getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30')->json('data.pairs.0.target_company.id'))->toBe($world['c']->id);
    });
});

describe('Aturan eliminasi', function () {
    it('CRUD via ULID', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'view_all_companies']));

        $ulid = postJson('/api/intercompany-elimination-rules', eliminationPayload())->assertCreated()->assertJsonPath('data.is_active', true)->json('data.ulid');
        getJson("/api/intercompany-elimination-rules/{$ulid}")->assertOk()->assertJsonPath('data.source_account_code', '11900');
        putJson("/api/intercompany-elimination-rules/{$ulid}", ['is_active' => false, 'notes' => 'Nonaktif'])->assertOk()->assertJsonPath('data.is_active', false);
        getJson('/api/intercompany-elimination-rules?rule_type=receivable_payable&search=11900')->assertOk()->assertJsonCount(1, 'data');
        deleteJson("/api/intercompany-elimination-rules/{$ulid}")->assertNoContent();
    });

    it('menolak duplikat kunci komposit (create dan update) dengan 422', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'view_all_companies']));

        postJson('/api/intercompany-elimination-rules', eliminationPayload())->assertCreated();
        postJson('/api/intercompany-elimination-rules', eliminationPayload(['name' => 'Duplikat']))
            ->assertStatus(422)->assertJsonPath('error_code', 'intercompany.elimination_rule_duplicate');

        // Tipe aturan berbeda dengan akun sama diperbolehkan.
        $other = postJson('/api/intercompany-elimination-rules', eliminationPayload(['rule_type' => 'revenue_expense']))->assertCreated()->json('data.ulid');
        putJson("/api/intercompany-elimination-rules/{$other}", ['rule_type' => 'receivable_payable'])
            ->assertStatus(422)->assertJsonPath('error_code', 'intercompany.elimination_rule_duplicate');
    });

    it('menolak tipe aturan tidak valid dan kode akun berformat salah', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'view_all_companies']));

        postJson('/api/intercompany-elimination-rules', eliminationPayload(['rule_type' => 'lainnya']))->assertStatus(422)->assertJsonValidationErrors('rule_type');
        postJson('/api/intercompany-elimination-rules', eliminationPayload(['source_account_code' => '11 900;']))->assertStatus(422)->assertJsonValidationErrors('source_account_code');
        postJson('/api/intercompany-elimination-rules', eliminationPayload(['rule_type' => ['x']]))->assertStatus(422)->assertJsonValidationErrors('rule_type');
    });

    it('menolak pengguna tanpa izin edit/delete', function () {
        $world = icWorld();
        $rule = IntercompanyEliminationRule::query()->create(eliminationPayload());
        Sanctum::actingAs(icUser($world['a'], ['intercompany_transaction']));

        getJson('/api/intercompany-elimination-rules')->assertOk();
        postJson('/api/intercompany-elimination-rules', eliminationPayload(['source_account_code' => '1']))->assertForbidden();
        putJson("/api/intercompany-elimination-rules/{$rule->ulid}", ['name' => 'x'])->assertForbidden();
        deleteJson("/api/intercompany-elimination-rules/{$rule->ulid}")->assertForbidden();
    });
});

describe('Perbaikan review PR #1144', function () {
    it('memposting transaksi bertanggal tahun fiskal sebelumnya setelah rollover versi COA (tanpa line_account_outside_coa)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        $previousYear = FiscalYear::factory()->create(['name' => 'FY-2025-ic', 'start_date' => '2025-01-01', 'end_date' => '2025-12-31', 'status' => 'open']);
        $previousCoa = CoaVersion::factory()->create(['fiscal_year_id' => $previousYear->id, 'status' => 'active']);
        icAccount($previousCoa, '11900', 'asset', 'debit', 'Piutang Antar Perusahaan');
        icAccount($previousCoa, '21900', 'liability', 'credit', 'Utang Antar Perusahaan');
        icAccount($previousCoa, '41950', 'revenue', 'credit', 'Pendapatan Antar Perusahaan');
        icAccount($previousCoa, '51950', 'expense', 'debit', 'Beban Antar Perusahaan');

        $tx = icApproved($world, ['transaction_date' => '2025-06-15']);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertOk()->assertJsonPath('data.status', 'posted');
        $tx->refresh();

        $source = JournalEntry::query()->with('lines.account')->findOrFail($tx->source_journal_entry_id);
        expect($source->lines->pluck('account.coa_version_id')->unique()->all())->toBe([$previousCoa->id]);
    });

    it('menolak akun lawan yang sama dengan akun kontrol antar perusahaan (self-offsetting)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icApproved($world, ['transaction_type' => 'recharge', 'source_counterpart_account_id' => $world['receivable']->id, 'target_counterpart_account_id' => $world['expense']->id]);

        postJson("/api/intercompany-transactions/{$tx->ulid}/post")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.counterpart_account_is_control');
        expect(JournalEntry::query()->where('source_type', IntercompanyTransaction::class)->count())->toBe(0);
    });

    it('menolak id perusahaan cacat yang dipasangkan dengan perusahaan asing dengan 403 (tanpa oracle exists)', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, ['source_company_id' => [1], 'target_company_id' => $world['c']->id]))
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('menolak payload perusahaan asing + cabang cacat dengan 403, bukan oracle 422', function (mixed $badBranch) {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-transactions', icPayload($world, [
            'source_company_id' => $world['b']->id,
            'target_company_id' => $world['c']->id,
            'source_branch_id' => $badBranch,
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $own = icTransaction($world);
        putJson("/api/intercompany-transactions/{$own->ulid}", ['source_company_id' => $world['b']->id, 'target_company_id' => $world['c']->id, 'target_branch_id' => $badBranch])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    })->with(['x', ['1'], true, '1e3']);

    it('mengevaluasi tiap field cabang secara mandiri: cabang cacat di satu sisi tidak melewatkan cabang terlarang di sisi lain', function () {
        $world = icWorld();
        $otherBranchA = Branch::factory()->create(['company_id' => $world['a']->id]);
        Sanctum::actingAs(icUser($world['a'], IC_ALL_PERMISSIONS, $world['branchA']));

        postJson('/api/intercompany-transactions', icPayload($world, ['source_branch_id' => 'x', 'target_branch_id' => 'y']))->assertStatus(422);

        $own = icTransaction($world, 'draft', ['source_branch_id' => $world['branchA']->id]);
        putJson("/api/intercompany-transactions/{$own->ulid}", ['target_branch_id' => 'x', 'source_branch_id' => $otherBranchA->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('pengguna terbatas Cabang 1 tidak dapat melihat atau memproses transaksi Cabang 2 perusahaan yang sama', function () {
        $world = icWorld();
        $branchA2 = Branch::factory()->create(['company_id' => $world['a']->id]);
        $foreignBranchTx = icTransaction($world, 'draft', ['source_branch_id' => $branchA2->id]);
        $ownBranchTx = icTransaction($world, 'draft', ['source_branch_id' => $world['branchA']->id]);
        $companyLevelTx = icTransaction($world);
        Sanctum::actingAs(icUser($world['a'], IC_ALL_PERMISSIONS, $world['branchA']));

        $ulid = $foreignBranchTx->ulid;
        getJson("/api/intercompany-transactions/{$ulid}")->assertNotFound();
        putJson("/api/intercompany-transactions/{$ulid}", ['amount' => '1.00'])->assertNotFound();
        deleteJson("/api/intercompany-transactions/{$ulid}")->assertNotFound();
        foreach (['submit', 'approve', 'post', 'cancel'] as $action) {
            postJson("/api/intercompany-transactions/{$ulid}/{$action}")->assertNotFound();
        }
        postJson("/api/intercompany-transactions/{$ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'x'])->assertNotFound();

        $ids = collect(getJson('/api/intercompany-transactions')->assertOk()->json('data'))->pluck('id')->all();
        expect($ids)->toContain($ownBranchTx->id)->toContain($companyLevelTx->id)->not->toContain($foreignBranchTx->id);
        getJson("/api/intercompany-transactions/{$ownBranchTx->ulid}")->assertOk();
        expect($foreignBranchTx->fresh()->status)->toBe('draft')->and((string) $foreignBranchTx->fresh()->amount)->toBe('1500000.00');
    });

    it('destroy memeriksa ulang status draft di bawah kunci baris', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icTransaction($world);
        // Status berubah antara pemuatan route-model dan penghapusan: DB sudah non-draft.
        IntercompanyTransaction::query()->whereKey($tx->id)->update(['status' => 'pending_approval']);

        deleteJson("/api/intercompany-transactions/{$tx->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.not_draft');
        expect(IntercompanyTransaction::query()->whereKey($tx->id)->exists())->toBeTrue();
    });

    it('rekonsiliasi dengan date_from tanpa as_of_date sukses 200', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        getJson('/api/intercompany-transactions/reconciliation?date_from=' . now()->subDays(30)->toDateString())->assertOk();
        getJson('/api/intercompany-transactions/reconciliation?date_from=' . now()->addDays(2)->toDateString())->assertStatus(422)->assertJsonValidationErrors('date_from');
    });

    it('rekonsiliasi tidak menjadi oracle keberadaan perusahaan bagi pengguna terbatas', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));

        getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30&source_company_id=987654')->assertOk()->assertJsonPath('data.pairs', []);

        Sanctum::actingAs(icUser($world['a'], [...IC_ALL_PERMISSIONS, 'view_all_companies']));
        getJson('/api/intercompany-transactions/reconciliation?as_of_date=2026-06-30&source_company_id=987654')->assertStatus(422);
    });

    it('rekonsiliasi memuat transaksi diposting sebelum date_from yang dibalik dalam rentang periode', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icPosted($world);
        postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-07-10', 'reason' => 'Koreksi'])->assertOk();

        $pairs = getJson('/api/intercompany-transactions/reconciliation?date_from=2026-07-01&as_of_date=2026-07-31')->assertOk()->json('data.pairs');

        expect($pairs)->toHaveCount(1)
            ->and($pairs[0]['receivable_payable']['receivable_balance'])->toBe('-1500000.00')
            ->and($pairs[0]['receivable_payable']['payable_balance'])->toBe('-1500000.00')
            ->and($pairs[0]['status'])->toBe('matched');

        // Rentang yang tidak memuat jurnal apa pun tidak membentuk pasangan.
        expect(getJson('/api/intercompany-transactions/reconciliation?date_from=2026-08-01&as_of_date=2026-08-31')->json('data.pairs'))->toBe([]);
    });

    it('menolak approve langsung bila ApprovalFlow berlaku dibuat setelah submit', function () {
        $world = icWorld();
        $submitter = icUser($world['a']);
        Sanctum::actingAs($submitter);
        $tx = icTransaction($world, 'pending_approval', ['submitted_by' => $submitter->id, 'created_by' => $submitter->id]);
        $flow = ApprovalFlow::factory()->create(['approvable_type' => IntercompanyTransaction::class, 'is_active' => true]);
        ApprovalFlowStep::factory()->create(['approval_flow_id' => $flow->id]);

        Sanctum::actingAs(icUser($world['a']));
        postJson("/api/intercompany-transactions/{$tx->ulid}/approve")->assertStatus(422)->assertJsonPath('error_code', 'intercompany.approval_flow_active');
    });

    it('menolak ubah/hapus aturan eliminasi global tanpa view_all_companies (403 company.scope_forbidden)', function () {
        $world = icWorld();
        $rule = IntercompanyEliminationRule::query()->create(eliminationPayload());
        Sanctum::actingAs(icUser($world['a']));

        postJson('/api/intercompany-elimination-rules', eliminationPayload(['source_account_code' => '1']))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/intercompany-elimination-rules/{$rule->ulid}", ['name' => 'x'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/intercompany-elimination-rules/{$rule->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect(IntercompanyEliminationRule::query()->whereKey($rule->id)->value('name'))->toBe($rule->name);
        getJson('/api/intercompany-elimination-rules')->assertOk();
    });

    it('menyertakan jurnal pembalik pada resource setelah reverse', function () {
        $world = icWorld();
        Sanctum::actingAs(icUser($world['a']));
        $tx = icPosted($world);

        $response = postJson("/api/intercompany-transactions/{$tx->ulid}/reverse", ['reversal_date' => '2026-06-20', 'reason' => 'Koreksi'])->assertOk();

        expect($response->json('data.source_reversal_journal_entry.id'))->toBe($tx->fresh()->source_reversal_journal_entry_id)
            ->and($response->json('data.target_reversal_journal_entry.id'))->toBe($tx->fresh()->target_reversal_journal_entry_id);
    });
});

it('memiliki permission baru yang dipakai route di tabel permissions', function () {
    foreach (IC_ALL_PERMISSIONS as $name) {
        expect(Permission::query()->where('name', $name)->exists())->toBeTrue("permission {$name} tidak ada");
    }
});

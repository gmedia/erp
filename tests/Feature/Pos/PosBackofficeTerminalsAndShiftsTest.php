<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('pos');

/**
 * Pengguna back-office POS dengan employment pada cabang (syarat scope perusahaan/cabang).
 *
 * @param  list<string>  $permissions
 */
function posBackofficeUser(Branch $branch, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'department_id' => null,
        'position_id' => null,
    ]);

    return $user->fresh();
}

function posBackofficeAccount(CoaVersion $coa, string $code, string $type, string $normalBalance, ?int $parentId = null): Account
{
    return Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => 'Akun ' . $code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'parent_id' => $parentId,
        'is_active' => true,
    ]);
}

/**
 * Dunia POS back-office: perusahaan/cabang/gudang, CoA aktif, akun laci + selisih, terminal,
 * serta pengguna admin (semua cabang), supervisor, kasir, dan user terikat satu cabang.
 *
 * @return array<string, mixed>
 */
function posBackofficeWorld(): array
{
    $year = (int) now()->year;

    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $branchTwo = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
    ]);
    $warehouseTwo = Warehouse::factory()->create([
        'branch_id' => $branchTwo->id,
        'company_id' => $company->id,
    ]);

    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => $year . '-01-01',
        'end_date' => $year . '-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $accounts = [
        '11140' => posBackofficeAccount($coa, '11140', 'asset', 'debit'),
        '11120' => posBackofficeAccount($coa, '11120', 'asset', 'debit'),
        '52220' => posBackofficeAccount($coa, '52220', 'expense', 'debit'),
        '41850' => posBackofficeAccount($coa, '41850', 'revenue', 'credit'),
    ];

    Setting::query()->updateOrCreate(
        ['key' => 'pos_cash_shortage_account_id'],
        ['group' => 'accounting', 'value' => (string) $accounts['52220']->id, 'type' => 'string'],
    );
    Setting::query()->updateOrCreate(
        ['key' => 'pos_cash_overage_account_id'],
        ['group' => 'accounting', 'value' => (string) $accounts['41850']->id, 'type' => 'string'],
    );

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $accounts['11140']->id,
    ]);

    $terminalTwo = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branchTwo->id,
        'warehouse_id' => $warehouseTwo->id,
        'code' => 'KSR-02',
        'name' => 'Kasir Cabang Dua',
        'cash_drawer_account_id' => $accounts['11140']->id,
    ]);

    $admin = posBackofficeUser($branch, [
        'view_all_branches',
        'pos.terminal.view',
        'pos.terminal.manage',
        'pos.shift.view',
        'pos.shift.approve_variance',
    ]);
    $branchUser = posBackofficeUser($branch, [
        'pos.terminal.view',
        'pos.terminal.manage',
        'pos.shift.view',
    ]);
    $supervisor = posBackofficeUser($branch, [
        'pos.shift.view',
        'pos.shift.approve_variance',
    ]);
    $cashier = posBackofficeUser($branch, ['pos.operate']);

    return [
        'company' => $company,
        'branch' => $branch,
        'branchTwo' => $branchTwo,
        'warehouse' => $warehouse,
        'warehouseTwo' => $warehouseTwo,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'terminal' => $terminal,
        'terminalTwo' => $terminalTwo,
        'admin' => $admin,
        'branchUser' => $branchUser,
        'supervisor' => $supervisor,
        'cashier' => $cashier,
    ];
}

/**
 * Perusahaan lain untuk uji isolasi lintas tenant.
 *
 * @return array<string, mixed>
 */
function posBackofficeForeignWorld(array $world): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
    ]);
    $customer = Customer::factory()->create(['company_id' => $company->id]);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Perusahaan Lain',
        'cash_drawer_account_id' => $world['accounts']['11140']->id,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-FOREIGN-0001',
        'cashier_user_id' => $world['cashier']->id,
        'opened_at' => now()->subHour(),
        'opening_cash_amount' => '0.00',
        'expected_cash_amount' => '0.00',
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-foreign-0001',
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'customer' => $customer,
        'terminal' => $terminal,
        'shift' => $shift,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function posBackofficeShift(array $world, array $overrides = []): PosShift
{
    return PosShift::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_terminal_id' => $world['terminal']->id,
        'shift_number' => 'SFT-' . strtoupper(bin2hex(random_bytes(4))),
        'cashier_user_id' => $world['cashier']->id,
        'opened_at' => now()->subHour(),
        'opening_cash_amount' => '100000.00',
        'expected_cash_amount' => '100000.00',
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-' . bin2hex(random_bytes(8)),
        ...$overrides,
    ]);
}

/**
 * @return list<array{0: string, 1: string, 2: string}>
 */
function posBackofficeJournalLines(?JournalEntry $entry): array
{
    if ($entry === null) {
        return [];
    }

    $rows = $entry->lines()->with('account')->get()
        ->map(fn ($line): array => [
            (string) $line->account->code,
            bcadd((string) $line->debit, '0', 2),
            bcadd((string) $line->credit, '0', 2),
        ])
        ->all();

    usort($rows, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

    return $rows;
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function posBackofficeTerminalPayload(array $world, array $overrides = []): array
{
    return [
        'code' => 'KSR-NEW',
        'name' => 'Kasir Baru',
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'cash_drawer_account_id' => $world['accounts']['11140']->id,
        'require_payment_proof' => false,
        'rounding_step' => 0,
        'is_active' => true,
        ...$overrides,
    ];
}

describe('terminal master', function () {
    test('lists terminals scoped to the active company with search, status, and branch filters', function () {
        $world = posBackofficeWorld();
        $foreign = posBackofficeForeignWorld($world);

        Sanctum::actingAs($world['admin']);

        $response = getJson('/api/pos/terminals')->assertOk()->json();

        expect(collect($response['data'])->pluck('code')->all())->toBe(['KSR-01', 'KSR-02'])
            ->and(collect($response['data'])->pluck('ulid')->all())->not->toContain($foreign['terminal']->ulid);

        $search = getJson('/api/pos/terminals?search=KSR-02')->assertOk()->json('data');
        expect($search)->toHaveCount(1)
            ->and($search[0]['code'])->toBe('KSR-02');

        $world['terminalTwo']->forceFill(['is_active' => false])->save();
        $inactive = getJson('/api/pos/terminals?is_active=0')->assertOk()->json('data');
        expect(collect($inactive)->pluck('code')->all())->toBe(['KSR-02']);

        $branchFiltered = getJson('/api/pos/terminals?branch_id=' . $world['branch']->id)->assertOk()->json('data');
        expect(collect($branchFiltered)->pluck('code')->all())->toBe(['KSR-01']);
    });

    test('creates a terminal with ULID, unique code per company, and a postable leaf cash account', function () {
        $world = posBackofficeWorld();
        Sanctum::actingAs($world['admin']);

        $created = postJson('/api/pos/terminals', posBackofficeTerminalPayload($world))
            ->assertCreated()
            ->json('data');

        expect($created['ulid'])->toHaveLength(26)
            ->and($created['code'])->toBe('KSR-NEW')
            ->and($created['device_bound'])->toBeFalse()
            ->and($created['is_active'])->toBeTrue();

        postJson('/api/pos/terminals', posBackofficeTerminalPayload($world))
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $parent = posBackofficeAccount($world['coa'], '19999', 'asset', 'debit');
        posBackofficeAccount($world['coa'], '19998', 'asset', 'debit', $parent->id);

        postJson('/api/pos/terminals', posBackofficeTerminalPayload($world, [
            'code' => 'KSR-LEAF',
            'cash_drawer_account_id' => $parent->id,
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('cash_drawer_account_id');
    });

    test('updates a terminal, rejects cross-company foreign keys with 422, and hides foreign ULIDs with 404', function () {
        $world = posBackofficeWorld();
        $foreign = posBackofficeForeignWorld($world);
        Sanctum::actingAs($world['admin']);

        putJson('/api/pos/terminals/' . $world['terminal']->ulid, [
            'name' => 'Kasir Depan Diperbarui',
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Kasir Depan Diperbarui')
            ->assertJsonPath('data.is_active', false);

        putJson('/api/pos/terminals/' . $world['terminal']->ulid, [
            'default_walkin_customer_id' => $foreign['customer']->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('default_walkin_customer_id');

        putJson('/api/pos/terminals/' . $foreign['terminal']->ulid, [
            'name' => 'Tidak Boleh',
        ])->assertNotFound();

        deleteJson('/api/pos/terminals/' . $foreign['terminal']->ulid)->assertNotFound();
    });

    test('hides terminals from another branch and rejects branch filters outside the user scope', function () {
        $world = posBackofficeWorld();
        Sanctum::actingAs($world['branchUser']);

        putJson('/api/pos/terminals/' . $world['terminalTwo']->ulid, [
            'name' => 'Tidak Boleh',
        ])->assertNotFound();

        getJson('/api/pos/terminals?branch_id=' . $world['branchTwo']->id)
            ->assertForbidden()
            ->assertJsonPath('error_code', 'assistant.branch_forbidden');
    });

    test('unbinds a cashier device so the next tablet can bind', function () {
        $world = posBackofficeWorld();
        $world['terminal']->forceFill([
            'device_identity_hash' => hash('sha256', 'tablet-kasir-01'),
        ])->save();

        Sanctum::actingAs($world['admin']);

        postJson('/api/pos/terminals/' . $world['terminal']->ulid . '/unbind-device')
            ->assertOk()
            ->assertJsonPath('data.device_bound', false);

        expect($world['terminal']->fresh()->device_identity_hash)->toBeNull();
    });

    test('rejects deleting a terminal that already has shifts with 422 and deletes an unused terminal', function () {
        $world = posBackofficeWorld();
        posBackofficeShift($world);
        Sanctum::actingAs($world['admin']);

        deleteJson('/api/pos/terminals/' . $world['terminal']->ulid)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'pos.terminal_in_use');

        $unused = PosTerminal::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'code' => 'KSR-UNUSED',
            'name' => 'Kasir Tidak Terpakai',
            'cash_drawer_account_id' => $world['accounts']['11140']->id,
        ]);

        deleteJson('/api/pos/terminals/' . $unused->ulid)->assertNoContent();
        expect(PosTerminal::query()->whereKey($unused->id)->exists())->toBeFalse();
    });

    test('rejects cashier tokens restricted to pos:operate on back-office endpoints', function () {
        $world = posBackofficeWorld();

        app('auth')->forgetGuards();

        $token = $world['cashier']->createToken('pos-backoffice-test', ['pos:operate']);
        $token->accessToken->forceFill(['pos_terminal_id' => $world['terminal']->id])->save();

        getJson('/api/pos/terminals', ['Authorization' => 'Bearer ' . $token->plainTextToken])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'pos.token_scope_restricted');
    });
});

describe('shift audit and variance approval', function () {
    test('lists and shows shifts with Z-report breakdown and cash movements', function () {
        $world = posBackofficeWorld();
        $shift = posBackofficeShift($world, [
            'status' => PosShift::STATUS_CLOSING_REVIEW,
            'counted_cash_amount' => '90000.00',
            'cash_variance_amount' => '-10000.00',
        ]);

        PosCashMovement::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'pos_shift_id' => $shift->id,
            'movement_type' => PosCashMovement::TYPE_OPENING_FLOAT,
            'amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
            'created_by' => $world['cashier']->id,
            'client_idempotency_key' => 'movement-opening-0001',
        ]);

        Sanctum::actingAs($world['admin']);

        $list = getJson('/api/pos/shifts')->assertOk()->json('data');
        expect($list)->toHaveCount(1)
            ->and($list[0]['ulid'])->toBe($shift->ulid)
            ->and($list[0]['status'])->toBe(PosShift::STATUS_CLOSING_REVIEW)
            ->and($list[0]['cash_variance_amount'])->toBe('-10000.00');

        $detail = getJson('/api/pos/shifts/' . $shift->ulid)
            ->assertOk()
            ->json('data');

        expect($detail['report_type'])->toBe('x_report')
            ->and($detail['opening_cash_amount'])->toBe('100000.00')
            ->and($detail['expected_cash_amount'])->toBe('100000.00')
            ->and($detail['counted_cash_amount'])->toBe('90000.00')
            ->and($detail['cash_variance_amount'])->toBe('-10000.00')
            ->and($detail['movements'])->toHaveCount(1)
            ->and($detail['movements'][0]['movement_type'])->toBe(PosCashMovement::TYPE_OPENING_FLOAT);
    });

    test('forbids the cashier from approving their own cash variance', function () {
        $world = posBackofficeWorld();
        $shift = posBackofficeShift($world, [
            'status' => PosShift::STATUS_CLOSING_REVIEW,
            'counted_cash_amount' => '20000.00',
            'cash_variance_amount' => '-80000.00',
        ]);

        $cashierWithApproval = posBackofficeUser($world['branch'], [
            'pos.shift.view',
            'pos.shift.approve_variance',
        ]);
        $shift->forceFill(['cashier_user_id' => $cashierWithApproval->id])->save();

        Sanctum::actingAs($cashierWithApproval);

        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        expect($shift->fresh()->status)->toBe(PosShift::STATUS_CLOSING_REVIEW);
    });

    test('closes a cash-short closing review shift and posts the 52220 variance journal', function () {
        $world = posBackofficeWorld();
        $shift = posBackofficeShift($world, [
            'status' => PosShift::STATUS_CLOSING_REVIEW,
            'counted_cash_amount' => '20000.00',
            'cash_variance_amount' => '-80000.00',
        ]);

        Sanctum::actingAs($world['supervisor']);

        $closed = postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertOk()
            ->json('data');

        expect($closed['status'])->toBe(PosShift::STATUS_CLOSED)
            ->and($closed['approved_variance_by_user_id'])->toBe($world['supervisor']->id)
            ->and($closed['closed_by_user_id'])->toBe($world['supervisor']->id)
            ->and($closed['closing_journal_entry_id'])->not->toBeNull();

        expect(posBackofficeJournalLines(JournalEntry::query()->find($closed['closing_journal_entry_id'])))->toBe([
            ['11140', '0.00', '80000.00'],
            ['52220', '80000.00', '0.00'],
        ]);
    });

    test('closes a cash-over closing review shift and posts the 41850 variance journal', function () {
        $world = posBackofficeWorld();
        $shift = posBackofficeShift($world, [
            'status' => PosShift::STATUS_CLOSING_REVIEW,
            'counted_cash_amount' => '110000.00',
            'cash_variance_amount' => '10000.00',
        ]);

        Sanctum::actingAs($world['supervisor']);

        $closed = postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertOk()
            ->json('data');

        expect($closed['status'])->toBe(PosShift::STATUS_CLOSED);

        expect(posBackofficeJournalLines(JournalEntry::query()->find($closed['closing_journal_entry_id'])))->toBe([
            ['11140', '10000.00', '0.00'],
            ['41850', '0.00', '10000.00'],
        ]);
    });

    test('rejects approving a shift that is not in closing review', function () {
        $world = posBackofficeWorld();
        $shift = posBackofficeShift($world);

        Sanctum::actingAs($world['supervisor']);

        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'pos.shift_not_closing_review');
    });

    test('hides shifts from other companies and other branches', function () {
        $world = posBackofficeWorld();
        $foreign = posBackofficeForeignWorld($world);
        $branchShift = posBackofficeShift($world, [
            'branch_id' => $world['branchTwo']->id,
            'warehouse_id' => $world['warehouseTwo']->id,
            'pos_terminal_id' => $world['terminalTwo']->id,
        ]);

        Sanctum::actingAs($world['admin']);

        getJson('/api/pos/shifts/' . $foreign['shift']->ulid)->assertNotFound();
        postJson('/api/pos/shifts/' . $foreign['shift']->ulid . '/approve-variance')->assertNotFound();

        Sanctum::actingAs($world['branchUser']);
        getJson('/api/pos/shifts/' . $branchShift->ulid)->assertNotFound();
    });
});

<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('pos');

/**
 * Operator POS: izin `pos.operate` + employment pada cabang terminal (syarat EnsurePosTerminalContext).
 *
 * @param  list<string>  $permissions
 */
function posShiftUser(Branch $branch, array $permissions): User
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

function posShiftAccount(CoaVersion $coa, string $code, string $type, string $normalBalance): Account
{
    return Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => 'Akun ' . $code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'is_active' => true,
    ]);
}

/**
 * Dunia POS: perusahaan/cabang/gudang, tahun fiskal berjalan + CoA aktif, akun laci 11140,
 * brankas 11120, selisih kurang 52220, selisih lebih 41850, Setting akun selisih, dan kasir.
 *
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, fiscalYear: FiscalYear, coa: CoaVersion, accounts: array<string, Account>, terminal: PosTerminal, cashier: User}
 */
function posShiftWorld(): array
{
    $year = (int) now()->year;

    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => $year . '-01-01',
        'end_date' => $year . '-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $accounts = [
        '11140' => posShiftAccount($coa, '11140', 'asset', 'debit'),
        '11120' => posShiftAccount($coa, '11120', 'asset', 'debit'),
        '52220' => posShiftAccount($coa, '52220', 'expense', 'debit'),
        '41850' => posShiftAccount($coa, '41850', 'revenue', 'credit'),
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

    $cashier = posShiftUser($branch, ['pos.operate']);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'terminal' => $terminal,
        'cashier' => $cashier,
    ];
}

/**
 * Token Sanctum ber-ability `pos:operate` dan terikat ke satu terminal (kontrak PR4).
 *
 * @return array<string, string>
 */
function posShiftToken(User $user, PosTerminal $terminal): array
{
    // Test client memakai container yang sama antar-request; buang guard ter-cache agar token
    // terminal berikutnya benar-benar dipakai (produksi selalu request baru per token).
    app('auth')->forgetGuards();

    $token = $user->createToken('pos-shift-test', ['pos:operate']);
    $token->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

    return ['Authorization' => 'Bearer ' . $token->plainTextToken];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function posShiftOpen(array $world, array $payload = []): array
{
    return postJson('/api/pos/v1/shifts', [
        'client_idempotency_key' => 'open-' . bin2hex(random_bytes(8)),
        'opening_cash_amount' => '0.00',
        ...$payload,
    ], posShiftToken($world['cashier'], $world['terminal']))->assertCreated()->json('data');
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $payload
 */
function posShiftRecordMovement(array $world, string $shiftUlid, array $payload): TestResponse
{
    return postJson('/api/pos/v1/cash-movements', [
        'pos_shift_id' => $shiftUlid,
        'client_idempotency_key' => 'move-' . bin2hex(random_bytes(8)),
        ...$payload,
    ], posShiftToken($world['cashier'], $world['terminal']));
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $payload
 */
function posShiftClose(array $world, string $shiftUlid, array $payload): TestResponse
{
    return patchJson('/api/pos/v1/shifts/' . $shiftUlid, [
        'client_idempotency_key' => 'close-' . bin2hex(random_bytes(8)),
        ...$payload,
    ], posShiftToken($world['cashier'], $world['terminal']));
}

/**
 * Baris jurnal [kode akun, debit, kredit] terurut kode akun, nominal string BCMath.
 *
 * @return list<array{0: string, 1: string, 2: string}>
 */
function posShiftJournalLines(?JournalEntry $entry): array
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
 */
function posShiftEntryForMovement(array $world, string $movementUlid): ?JournalEntry
{
    $movement = PosCashMovement::query()->where('ulid', $movementUlid)->first();

    return $movement?->journal_entry_id !== null ? JournalEntry::query()->find($movement->journal_entry_id) : null;
}

describe('open shift', function () {
    test('opens a shift idempotently, posts the opening float, and rejects a second open shift', function () {
        $world = posShiftWorld();
        $headers = posShiftToken($world['cashier'], $world['terminal']);
        $key = 'open-shift-key-0001';

        $payload = [
            'client_idempotency_key' => $key,
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ];

        $first = postJson('/api/pos/v1/shifts', $payload, $headers)->assertCreated()->json('data');

        expect($first['status'])->toBe('open')
            ->and($first['opening_cash_amount'])->toBe('100000.00')
            ->and($first['expected_cash_amount'])->toBe('100000.00')
            ->and($first['shift_number'])->toStartWith('SFT-');

        $replay = postJson('/api/pos/v1/shifts', $payload, $headers)->assertCreated()->json('data');

        expect($replay['ulid'])->toBe($first['ulid'])
            ->and(PosShift::query()->count())->toBe(1);

        $shift = PosShift::query()->firstOrFail();
        $opening = PosCashMovement::query()
            ->where('pos_shift_id', $shift->id)
            ->where('movement_type', PosCashMovement::TYPE_OPENING_FLOAT)
            ->firstOrFail();

        expect(bcadd((string) $opening->amount, '0', 2))->toBe('100000.00')
            ->and(posShiftJournalLines(JournalEntry::query()->find($opening->journal_entry_id)))->toBe([
                ['11120', '0.00', '100000.00'],
                ['11140', '100000.00', '0.00'],
            ]);

        postJson('/api/pos/v1/shifts', [
            'client_idempotency_key' => 'open-shift-key-0002',
            'opening_cash_amount' => '0.00',
        ], $headers)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'pos.shift_already_open');
    });

    test('rejects scientific notation and over-precise cash amounts', function () {
        $world = posShiftWorld();
        $headers = posShiftToken($world['cashier'], $world['terminal']);

        postJson('/api/pos/v1/shifts', [
            'client_idempotency_key' => 'open-shift-key-0003',
            'opening_cash_amount' => '1e5',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors('opening_cash_amount');

        postJson('/api/pos/v1/shifts', [
            'client_idempotency_key' => 'open-shift-key-0004',
            'opening_cash_amount' => '10.999',
        ], $headers)->assertStatus(422)->assertJsonValidationErrors('opening_cash_amount');
    });
});

describe('cash movements', function () {
    test('records cash in, cash drop, and petty expense with precise journals and expected cash', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, [
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ]);

        $cashIn = posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '50000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
            'client_idempotency_key' => 'move-cash-in-0001',
        ])->assertCreated()->json('data');

        expect($cashIn['expected_cash_amount'])->toBe('150000.00')
            ->and(posShiftJournalLines(posShiftEntryForMovement($world, $cashIn['ulid'])))->toBe([
                ['11120', '0.00', '50000.00'],
                ['11140', '50000.00', '0.00'],
            ]);

        $replay = posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '50000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
            'client_idempotency_key' => 'move-cash-in-0001',
        ])->assertCreated()->json('data');

        expect($replay['ulid'])->toBe($cashIn['ulid'])
            ->and(PosCashMovement::query()->where('movement_type', PosCashMovement::TYPE_CASH_IN)->count())->toBe(1);

        $drop = posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_drop',
            'amount' => '20000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ])->assertCreated()->json('data');

        expect($drop['expected_cash_amount'])->toBe('130000.00')
            ->and(posShiftJournalLines(posShiftEntryForMovement($world, $drop['ulid'])))->toBe([
                ['11120', '20000.00', '0.00'],
                ['11140', '0.00', '20000.00'],
            ]);

        $petty = posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'petty_expense',
            'amount' => '5000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
            'reason' => 'Beli air minum',
        ])->assertCreated()->json('data');

        expect($petty['expected_cash_amount'])->toBe('125000.00');

        $summary = getJson('/api/pos/v1/shifts/' . $shift['ulid'] . '/summary', posShiftToken($world['cashier'], $world['terminal']))
            ->assertOk()
            ->json('data');

        expect($summary['report_type'])->toBe('x_report')
            ->and($summary['opening_cash_amount'])->toBe('100000.00')
            ->and($summary['cash_in_amount'])->toBe('50000.00')
            ->and($summary['cash_drop_amount'])->toBe('20000.00')
            ->and($summary['petty_expense_amount'])->toBe('5000.00')
            ->and($summary['expected_cash_amount'])->toBe('125000.00')
            ->and($summary['movements'])->toHaveCount(4);
    });

    test('rejects cash movements on a closed shift', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world);
        posShiftClose($world, $shift['ulid'], ['counted_cash_amount' => '0.00'])->assertOk();

        posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '1000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'pos.shift_not_open');
    });
});

describe('close shift and Z-report', function () {
    test('closes with a cash short within the threshold and posts the variance journal', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, [
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ]);

        $closed = posShiftClose($world, $shift['ulid'], [
            'counted_cash_amount' => '90000.00',
        ])->assertOk()->json('data');

        expect($closed['status'])->toBe('closed')
            ->and($closed['expected_cash_amount'])->toBe('100000.00')
            ->and($closed['counted_cash_amount'])->toBe('90000.00')
            ->and($closed['cash_variance_amount'])->toBe('-10000.00')
            ->and($closed['approved_variance_by_user_id'])->toBeNull()
            ->and($closed['closing_journal_entry_id'])->not->toBeNull();

        expect(posShiftJournalLines(JournalEntry::query()->find($closed['closing_journal_entry_id'])))->toBe([
            ['11140', '0.00', '10000.00'],
            ['52220', '10000.00', '0.00'],
        ]);
    });

    test('closes with a cash over within the threshold and transfers the drawer to the vault', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, [
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ]);

        $closed = posShiftClose($world, $shift['ulid'], [
            'counted_cash_amount' => '110000.00',
            'closing_transfer_amount' => '100000.00',
            'closing_transfer_account_id' => $world['accounts']['11120']->id,
        ])->assertOk()->json('data');

        expect($closed['status'])->toBe('closed')
            ->and($closed['cash_variance_amount'])->toBe('10000.00')
            ->and(posShiftJournalLines(JournalEntry::query()->find($closed['closing_journal_entry_id'])))->toBe([
                ['11140', '10000.00', '0.00'],
                ['41850', '0.00', '10000.00'],
            ]);

        $transfer = PosCashMovement::query()
            ->where('pos_shift_id', PosShift::query()->where('ulid', $shift['ulid'])->value('id'))
            ->where('movement_type', PosCashMovement::TYPE_CLOSING_TRANSFER)
            ->firstOrFail();

        expect(bcadd((string) $transfer->amount, '0', 2))->toBe('100000.00')
            ->and(posShiftJournalLines(JournalEntry::query()->find($transfer->journal_entry_id)))->toBe([
                ['11120', '100000.00', '0.00'],
                ['11140', '0.00', '100000.00'],
            ]);

        $summary = getJson('/api/pos/v1/shifts/' . $shift['ulid'] . '/summary', posShiftToken($world['cashier'], $world['terminal']))
            ->assertOk()
            ->json('data');

        expect($summary['report_type'])->toBe('z_report')
            ->and($summary['expected_cash_amount'])->toBe('100000.00')
            ->and($summary['cash_variance_amount'])->toBe('10000.00');
    });

    test('holds a variance above the threshold in closing review and enforces supervisor SoD', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, [
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ]);

        $review = posShiftClose($world, $shift['ulid'], [
            'counted_cash_amount' => '20000.00',
        ])->assertOk()->json('data');

        expect($review['status'])->toBe('closing_review')
            ->and($review['cash_variance_amount'])->toBe('-80000.00')
            ->and($review['closing_journal_entry_id'])->toBeNull();

        $selfApproval = patchJson('/api/pos/v1/shifts/' . $shift['ulid'], [
            'client_idempotency_key' => 'close-self-approval-0001',
            'counted_cash_amount' => '20000.00',
            'supervisor_email' => $world['cashier']->email,
            'supervisor_password' => 'password',
        ], posShiftToken($world['cashier'], $world['terminal']));

        $selfApproval->assertStatus(403)->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        expect(DB::table('security_logs')->where('event', 'pos_variance_self_approval_forbidden')->exists())->toBeTrue();

        $supervisor = posShiftUser($world['branch'], ['pos.operate', 'pos.shift.approve_variance']);

        $closed = patchJson('/api/pos/v1/shifts/' . $shift['ulid'], [
            'client_idempotency_key' => 'close-supervisor-0001',
            'counted_cash_amount' => '20000.00',
            'supervisor_email' => $supervisor->email,
            'supervisor_password' => 'password',
        ], posShiftToken($world['cashier'], $world['terminal']))->assertOk()->json('data');

        expect($closed['status'])->toBe('closed')
            ->and($closed['approved_variance_by_user_id'])->toBe($supervisor->id)
            ->and($closed['cash_variance_amount'])->toBe('-80000.00');

        expect(posShiftJournalLines(JournalEntry::query()->find($closed['closing_journal_entry_id'])))->toBe([
            ['11140', '0.00', '80000.00'],
            ['52220', '80000.00', '0.00'],
        ]);
    });

    test('replays an identical close idempotently and rejects a different close key', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world);
        $headers = posShiftToken($world['cashier'], $world['terminal']);
        $payload = [
            'client_idempotency_key' => 'close-idempotent-0001',
            'counted_cash_amount' => '0.00',
        ];

        $first = patchJson('/api/pos/v1/shifts/' . $shift['ulid'], $payload, $headers)->assertOk()->json('data');
        $replay = patchJson('/api/pos/v1/shifts/' . $shift['ulid'], $payload, $headers)->assertOk()->json('data');

        expect($replay['status'])->toBe('closed')
            ->and($replay['closed_at'])->toBe($first['closed_at']);

        patchJson('/api/pos/v1/shifts/' . $shift['ulid'], [
            'client_idempotency_key' => 'close-idempotent-0002',
            'counted_cash_amount' => '0.00',
        ], $headers)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'pos.shift_already_closed');
    });
});

describe('cross CoaVersion account resolution', function () {
    test('resolves drawer and counter accounts through the active CoaVersion and account mappings', function () {
        $world = posShiftWorld();
        $year = (int) now()->year;

        $oldFiscalYear = FiscalYear::factory()->create([
            'name' => ($year - 1) . '-arsip',
            'start_date' => ($year - 1) . '-01-01',
            'end_date' => ($year - 1) . '-12-31',
            'status' => 'closed',
        ]);
        $oldCoa = CoaVersion::factory()->create(['fiscal_year_id' => $oldFiscalYear->id, 'status' => 'archived']);

        // Kode sama (11140) -> dipetakan lewat kode; kode lama 11141 -> dipetakan lewat AccountMapping.
        $oldDrawer = posShiftAccount($oldCoa, '11140', 'asset', 'debit');
        $oldCounter = posShiftAccount($oldCoa, '11141', 'asset', 'debit');

        AccountMapping::query()->create([
            'source_account_id' => $oldCounter->id,
            'target_account_id' => $world['accounts']['11120']->id,
            'type' => 'rename',
        ]);

        $world['terminal']->forceFill(['cash_drawer_account_id' => $oldDrawer->id])->save();

        $shift = posShiftOpen($world, [
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $oldCounter->id,
        ]);

        $opening = PosCashMovement::query()
            ->where('movement_type', PosCashMovement::TYPE_OPENING_FLOAT)
            ->firstOrFail();
        $openingEntry = JournalEntry::query()->findOrFail($opening->journal_entry_id);

        expect(posShiftJournalLines($openingEntry))->toBe([
            ['11120', '0.00', '100000.00'],
            ['11140', '100000.00', '0.00'],
        ]);

        $activeCodes = $openingEntry->lines()->with('account')->get()
            ->map(fn ($line): string => (string) $line->account->code)
            ->sort()
            ->values()
            ->all();

        expect($activeCodes)->toBe(['11120', '11140']);

        $cashIn = posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '50000.00',
            'counter_account_id' => $oldCounter->id,
        ])->assertCreated()->json('data');

        expect(posShiftJournalLines(posShiftEntryForMovement($world, $cashIn['ulid'])))->toBe([
            ['11120', '0.00', '50000.00'],
            ['11140', '50000.00', '0.00'],
        ]);

        $closed = posShiftClose($world, $shift['ulid'], [
            'counted_cash_amount' => '150000.00',
        ])->assertOk()->json('data');

        expect($closed['status'])->toBe('closed')
            ->and($closed['cash_variance_amount'])->toBe('0.00');
    });

    test('rejects with 422 when a configured cash account has no counterpart in the active CoaVersion', function () {
        $world = posShiftWorld();
        $year = (int) now()->year;

        $oldFiscalYear = FiscalYear::factory()->create([
            'name' => ($year - 1) . '-tanpa-padanan',
            'start_date' => ($year - 1) . '-01-01',
            'end_date' => ($year - 1) . '-12-31',
            'status' => 'closed',
        ]);
        $oldCoa = CoaVersion::factory()->create(['fiscal_year_id' => $oldFiscalYear->id, 'status' => 'archived']);
        $orphanDrawer = posShiftAccount($oldCoa, '99999', 'asset', 'debit');

        $world['terminal']->forceFill(['cash_drawer_account_id' => $orphanDrawer->id])->save();

        $shift = posShiftOpen($world);

        posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '1000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'pos.account_mapping_missing');
    });
});

describe('terminal isolation', function () {
    test('returns 404 for shifts owned by another terminal or another company', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world);

        $secondTerminal = PosTerminal::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'code' => 'KSR-02',
            'name' => 'Kasir Belakang',
            'cash_drawer_account_id' => $world['accounts']['11140']->id,
        ]);

        getJson('/api/pos/v1/shifts/' . $shift['ulid'], posShiftToken($world['cashier'], $secondTerminal))
            ->assertStatus(404);

        postJson('/api/pos/v1/cash-movements', [
            'pos_shift_id' => $shift['ulid'],
            'movement_type' => 'cash_in',
            'amount' => '1000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
            'client_idempotency_key' => 'move-idor-0001',
        ], posShiftToken($world['cashier'], $secondTerminal))->assertStatus(404);

        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
        $otherTerminal = PosTerminal::query()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => $otherBranch->id,
            'warehouse_id' => $otherWarehouse->id,
            'code' => 'KSR-09',
            'name' => 'Kasir Perusahaan Lain',
            'cash_drawer_account_id' => $world['accounts']['11140']->id,
        ]);
        $otherUser = posShiftUser($otherBranch, ['pos.operate']);

        getJson('/api/pos/v1/shifts/' . $shift['ulid'], posShiftToken($otherUser, $otherTerminal))
            ->assertStatus(404);
    });
});

describe('shift and cash movement listing', function () {
    test('lists shifts for the terminal with pagination metadata and status filter', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world);
        $headers = posShiftToken($world['cashier'], $world['terminal']);

        $list = getJson('/api/pos/v1/shifts', $headers)->assertOk()->json();

        expect($list['data'])->toHaveCount(1)
            ->and($list['data'][0]['ulid'])->toBe($shift['ulid'])
            ->and($list['meta']['current_page'])->toBe(1)
            ->and($list['meta']['total'])->toBe(1);

        getJson('/api/pos/v1/shifts?status=open', $headers)->assertOk()->assertJsonCount(1, 'data');
        getJson('/api/pos/v1/shifts?status=closed', $headers)->assertOk()->assertJsonCount(0, 'data');
    });

    test('lists cash movements with shift and type filters and answers 404 across terminals', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, [
            'opening_cash_amount' => '50000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ]);

        posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '10000.00',
            'counter_account_id' => $world['accounts']['11120']->id,
        ])->assertCreated();

        $headers = posShiftToken($world['cashier'], $world['terminal']);

        expect(getJson('/api/pos/v1/cash-movements', $headers)->assertOk()->json('data'))->toHaveCount(2);

        $filtered = getJson('/api/pos/v1/cash-movements?pos_shift_id=' . $shift['ulid'], $headers)
            ->assertOk()
            ->json('data');

        expect($filtered)->toHaveCount(2);

        $cashInOnly = getJson('/api/pos/v1/cash-movements?pos_shift_id=' . $shift['ulid'] . '&movement_type=cash_in', $headers)
            ->assertOk()
            ->json('data');

        expect($cashInOnly)->toHaveCount(1)
            ->and($cashInOnly[0]['movement_type'])->toBe('cash_in');

        $secondTerminal = PosTerminal::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'code' => 'KSR-LIST-02',
            'name' => 'Kasir Daftar Kedua',
            'cash_drawer_account_id' => $world['accounts']['11140']->id,
        ]);

        getJson(
            '/api/pos/v1/cash-movements?pos_shift_id=' . $shift['ulid'],
            posShiftToken($world['cashier'], $secondTerminal),
        )->assertStatus(404);
    });
});

describe('variance supervisor hardening', function () {
    test('rejects an actor approving their own variance even when they are not the cashier', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, ['opening_cash_amount' => '100000.00']);

        posShiftClose($world, $shift['ulid'], ['counted_cash_amount' => '0.00'])->assertOk();

        $supervisor = posShiftUser($world['branch'], ['pos.operate', 'pos.shift.approve_variance']);

        patchJson('/api/pos/v1/shifts/' . $shift['ulid'], [
            'client_idempotency_key' => 'close-actor-self-approval-0001',
            'counted_cash_amount' => '0.00',
            'supervisor_email' => $supervisor->email,
            'supervisor_password' => 'password',
        ], posShiftToken($supervisor, $world['terminal']))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        expect(DB::table('security_logs')->where('event', 'pos_variance_self_approval_forbidden')->exists())->toBeTrue()
            ->and(PosShift::query()->where('ulid', $shift['ulid'])->value('status'))->toBe('closing_review');
    });

    test('rejects supervisor credentials that fail strict employment, company, branch, or password isolation', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, ['opening_cash_amount' => '100000.00']);

        posShiftClose($world, $shift['ulid'], ['counted_cash_amount' => '0.00'])->assertOk();

        $headers = posShiftToken($world['cashier'], $world['terminal']);

        $attempt = fn (string $email): TestResponse => patchJson('/api/pos/v1/shifts/' . $shift['ulid'], [
            'client_idempotency_key' => 'close-strict-' . bin2hex(random_bytes(8)),
            'counted_cash_amount' => '0.00',
            'supervisor_email' => $email,
            'supervisor_password' => 'password',
        ], $headers);

        $terminated = posShiftUser($world['branch'], ['pos.operate', 'pos.shift.approve_variance']);
        Employment::query()
            ->where('employee_id', $terminated->employee->id)
            ->update(['termination_date' => now()->subDay()->toDateString()]);

        $attempt($terminated->email)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_supervisor_unauthorized');

        $withoutEmployment = createTestUserWithPermissions(['pos.operate', 'pos.shift.approve_variance']);

        $attempt($withoutEmployment->email)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_supervisor_unauthorized');

        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $otherBranchSupervisor = posShiftUser($otherBranch, ['pos.operate', 'pos.shift.approve_variance']);

        $attempt($otherBranchSupervisor->email)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_supervisor_unauthorized');

        $otherCompany = Company::factory()->create();
        $otherCompanyBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $otherCompanySupervisor = posShiftUser($otherCompanyBranch, ['pos.operate', 'pos.shift.approve_variance']);

        $attempt($otherCompanySupervisor->email)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_supervisor_unauthorized');

        $nullPassword = posShiftUser($world['branch'], ['pos.operate', 'pos.shift.approve_variance']);
        DB::table('users')->where('id', $nullPassword->id)->update(['password' => null]);

        $attempt($nullPassword->email)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_supervisor_unauthorized');

        expect(PosShift::query()->where('ulid', $shift['ulid'])->value('status'))->toBe('closing_review');
    });

    test('throttles repeated supervisor credential failures', function () {
        $world = posShiftWorld();
        $shift = posShiftOpen($world, ['opening_cash_amount' => '100000.00']);

        posShiftClose($world, $shift['ulid'], ['counted_cash_amount' => '0.00'])->assertOk();

        $supervisor = posShiftUser($world['branch'], ['pos.operate', 'pos.shift.approve_variance']);
        $headers = posShiftToken($world['cashier'], $world['terminal']);

        $attempt = fn (string $password): TestResponse => patchJson('/api/pos/v1/shifts/' . $shift['ulid'], [
            'client_idempotency_key' => 'close-throttle-' . bin2hex(random_bytes(8)),
            'counted_cash_amount' => '0.00',
            'supervisor_email' => $supervisor->email,
            'supervisor_password' => $password,
        ], $headers);

        foreach (range(1, 5) as $ignored) {
            $attempt('wrong-password')
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'pos.variance_supervisor_unauthorized');
        }

        $attempt('password')
            ->assertStatus(429)
            ->assertJsonPath('error_code', 'pos.variance_supervisor_throttled');

        expect(PosShift::query()->where('ulid', $shift['ulid'])->value('status'))->toBe('closing_review');
    });
});

describe('idempotency and account guard', function () {
    test('rejects reusing a closing idempotency key across shifts', function () {
        $world = posShiftWorld();
        $headers = posShiftToken($world['cashier'], $world['terminal']);
        $key = 'close-shared-key-0001';

        $first = posShiftOpen($world);

        patchJson('/api/pos/v1/shifts/' . $first['ulid'], [
            'client_idempotency_key' => $key,
            'counted_cash_amount' => '0.00',
        ], $headers)->assertOk();

        $second = posShiftOpen($world);

        patchJson('/api/pos/v1/shifts/' . $second['ulid'], [
            'client_idempotency_key' => $key,
            'counted_cash_amount' => '0.00',
        ], $headers)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'pos.idempotency_key_conflict');

        expect(PosShift::query()->where('ulid', $second['ulid'])->value('status'))->toBe('open');
    });

    test('rejects a counter account that equals the cash drawer account', function () {
        $world = posShiftWorld();
        $drawer = $world['accounts']['11140'];
        $headers = posShiftToken($world['cashier'], $world['terminal']);

        postJson('/api/pos/v1/shifts', [
            'client_idempotency_key' => 'open-same-account-0001',
            'opening_cash_amount' => '10000.00',
            'counter_account_id' => $drawer->id,
        ], $headers)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'pos.counter_account_equals_drawer');

        expect(PosShift::query()->count())->toBe(0);

        $shift = posShiftOpen($world, ['opening_cash_amount' => '10000.00']);

        posShiftRecordMovement($world, $shift['ulid'], [
            'movement_type' => 'cash_in',
            'amount' => '1000.00',
            'counter_account_id' => $drawer->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'pos.counter_account_equals_drawer');

        posShiftClose($world, $shift['ulid'], [
            'counted_cash_amount' => '10000.00',
            'closing_transfer_amount' => '1000.00',
            'closing_transfer_account_id' => $drawer->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'pos.counter_account_equals_drawer');

        expect(PosShift::query()->where('ulid', $shift['ulid'])->value('status'))->toBe('open');
    });
});

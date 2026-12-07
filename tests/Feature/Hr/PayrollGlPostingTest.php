<?php

use App\Actions\Hr\MarkPayrollPaidAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Models\PeriodClosing;
use App\Models\Setting;
use App\Services\InterBranchClearingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/PayrollRunFixtures.php';

uses(RefreshDatabase::class)->group('hr');

/** setting key => [kode akun, tipe, saldo normal] */
const PAYROLL_GL_MAP = [
    'payroll_salary_expense_account_id' => ['52100', 'expense', 'debit'],
    'payroll_allowance_expense_account_id' => ['52110', 'expense', 'debit'],
    'payroll_bpjs_employer_expense_account_id' => ['52120', 'expense', 'debit'],
    'payroll_thr_expense_account_id' => ['52130', 'expense', 'debit'],
    'payroll_payable_account_id' => ['21210', 'liability', 'credit'],
    'payroll_pph21_payable_account_id' => ['21220', 'liability', 'credit'],
    'payroll_bpjs_kesehatan_payable_account_id' => ['21230', 'liability', 'credit'],
    'payroll_bpjs_ketenagakerjaan_payable_account_id' => ['21240', 'liability', 'credit'],
];

/**
 * COA aktif 2026 dengan akun payroll, clearing 1999-IBC, dan akun bank; seluruh setting GL terisi.
 *
 * @return array{fiscal_year: FiscalYear, accounts: array<string, Account>, bank: Account}
 */
function payrollGlFixture(): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $accounts = [];

    foreach (PAYROLL_GL_MAP as $settingKey => [$code, $type, $normal]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id, 'code' => $code, 'name' => 'Akun ' . $code,
            'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
        ]);
        Setting::set($settingKey, (string) $accounts[$code]->id);
    }

    Account::factory()->create([
        'coa_version_id' => $coa->id, 'code' => InterBranchClearingService::CLEARING_CODE,
        'name' => 'Inter-branch clearing', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true,
    ]);

    $bank = Account::factory()->create([
        'coa_version_id' => $coa->id, 'code' => '11120', 'name' => 'Bank Operasional',
        'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true, 'is_cash_flow' => true,
    ]);

    return ['fiscal_year' => $fiscalYear, 'accounts' => $accounts, 'bank' => $bank];
}

/**
 * Item payroll yang seimbang (bruto + gross-up = net + PPh 21 + BPJS karyawan + potongan lain).
 *
 * @param  array<string, mixed>  $overrides
 */
function payrollGlItem(PayrollRun $run, Branch $branch, ?Department $department, array $overrides = []): PayrollItem
{
    return PayrollItem::factory()->create(array_merge([
        'payroll_run_id' => $run->id,
        'branch_id' => $branch->id,
        'department_id' => $department?->id,
        'base_salary' => '7000000.00',
        'taxable_allowances' => '500000.00',
        'non_taxable_allowances' => '200000.00',
        'overtime_amount' => '100000.00',
        'thr_bonus_amount' => '200000.00',
        'gross_income' => '8000000.00',
        'bpjs_jkk_employer' => '20000.00',
        'bpjs_jkm_employer' => '10000.00',
        'bpjs_jkn_employer' => '300000.00',
        'bpjs_jht_employer' => '100000.00',
        'bpjs_jp_employer' => '50000.00',
        'bpjs_jkn_employee' => '80000.00',
        'bpjs_jht_employee' => '160000.00',
        'bpjs_jp_employee' => '80000.00',
        'pph21_amount' => '100000.00',
        'gross_up_allowance' => '0.00',
        'other_deductions' => '50000.00',
        'net_pay' => '7530000.00',
    ], $overrides));
}

/**
 * Run `approved` dengan item; total_net_pay mengikuti jumlah item.
 *
 * @param  list<array{0: Branch, 1: Department|null, 2: array<string, mixed>}>  $itemSpecs
 */
function payrollGlRun(Branch $branch, array $itemSpecs, string $status = PayrollRun::STATUS_APPROVED, int $month = 3): PayrollRun
{
    $run = payrollRunDraft($branch, $month, ['status' => $status]);
    $net = '0.00';

    foreach ($itemSpecs as [$itemBranch, $department, $overrides]) {
        $item = payrollGlItem($run, $itemBranch, $department, $overrides);
        $net = bcadd($net, (string) $item->net_pay, 2);
    }

    $run->update(['total_net_pay' => $net, 'employee_count' => count($itemSpecs)]);

    return $run->fresh();
}

function payrollGlActor(array $extra = [], ?Branch $branch = null): void
{
    Sanctum::actingAs(payrollRunActor(['hr_payroll', ...$extra], $branch), ['*']);
}

/**
 * @return array{debit: string, credit: string}
 */
function payrollGlJournalTotals(JournalEntry $journal): array
{
    $debit = '0.00';
    $credit = '0.00';

    foreach ($journal->lines as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    return ['debit' => $debit, 'credit' => $credit];
}

/**
 * Jumlah (debit - kredit) pada akun tertentu di jurnal.
 */
function payrollGlJournalNet(JournalEntry $journal, Account $account): string
{
    $net = '0.00';

    foreach ($journal->lines->where('account_id', $account->id) as $line) {
        $net = bcadd($net, bcsub((string) $line->debit, (string) $line->credit, 2), 2);
    }

    return $net;
}

beforeEach(function () {
    payrollRunSeedReferenceData();
});

/* -------------------------------------------------------------------------- */
/* Post */
/* -------------------------------------------------------------------------- */

it('memposting run approved menjadi jurnal seimbang dengan departemen hanya pada beban', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $department = Department::factory()->create();
    $run = payrollGlRun($branch, [[$branch, $department, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")
        ->assertOk()
        ->assertJsonPath('data.status', 'posted');

    $run->refresh();
    $journal = JournalEntry::query()->with('lines')->findOrFail($run->journal_entry_id);
    $totals = payrollGlJournalTotals($journal);

    expect($run->posted_at)->not->toBeNull()
        ->and($run->posted_by)->not->toBeNull()
        ->and($journal->entry_date->toDateString())->toBe('2026-03-31')
        ->and($journal->source_id)->toBe($run->id)
        ->and($totals['debit'])->toBe('8480000.00')
        ->and($totals['credit'])->toBe('8480000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52100']))->toBe('7000000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52110']))->toBe('800000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52130']))->toBe('200000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52120']))->toBe('480000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21210']))->toBe('-7580000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21220']))->toBe('-100000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21230']))->toBe('-380000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21240']))->toBe('-420000.00');

    foreach ($journal->lines as $line) {
        $isExpense = in_array($line->account_id, [
            $gl['accounts']['52100']->id, $gl['accounts']['52110']->id,
            $gl['accounts']['52120']->id, $gl['accounts']['52130']->id,
        ], true);

        expect($line->department_id)->toBe($isExpense ? $department->id : null);
    }
});

it('mengagregasi beban per akun, cabang, dan departemen agar jurnal ringkas', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $department = Department::factory()->create();
    $run = payrollGlRun($branch, [[$branch, $department, []], [$branch, $department, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    $journal = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->journal_entry_id);

    // 4 beban + 4 liabilitas, bukan 16 baris (dua karyawan, satu departemen).
    expect($journal->lines)->toHaveCount(8);
});

it('membentuk clearing 1999-IBC otomatis dan seimbang untuk karyawan lintas cabang', function () {
    $gl = payrollGlFixture();
    $runBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $run = payrollGlRun($runBranch, [[$runBranch, null, []], [$otherBranch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    $journal = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->journal_entry_id);
    $clearing = Account::query()->where('code', InterBranchClearingService::CLEARING_CODE)->firstOrFail();
    $clearingLines = $journal->lines->where('account_id', $clearing->id);
    $totals = payrollGlJournalTotals($journal);

    expect($clearingLines)->not->toBeEmpty()
        ->and($clearingLines->pluck('branch_id')->unique()->sort()->values()->all())
        ->toBe(collect([$runBranch->id, $otherBranch->id])->sort()->values()->all())
        ->and(bccomp($totals['debit'], $totals['credit'], 2))->toBe(0)
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52100']))->toBe('14000000.00');

    foreach ([$runBranch->id, $otherBranch->id] as $branchId) {
        $net = '0.00';
        foreach ($journal->lines->where('branch_id', $branchId) as $line) {
            $net = bcadd($net, bcsub((string) $line->debit, (string) $line->credit, 2), 2);
        }
        expect($net)->toBe('0.00');
    }
});

it('mendebit 52110 untuk tunjangan pajak gross-up dan mengkreditnya ke 21220', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    // gross_income sudah memuat gross-up (PR5a): 8.000.000 + 150.000. net = 8.150.000 - 320.000 - 150.000 - 0 = 7.680.000
    $run = payrollGlRun($branch, [[$branch, null, [
        'gross_income' => '8150000.00', 'gross_up_allowance' => '150000.00', 'pph21_amount' => '150000.00',
        'other_deductions' => '0.00', 'net_pay' => '7680000.00',
    ]]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    $journal = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->journal_entry_id);
    $totals = payrollGlJournalTotals($journal);

    expect(payrollGlJournalNet($journal, $gl['accounts']['52110']))->toBe('950000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52100']))->toBe('7000000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21220']))->toBe('-150000.00')
        ->and($totals['debit'])->toBe($totals['credit']);
});

it('mendebit 21220 saat PPh 21 negatif (lebih bayar Desember) dan tetap seimbang persis', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    // net = 8.000.000 - 320.000 + 300.000 (restitusi) - 0 = 7.980.000
    $run = payrollGlRun($branch, [[$branch, null, [
        'pph21_amount' => '-300000.00', 'other_deductions' => '0.00', 'net_pay' => '7980000.00',
    ]]], month: 12);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    $journal = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->journal_entry_id);
    $totals = payrollGlJournalTotals($journal);

    expect($journal->entry_date->toDateString())->toBe('2026-12-31')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21220']))->toBe('300000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21210']))->toBe('-7980000.00')
        ->and($totals['debit'])->toBe($totals['credit']);
});

it('memakai posting_date eksplisit bila diberikan', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post", ['posting_date' => '2026-04-05'])->assertOk();

    $journal = JournalEntry::query()->findOrFail($run->fresh()->journal_entry_id);

    expect($journal->entry_date->toDateString())->toBe('2026-04-05');
});

it('gagal tertutup 422 bila akun setting GL payroll belum dikonfigurasi', function () {
    payrollGlFixture();
    Setting::set('payroll_thr_expense_account_id', null);
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_gl_account_not_configured');

    expect($run->fresh()->status)->toBe('approved')
        ->and($run->fresh()->journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('gagal tertutup 422 bila akun setting GL payroll nonaktif', function () {
    $gl = payrollGlFixture();
    $gl['accounts']['21240']->update(['is_active' => false]);
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_gl_account_not_configured');
});

it('menolak posting pada periode tertutup tanpa mengubah status', function () {
    $gl = payrollGlFixture();
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $gl['fiscal_year']->id, 'period_year' => 2026, 'period_month' => 3,
        'closing_type' => 'monthly', 'retained_earnings_account_id' => $gl['accounts']['21210']->id,
    ]);
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertStatus(422);

    expect($run->fresh()->status)->toBe('approved')
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('menolak posting selain dari status approved dan posting ganda', function (string $status) {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]], $status);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
})->with(['draft', 'calculated', 'pending_approval', 'posted', 'paid', 'reversed', 'cancelled']);

it('menolak posting kedua kali setelah berhasil tanpa membuat jurnal ganda', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertStatus(422);

    expect(JournalEntry::query()->count())->toBe(1);
});

it('menolak input posting_date yang salah bentuk dengan 422', function (mixed $value) {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post", ['posting_date' => $value])->assertStatus(422);
})->with([
    'bool' => [true],
    'array' => [[['2026-03-31']]],
    'tanpa nol' => ['2026-3-1'],
    'tanggal tidak ada' => ['2026-02-30'],
    'format lokal' => ['31/03/2026'],
    'sufiks' => ['2026-03-31x'],
    'angka' => [20260331],
]);

/* -------------------------------------------------------------------------- */
/* Pay */
/* -------------------------------------------------------------------------- */

function payrollGlPostedRunFor(Branch $branch, ?Branch $itemBranch = null): PayrollRun
{
    $run = payrollGlRun($branch, [[$itemBranch ?? $branch, Department::factory()->create(), []]]);
    payrollGlActor(['hr_payroll.post']);
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    return $run->fresh();
}

it('membayar run posted dengan DR 21210 / CR Bank sebesar total net pay', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay']);

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk()->assertJsonPath('data.status', 'paid');

    $run->refresh();
    $payment = JournalEntry::query()->with('lines')->findOrFail($run->payment_journal_entry_id);

    expect($run->paid_at)->not->toBeNull()
        ->and($run->paid_by)->not->toBeNull()
        ->and($run->payment_bank_account_id)->toBe($gl['bank']->id)
        ->and($payment->entry_date->toDateString())->toBe('2026-04-01')
        ->and($payment->lines)->toHaveCount(2)
        ->and(payrollGlJournalNet($payment, $gl['accounts']['21210']))->toBe('7530000.00')
        ->and(payrollGlJournalNet($payment, $gl['bank']))->toBe('-7530000.00')
        ->and($payment->lines->pluck('department_id')->filter()->all())->toBe([]);
});

it('menolak pembayaran bila status bukan posted', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.pay']);

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
});

it('menolak pembayaran dengan akun non-kas, induk, nonaktif, atau tidak ada', function (string $case) {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay']);

    $accountId = match ($case) {
        'non-cash' => $gl['accounts']['21210']->id,
        'parent' => (function () use ($gl): int {
            Account::factory()->create([
                'coa_version_id' => $gl['bank']->coa_version_id, 'parent_id' => $gl['bank']->id,
                'code' => '11121', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_flow' => true,
            ]);

            return $gl['bank']->id;
        })(),
        'inactive' => (function () use ($gl): int {
            $gl['bank']->update(['is_active' => false]);

            return $gl['bank']->id;
        })(),
        default => 999999,
    };

    postJson("/api/payroll-runs/{$run->ulid}/pay", ['payment_date' => '2026-04-01', 'bank_account_id' => $accountId])
        ->assertStatus(422);

    expect($run->fresh()->status)->toBe('posted');
})->with(['non-cash', 'parent', 'inactive', 'missing']);

it('menolak pembayaran pada periode tertutup tanpa mengubah status', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $gl['fiscal_year']->id, 'period_year' => 2026, 'period_month' => 4,
        'closing_type' => 'monthly', 'retained_earnings_account_id' => $gl['accounts']['21210']->id,
    ]);
    payrollGlActor(['hr_payroll.pay']);

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-10', 'bank_account_id' => $gl['bank']->id,
    ])->assertStatus(422);

    expect($run->fresh()->status)->toBe('posted')->and($run->fresh()->payment_journal_entry_id)->toBeNull();
});

it('menolak input pembayaran yang salah bentuk dengan 422 tanpa 500', function (array $payload) {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay']);

    $payload = array_map(fn ($value) => $value === '__bank__' ? $gl['bank']->id : $value, $payload);

    postJson("/api/payroll-runs/{$run->ulid}/pay", $payload)->assertStatus(422);
})->with([
    'tanpa field' => [[]],
    'tanggal array' => [['payment_date' => ['2026-04-01'], 'bank_account_id' => '__bank__']],
    'tanggal bool' => [['payment_date' => true, 'bank_account_id' => '__bank__']],
    'tanggal salah' => [['payment_date' => '2026-13-01', 'bank_account_id' => '__bank__']],
    'bank bool' => [['payment_date' => '2026-04-01', 'bank_account_id' => true]],
    'bank array' => [['payment_date' => '2026-04-01', 'bank_account_id' => [1]]],
    'bank ilmiah' => [['payment_date' => '2026-04-01', 'bank_account_id' => '1e2']],
    'bank nol' => [['payment_date' => '2026-04-01', 'bank_account_id' => 0]],
    'bank desimal' => [['payment_date' => '2026-04-01', 'bank_account_id' => '1.5']],
]);

/* -------------------------------------------------------------------------- */
/* Reverse */
/* -------------------------------------------------------------------------- */

it('membalik run posted, membuka kunci absensi dan lembur, dan mencatat alasan', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    $employeeId = $run->items()->firstOrFail()->employee_id;
    $attendance = AttendanceRecord::factory()->create([
        'employee_id' => $employeeId, 'branch_id' => $branch->id, 'attendance_date' => '2026-03-02',
        'is_locked_by_payroll' => true,
    ]);
    $overtime = OvertimeRequest::factory()->create([
        'employee_id' => $employeeId, 'branch_id' => $branch->id, 'overtime_date' => '2026-03-03',
        'status' => OvertimeRequest::STATUS_APPROVED, 'is_locked_by_payroll' => true,
    ]);
    payrollGlActor(['hr_payroll.post', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-02', 'reason' => 'Salah input komponen',
    ])->assertOk()->assertJsonPath('data.status', 'reversed');

    $run->refresh();
    $original = JournalEntry::query()->with('lines')->findOrFail($run->journal_entry_id);
    $reversal = JournalEntry::query()->with('lines')->findOrFail($run->reversal_journal_entry_id);

    expect($run->reversal_reason)->toBe('Salah input komponen')
        ->and($run->reversed_at)->not->toBeNull()
        ->and($run->reversed_by)->not->toBeNull()
        ->and($run->payment_reversal_journal_entry_id)->toBeNull()
        ->and($reversal->entry_date->toDateString())->toBe('2026-04-02')
        ->and($reversal->lines)->toHaveCount($original->lines->count())
        ->and(payrollGlJournalTotals($reversal)['debit'])->toBe(payrollGlJournalTotals($original)['credit'])
        ->and($attendance->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($overtime->fresh()->is_locked_by_payroll)->toBeFalse();
});

it('membuka kunci cuti tanpa gaji saat pembalikan, tetapi menahan cuti lintas bulan yang masih dibayar run lain', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    $employeeId = $run->items()->firstOrFail()->employee_id;
    $unpaid = LeaveType::factory()->create(['is_paid' => false]);
    $single = LeaveRequest::factory()->create([
        'employee_id' => $employeeId, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-10', 'end_date' => '2026-03-10',
        'status' => LeaveRequest::STATUS_APPROVED, 'is_locked_by_payroll' => true,
    ]);
    $crossMonth = LeaveRequest::factory()->create([
        'employee_id' => $employeeId, 'branch_id' => $branch->id, 'leave_type_id' => $unpaid->id,
        'start_date' => '2026-03-30', 'end_date' => '2026-04-02', 'total_days' => '4.00',
        'status' => LeaveRequest::STATUS_APPROVED, 'is_locked_by_payroll' => true,
    ]);
    $april = payrollRunDraft($branch, 4, ['status' => PayrollRun::STATUS_CALCULATED]);
    payrollGlItem($april, $branch, null, ['employee_id' => $employeeId]);
    payrollGlActor(['hr_payroll.post', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-02', 'reason' => 'Salah input komponen',
    ])->assertOk();

    expect($single->fresh()->is_locked_by_payroll)->toBeFalse()
        ->and($crossMonth->fresh()->is_locked_by_payroll)->toBeTrue();
});

it('menyeimbangkan jurnal run THR dengan gross-up tanpa menggandakan beban gaji', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    // THR 2.000.000 + gross-up 100.000. net = 2.100.000 - 100.000 (PPh 21) = 2.000.000.
    $run = payrollGlRun($branch, [[$branch, null, [
        'base_salary' => '0.00', 'taxable_allowances' => '0.00', 'non_taxable_allowances' => '0.00',
        'overtime_amount' => '0.00', 'thr_bonus_amount' => '2000000.00', 'gross_income' => '2100000.00',
        'gross_up_allowance' => '100000.00', 'pph21_amount' => '100000.00',
        'bpjs_jkk_employer' => '0.00', 'bpjs_jkm_employer' => '0.00', 'bpjs_jkn_employer' => '0.00',
        'bpjs_jht_employer' => '0.00', 'bpjs_jp_employer' => '0.00', 'bpjs_jkn_employee' => '0.00',
        'bpjs_jht_employee' => '0.00', 'bpjs_jp_employee' => '0.00',
        'other_deductions' => '0.00', 'net_pay' => '2000000.00',
    ]]]);
    $run->update(['run_type' => PayrollRun::TYPE_THR]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    $journal = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->journal_entry_id);
    $totals = payrollGlJournalTotals($journal);

    expect(payrollGlJournalNet($journal, $gl['accounts']['52130']))->toBe('2000000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['52110']))->toBe('100000.00')
        ->and($journal->lines->where('account_id', $gl['accounts']['52100']->id))->toHaveCount(0)
        ->and($totals['debit'])->toBe($totals['credit']);
});

it('membalik run paid secara atomik: jurnal pembayaran dan jurnal beban', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk();

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-03', 'reason' => 'Pembayaran dibatalkan',
    ])->assertOk()->assertJsonPath('data.status', 'reversed');

    $run->refresh();
    $paymentReversal = JournalEntry::query()->with('lines')->findOrFail($run->payment_reversal_journal_entry_id);

    expect($run->reversal_journal_entry_id)->not->toBeNull()
        ->and(payrollGlJournalNet($paymentReversal, $gl['bank']))->toBe('7530000.00')
        ->and(payrollGlJournalNet($paymentReversal, $gl['accounts']['21210']))->toBe('-7530000.00')
        ->and(JournalEntry::query()->count())->toBe(4);
});

it('menolak pembalikan pada periode tertutup dan tidak meninggalkan perubahan sebagian', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk();
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $gl['fiscal_year']->id, 'period_year' => 2026, 'period_month' => 5,
        'closing_type' => 'monthly', 'retained_earnings_account_id' => $gl['accounts']['21210']->id,
    ]);

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-05-10', 'reason' => 'Koreksi',
    ])->assertStatus(422);

    expect($run->fresh()->status)->toBe('paid')
        ->and($run->fresh()->reversal_journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(2);
});

it('menolak pembalikan selain dari status posted atau paid', function (string $status) {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]], $status);
    payrollGlActor(['hr_payroll.reverse']);

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-02', 'reason' => 'Koreksi',
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');
})->with(['draft', 'approved', 'reversed', 'cancelled']);

it('menolak input pembalikan yang salah bentuk dengan 422', function (array $payload) {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.reverse']);

    postJson("/api/payroll-runs/{$run->ulid}/reverse", $payload)->assertStatus(422);
})->with([
    'tanpa field' => [[]],
    'tanpa alasan' => [['reversal_date' => '2026-04-02']],
    'alasan kosong' => [['reversal_date' => '2026-04-02', 'reason' => '']],
    'alasan array' => [['reversal_date' => '2026-04-02', 'reason' => ['x']]],
    'alasan bool' => [['reversal_date' => '2026-04-02', 'reason' => true]],
    'tanggal array' => [['reversal_date' => ['2026-04-02'], 'reason' => 'Koreksi']],
    'tanggal salah' => [['reversal_date' => '2026-4-2', 'reason' => 'Koreksi']],
]);

/* -------------------------------------------------------------------------- */
/* Akses */
/* -------------------------------------------------------------------------- */

it('menolak aksi GL tanpa izin granular dengan 403', function (string $action, array $payload) {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor();

    postJson("/api/payroll-runs/{$run->ulid}/{$action}", $payload)->assertForbidden();
})->with([
    'post' => ['post', []],
    'pay' => ['pay', ['payment_date' => '2026-04-01', 'bank_account_id' => 1]],
    'reverse' => ['reverse', ['reversal_date' => '2026-04-01', 'reason' => 'Koreksi']],
]);

it('menyembunyikan run cabang lain dengan 404 sebelum validasi pada semua aksi GL', function (string $action) {
    $gl = payrollGlFixture();
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $run = payrollGlRun($other, [[$other, null, []]]);
    payrollGlActor(['hr_payroll.post', 'hr_payroll.pay', 'hr_payroll.reverse'], $own);

    // Payload sengaja tidak valid: 404 harus menang atas 422 (tanpa oracle lintas cabang).
    postJson("/api/payroll-runs/{$run->ulid}/{$action}", ['payment_date' => ['x'], 'bank_account_id' => true])
        ->assertNotFound();

    expect($run->fresh()->status)->toBe('approved')->and($gl['bank'])->not->toBeNull();
})->with(['post', 'pay', 'reverse']);

it('mengizinkan aksi pada run cabang sendiri untuk pengguna terikat cabang', function () {
    payrollGlFixture();
    $own = Branch::factory()->create();
    $run = payrollGlRun($own, [[$own, null, []]]);
    payrollGlActor(['hr_payroll.post'], $own);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();
});

/* -------------------------------------------------------------------------- */
/* Regresi review PR #1081 */
/* -------------------------------------------------------------------------- */

/**
 * Selisih (debit - kredit) seluruh baris jurnal pada satu cabang.
 */
function payrollGlJournalBranchNet(JournalEntry $journal, int $branchId): string
{
    $net = '0.00';

    foreach ($journal->lines->where('branch_id', $branchId) as $line) {
        $net = bcadd($net, bcsub((string) $line->debit, (string) $line->credit, 2), 2);
    }

    return $net;
}

it('membayar hanya item net pay positif dan cocok dengan CSV transfer bank', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [
        [$branch, null, []],
        // Seimbang: 8.000.000 = net + PPh 21 100.000 + BPJS karyawan 320.000 + potongan lain.
        [$branch, null, ['net_pay' => '0.00', 'other_deductions' => '7580000.00']],
        [$branch, null, ['net_pay' => '-250000.00', 'other_deductions' => '7830000.00']],
    ]);
    payrollGlActor(['hr_payroll.view_sensitive', 'hr_payroll.post', 'hr_payroll.pay']);
    // total_net_pay run = 7.530.000 + 0 - 250.000 = 7.280.000, tetapi yang ditransfer hanya 7.530.000.
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk();

    $payment = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->payment_journal_entry_id);
    $totals = payrollGlJournalTotals($payment);

    expect($run->fresh()->total_net_pay)->toBe('7280000.00')
        ->and($payment->lines)->toHaveCount(2)
        ->and($totals['debit'])->toBe('7530000.00')
        ->and($totals['credit'])->toBe('7530000.00')
        ->and(payrollGlJournalNet($payment, $gl['accounts']['21210']))->toBe('7530000.00')
        ->and(payrollGlJournalNet($payment, $gl['bank']))->toBe('-7530000.00')
        ->and($payment->lines->every(fn ($line) => bccomp((string) $line->debit, '0', 2) >= 0
            && bccomp((string) $line->credit, '0', 2) >= 0))->toBeTrue();
});

it('menolak pembayaran 422 bila tidak ada net pay positif tanpa jurnal 0 / 0', function (string $netPay) {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, [
        'net_pay' => $netPay, 'other_deductions' => bcsub('7580000.00', $netPay, 2),
    ]]]);
    payrollGlActor(['hr_payroll.post', 'hr_payroll.pay']);
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_no_payable_amount');

    expect($run->fresh()->status)->toBe('posted')
        ->and($run->fresh()->payment_journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()->count())->toBe(1);
})->with(['nol' => ['0.00'], 'negatif' => ['-100000.00']]);

it('menolak pembayaran ganda: paid -> pay 422 dan hanya dua jurnal', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay']);
    $payload = ['payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id];

    postJson("/api/payroll-runs/{$run->ulid}/pay", $payload)->assertOk();
    postJson("/api/payroll-runs/{$run->ulid}/pay", $payload)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');

    expect(JournalEntry::query()->count())->toBe(2);
});

it('menolak pembayaran bila run posted sudah memiliki jurnal pembayaran', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    $existing = JournalEntry::query()->firstOrFail();
    $run->update(['payment_journal_entry_id' => $existing->id]);
    payrollGlActor(['hr_payroll.pay']);

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');

    expect(JournalEntry::query()->count())->toBe(1);
});

it('gagal tertutup bila setting akun GL malformed, nol, atau dangling', function (mixed $raw) {
    payrollGlFixture();
    Setting::set('payroll_payable_account_id', $raw);
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_gl_account_not_configured');

    expect($run->fresh()->status)->toBe('approved')->and(JournalEntry::query()->count())->toBe(0);
})->with([
    'sufiks huruf' => ['12abc'],
    'ilmiah' => ['1e3'],
    'nol' => ['0'],
    'negatif' => ['-5'],
    'desimal' => ['1.5'],
    'spasi internal' => ['1 2'],
    'dangling' => ['99999999'],
]);

it('gagal tertutup bila setting akun GL menunjuk akun kelompok (punya anak)', function () {
    $gl = payrollGlFixture();
    Account::factory()->create([
        'coa_version_id' => $gl['accounts']['52100']->coa_version_id, 'parent_id' => $gl['accounts']['52100']->id,
        'code' => '52101', 'type' => 'expense', 'normal_balance' => 'debit', 'is_active' => true,
    ]);
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payroll_gl_account_not_configured');

    expect(JournalEntry::query()->count())->toBe(0);
});

it('menerima setting akun GL bernilai string id dengan spasi tepi', function () {
    $gl = payrollGlFixture();
    Setting::set('payroll_payable_account_id', ' ' . $gl['accounts']['21210']->id . ' ');
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [[$branch, null, []]]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();
});

it('menolak akun bank bertipe non-aset walau is_cash_flow pada /pay', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    $liability = Account::factory()->create([
        'coa_version_id' => $gl['bank']->coa_version_id, 'code' => '21999', 'type' => 'liability',
        'normal_balance' => 'credit', 'is_active' => true, 'is_cash_flow' => true,
    ]);
    payrollGlActor(['hr_payroll.pay']);

    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $liability->id,
    ])->assertStatus(422);

    expect($run->fresh()->status)->toBe('posted');
});

it('memvalidasi ulang akun bank di dalam transaksi aksi pembayaran', function (string $case) {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    $otherCoa = CoaVersion::factory()->create(['fiscal_year_id' => null, 'status' => 'draft']);

    $accountId = match ($case) {
        'non-asset' => Account::factory()->create([
            'coa_version_id' => $gl['bank']->coa_version_id, 'code' => '21998', 'type' => 'liability',
            'normal_balance' => 'credit', 'is_active' => true, 'is_cash_flow' => true,
        ])->id,
        'non-cash' => Account::factory()->create([
            'coa_version_id' => $gl['bank']->coa_version_id, 'code' => '11199', 'type' => 'asset',
            'normal_balance' => 'debit', 'is_active' => true, 'is_cash_flow' => false,
        ])->id,
        'inactive' => Account::factory()->create([
            'coa_version_id' => $gl['bank']->coa_version_id, 'code' => '11198', 'type' => 'asset',
            'normal_balance' => 'debit', 'is_active' => false, 'is_cash_flow' => true,
        ])->id,
        'parent' => (function () use ($gl): int {
            Account::factory()->create([
                'coa_version_id' => $gl['bank']->coa_version_id, 'parent_id' => $gl['bank']->id,
                'code' => '11121', 'type' => 'asset', 'normal_balance' => 'debit', 'is_cash_flow' => true,
            ]);

            return $gl['bank']->id;
        })(),
        'other-coa' => Account::factory()->create([
            'coa_version_id' => $otherCoa->id, 'code' => '11197', 'type' => 'asset',
            'normal_balance' => 'debit', 'is_active' => true, 'is_cash_flow' => true,
        ])->id,
    };

    $call = fn () => app(MarkPayrollPaidAction::class)->execute($run, '2026-04-01', $accountId, 1);

    expect($call)->toThrow(ApiErrorException::class);
    expect($run->fresh()->status)->toBe('posted')->and(JournalEntry::query()->count())->toBe(1);
})->with(['non-asset', 'non-cash', 'inactive', 'parent', 'other-coa']);

it('mengizinkan pembuatan run pengganti dan memposting setelah reversal pada slot yang sama', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.reverse', 'hr_payroll.create']);

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-02', 'reason' => 'Salah input komponen',
    ])->assertOk();

    $response = postJson('/api/payroll-runs', [
        'branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 3, 'run_type' => 'regular',
    ])->assertCreated();
    $replacement = PayrollRun::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    expect($replacement->id)->not->toBe($run->id)
        ->and($replacement->status)->toBe('draft')
        ->and($run->fresh()->status)->toBe('reversed');

    // Run pengganti naik status (approved) lalu diposting ke GL.
    $replacement->update(['status' => PayrollRun::STATUS_APPROVED]);
    payrollGlItem($replacement, $branch, null);
    $replacement->update(['total_net_pay' => '7530000.00', 'employee_count' => 1]);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$replacement->ulid}/post")->assertOk()->assertJsonPath('data.status', 'posted');

    expect(JournalEntry::query()->count())->toBe(3);
});

it('mengizinkan pembuatan run pengganti setelah run dibatalkan, tetapi menolak run aktif ganda', function () {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollRunDraft($branch, 3);
    payrollGlActor(['hr_payroll.create', 'hr_payroll.edit']);
    $payload = ['branch_id' => $branch->id, 'period_year' => 2026, 'period_month' => 3, 'run_type' => 'regular'];

    postJson('/api/payroll-runs', $payload)->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_duplicate');

    postJson("/api/payroll-runs/{$run->ulid}/cancel")->assertOk();
    postJson('/api/payroll-runs', $payload)->assertCreated();
    postJson('/api/payroll-runs', $payload)->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_duplicate');
});

it('menjaga unique index active_slot_key terhadap run aktif ganda di tingkat basis data', function () {
    $branch = Branch::factory()->create();
    payrollRunDraft($branch, 3);

    expect(fn () => payrollRunDraft($branch, 3))->toThrow(UniqueConstraintViolationException::class);

    payrollRunDraft($branch, 4, ['status' => PayrollRun::STATUS_REVERSED]);
    payrollRunDraft($branch, 4, ['status' => PayrollRun::STATUS_REVERSED]);
    payrollRunDraft($branch, 4, ['status' => PayrollRun::STATUS_CANCELLED]);

    expect(PayrollRun::query()->where('period_month', 4)->count())->toBe(3)
        ->and(PayrollRun::query()->where('period_month', 4)->whereNotNull('active_slot_key')->count())->toBe(0);
});

it('membalik run lintas cabang 1999-IBC hingga netto 0.00 per cabang dan per jurnal', function () {
    $gl = payrollGlFixture();
    $runBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $run = payrollGlRun($runBranch, [[$runBranch, null, []], [$otherBranch, null, []]]);
    payrollGlActor(['hr_payroll.post', 'hr_payroll.pay', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();
    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk();

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-03', 'reason' => 'Koreksi lintas cabang',
    ])->assertOk();

    $run->refresh();
    $journals = JournalEntry::query()->with('lines')->whereIn('id', [
        $run->journal_entry_id, $run->payment_journal_entry_id,
        $run->reversal_journal_entry_id, $run->payment_reversal_journal_entry_id,
    ])->get();
    $clearing = Account::query()->where('code', InterBranchClearingService::CLEARING_CODE)->firstOrFail();

    expect($journals)->toHaveCount(4);

    foreach ($journals as $journal) {
        $totals = payrollGlJournalTotals($journal);
        expect(bccomp($totals['debit'], $totals['credit'], 2))->toBe(0);
    }

    foreach ([$runBranch->id, $otherBranch->id] as $branchId) {
        $net = '0.00';
        foreach ($journals as $journal) {
            $net = bcadd($net, payrollGlJournalBranchNet($journal, $branchId), 2);
        }
        expect($net)->toBe('0.00');
    }

    $clearingNet = '0.00';
    foreach ($journals as $journal) {
        $clearingNet = bcadd($clearingNet, payrollGlJournalNet($journal, $clearing), 2);
    }

    expect($clearingNet)->toBe('0.00');
});

it('menyeimbangkan jurnal Desember dengan PPh 21 positif dan negatif dalam satu run', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlRun($branch, [
        [$branch, null, []],
        [$branch, null, ['pph21_amount' => '-300000.00', 'other_deductions' => '0.00', 'net_pay' => '7980000.00']],
    ], month: 12);
    payrollGlActor(['hr_payroll.post']);

    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk();

    $journal = JournalEntry::query()->with('lines')->findOrFail($run->fresh()->journal_entry_id);
    $totals = payrollGlJournalTotals($journal);

    // 21220: kredit 100.000 (karyawan A) dikompensasi debit 300.000 (restitusi karyawan B) = debit netto 200.000.
    expect(payrollGlJournalNet($journal, $gl['accounts']['21220']))->toBe('200000.00')
        ->and(payrollGlJournalNet($journal, $gl['accounts']['21210']))->toBe('-15560000.00')
        ->and($totals['debit'])->toBe($totals['credit'])
        ->and($journal->lines->every(fn ($line) => bccomp((string) $line->debit, '0', 2) >= 0
            && bccomp((string) $line->credit, '0', 2) >= 0))->toBeTrue();
});

it('menolak pembalikan dengan tanggal lebih awal dari jurnal asli', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-10', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk();

    // Jurnal accrual 2026-03-31; jurnal pembayaran 2026-04-10: pembalikan 2026-04-05 lebih awal dari pembayaran.
    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-05', 'reason' => 'Koreksi',
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_reversal_date_before_original');

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-03-30', 'reason' => 'Koreksi',
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_reversal_date_before_original');

    expect($run->fresh()->status)->toBe('paid')->and(JournalEntry::query()->count())->toBe(2);
});

it('menolak pembalikan 422 bila id jurnal hilang atau pembalik sudah terisi', function (array $override) {
    payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    $run->update($override === ['journal_entry_id' => null] ? $override : array_map(
        fn () => JournalEntry::query()->firstOrFail()->id,
        $override,
    ));
    payrollGlActor(['hr_payroll.reverse']);

    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-02', 'reason' => 'Koreksi',
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.payroll_run_invalid_status');

    expect($run->fresh()->status)->toBe('posted')->and(JournalEntry::query()->count())->toBe(1);
})->with([
    'tanpa jurnal' => [['journal_entry_id' => null]],
    'pembalik terisi' => [['reversal_journal_entry_id' => 1]],
    'pembalik pembayaran terisi' => [['payment_reversal_journal_entry_id' => 1]],
]);

it('mengekspos relasi Eloquent jurnal, bank, dan aktor pada payroll run', function () {
    $gl = payrollGlFixture();
    $branch = Branch::factory()->create();
    $run = payrollGlPostedRunFor($branch);
    payrollGlActor(['hr_payroll.pay', 'hr_payroll.reverse']);
    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-04-01', 'bank_account_id' => $gl['bank']->id,
    ])->assertOk();
    postJson("/api/payroll-runs/{$run->ulid}/reverse", [
        'reversal_date' => '2026-04-03', 'reason' => 'Koreksi',
    ])->assertOk();

    $run = PayrollRun::query()->findOrFail($run->id);

    expect($run->journalEntry?->id)->toBe($run->journal_entry_id)
        ->and($run->paymentJournalEntry?->id)->toBe($run->payment_journal_entry_id)
        ->and($run->reversalJournalEntry?->id)->toBe($run->reversal_journal_entry_id)
        ->and($run->paymentReversalJournalEntry?->id)->toBe($run->payment_reversal_journal_entry_id)
        ->and($run->paymentBankAccount?->id)->toBe($gl['bank']->id)
        ->and($run->poster?->id)->toBe($run->posted_by)
        ->and($run->payer?->id)->toBe($run->paid_by)
        ->and($run->reverser?->id)->toBe($run->reversed_by);
});

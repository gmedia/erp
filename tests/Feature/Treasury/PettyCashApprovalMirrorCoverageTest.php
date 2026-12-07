<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Actions\PettyCash\UpdatePettyCashTransactionAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Exceptions\ApiErrorException;
use App\Listeners\MirrorPettyCashApprovalStatus;
use App\Models\Account;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('treasury');

/**
 * Cakupan tes: update parsial + promosi bukti (B4), SoD langsung di ApproveApprovalRequestAction,
 * dan listener MirrorPettyCashApprovalStatus (final-approve & reject). Mandiri per test.
 */
beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');

    $this->seed(CoaSeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    FiscalYear::query()->firstOrCreate(
        ['name' => '2026'],
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open'],
    );

    $this->branch = Branch::factory()->create();
    $this->cashAccount = Account::query()->where('coa_version_id', $coa->id)->where('code', '11120')->firstOrFail();
    $this->expenseAccount = Account::query()->where('coa_version_id', $coa->id)->where('code', '52000')->firstOrFail();

    $this->creator = mirrorUser(['petty_cash', 'petty_cash.create', 'petty_cash.edit', 'petty_cash.post']);
    $this->approver = mirrorUser(['petty_cash', 'petty_cash.post']);

    $this->fund = PettyCashFund::factory()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'gl_account_id' => $this->cashAccount->id,
        'imprest_limit' => '5000000.00',
        'current_balance' => '0.00',
    ]);

    $this->transaction = PettyCashTransaction::factory()->create([
        'petty_cash_fund_id' => $this->fund->id,
        'branch_id' => $this->branch->id,
        'company_id' => $this->branch->company_id,
        'created_by' => $this->creator->id,
        'type' => 'opening',
        'status' => PettyCashTransaction::STATUS_DRAFT,
        'amount' => '1000.00',
        'counterpart_account_id' => $this->expenseAccount->id,
        'receipt_path' => null,
    ]);
});

/**
 * Pengguna dengan izin tertentu yang terikat ke cabang uji lewat Employment aktif.
 *
 * @param  list<string>  $permissions
 */
function mirrorUser(array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => test()->branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * Token chunk upload completed milik $owner untuk purpose petty_cash_voucher.
 */
function mirrorReceipt(User $owner): string
{
    $upload = ChunkedUpload::factory()->completed('application/pdf')->create([
        'user_id' => $owner->id,
        'purpose' => 'petty_cash_voucher',
        'original_name' => 'kwitansi-parkir.pdf',
    ]);

    Storage::disk('local')->put($upload->stored_path, '%PDF-1.4 kwitansi');

    return (string) $upload->id;
}

/**
 * Approval request + satu step untuk transaksi uji. Step dipegang $approverUser.
 */
function mirrorApprovalFor(PettyCashTransaction $transaction, User $submitter, User $approverUser): ApprovalRequest
{
    $flowStep = ApprovalFlowStep::factory()->create([
        'approver_type' => 'user',
        'approver_user_id' => $approverUser->id,
    ]);

    $request = ApprovalRequest::factory()->create([
        'approvable_type' => PettyCashTransaction::class,
        'approvable_id' => $transaction->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => $submitter->id,
    ]);

    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return $request;
}

// --- B4: update parsial dengan receipt_upload_id -----------------------------

test('partial update promotes the receipt upload and persists receipt_path', function () {
    Sanctum::actingAs($this->creator, ['*']);

    $token = mirrorReceipt($this->creator);

    putJson("/api/petty-cash-transactions/{$this->transaction->ulid}", [
        'description' => 'Parkir kantor diperbarui',
        'receipt_upload_id' => $token,
    ])->assertOk()->assertJsonPath('data.description', 'Parkir kantor diperbarui');

    $receiptPath = PettyCashTransaction::query()->whereKey($this->transaction->id)->value('receipt_path');
    expect($receiptPath)->toStartWith('treasury/petty-cash-vouchers/');
    Storage::disk(PromoteChunkedUploadAction::diskFor('petty_cash_voucher'))->assertExists($receiptPath);
});

test('update action refuses to change a transaction that is no longer draft', function () {
    $this->transaction->update(['status' => PettyCashTransaction::STATUS_POSTED]);

    expect(fn () => app(UpdatePettyCashTransactionAction::class)
        ->execute($this->transaction, ['description' => 'Tidak boleh berubah']))
        ->toThrow(ApiErrorException::class);

    expect($this->transaction->fresh()->description)->not->toBe('Tidak boleh berubah');
});

// --- SoD langsung di ApproveApprovalRequestAction -----------------------------

test('approve action refuses the submitter with 403 treasury.self_approval_forbidden', function () {
    // Pembuat juga ada sebagai approver step: SoD harus menolak di dalam transaksi.
    $request = mirrorApprovalFor($this->transaction, $this->creator, $this->creator);
    $step = $request->steps()->firstOrFail();

    try {
        app(ApproveApprovalRequestAction::class)->execute($request, $step, $this->creator->id, null);
        $this->fail('Expected self-approval to be forbidden.');
    } catch (ApiErrorException $e) {
        expect($e->getStatusCode())->toBe(403);
        expect($e->errorCode)->toBe('treasury.self_approval_forbidden');
    }

    expect($step->fresh()->status)->toBe('pending');
});

// --- Listener MirrorPettyCashApprovalStatus ----------------------------------

test('final approval mirrors approver into approved_by on the draft', function () {
    $listener = app(MirrorPettyCashApprovalStatus::class);
    $request = mirrorApprovalFor($this->transaction, $this->creator, $this->approver);

    $listener->handle(new ApprovalRequestApproved($request, $this->approver->id, true));

    expect($this->transaction->fresh()->approved_by)->toBe($this->approver->id);
    expect($this->transaction->fresh()->status)->toBe(PettyCashTransaction::STATUS_DRAFT);
});

test('intermediate approval does not mirror approved_by', function () {
    $listener = app(MirrorPettyCashApprovalStatus::class);
    $request = mirrorApprovalFor($this->transaction, $this->creator, $this->approver);

    $listener->handle(new ApprovalRequestApproved($request, $this->approver->id, false));

    expect($this->transaction->fresh()->approved_by)->toBeNull();
});

test('rejection leaves the draft in draft status without setting approved_by', function () {
    $listener = app(MirrorPettyCashApprovalStatus::class);
    $request = mirrorApprovalFor($this->transaction, $this->creator, $this->approver);

    $listener->handle(new ApprovalRequestRejected($request, $this->approver->id, 'Nominal tidak sesuai'));

    $fresh = $this->transaction->fresh();
    expect($fresh->status)->toBe(PettyCashTransaction::STATUS_DRAFT);
    expect($fresh->approved_by)->toBeNull();
});

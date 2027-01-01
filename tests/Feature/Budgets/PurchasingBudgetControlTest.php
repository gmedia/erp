<?php

use App\Models\Account;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Pipeline;
use App\Models\PipelineState;
use App\Models\PipelineTransition;
use App\Models\PipelineTransitionAction;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Budget\BudgetCommitmentChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('budgets', 'purchasing-budget-control');

const PBC_PERMISSIONS = [
    'company',
    'company.edit',
    'budget',
    'purchase_request',
    'purchase_request.create',
    'purchase_request.edit',
    'purchase_order',
    'purchase_order.create',
    'purchase_order.edit',
    'pipeline',
];

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_OFF]);
    $this->companyB = Company::factory()->create(['budget_control_mode' => Company::BUDGET_CONTROL_OFF]);

    $this->fiscalYear = FiscalYear::factory()->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $this->expenseAccount = Account::factory()->create(['type' => 'expense', 'code' => '51901', 'name' => 'Office Supplies']);
    $this->otherExpenseAccount = Account::factory()->create(['type' => 'expense', 'code' => '51902', 'name' => 'Utilities']);
    $this->revenueAccount = Account::factory()->create(['type' => 'revenue', 'code' => '41901', 'name' => 'Service Revenue']);

    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
    $this->department = Department::factory()->create();
    $this->warehouseA = Warehouse::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => $this->branchA->id]);
    $this->warehouseB = Warehouse::factory()->create(['company_id' => $this->companyB->id, 'branch_id' => $this->branchB->id]);
    $this->supplierA = Supplier::factory()->create(['company_id' => $this->companyA->id]);
    $this->supplierB = Supplier::factory()->create(['company_id' => $this->companyB->id]);
    $this->productA = Product::factory()->create(['company_id' => $this->companyA->id]);
    $this->productB = Product::factory()->create(['company_id' => $this->companyB->id]);
    $this->unit = Unit::factory()->create();

    $this->userA = createCompanyUser($this->companyA, PBC_PERMISSIONS);
    $this->userB = createCompanyUser($this->companyB, PBC_PERMISSIONS);
});

/**
 * @return array{budget: Budget, line: BudgetLine}
 */
function pbcCreateActiveBudget(
    Company $company,
    FiscalYear $fiscalYear,
    Account $account,
    string $allocatedAmount,
    string $status = 'approved',
    string $periodStart = '2026-01-01',
    string $periodEnd = '2026-12-31',
): array {
    $budget = Budget::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'status' => $status,
        'total_amount' => $allocatedAmount,
        'approved_by' => $status === 'draft' ? null : User::factory()->create()->id,
        'approved_at' => $status === 'draft' ? null : now(),
    ]);

    $line = BudgetLine::factory()->create([
        'budget_id' => $budget->id,
        'account_id' => $account->id,
        'period_start' => $periodStart,
        'period_end' => $periodEnd,
        'allocated_amount' => $allocatedAmount,
    ]);

    return ['budget' => $budget, 'line' => $line];
}

function pbcPostJournalExpense(Company $company, FiscalYear $fiscalYear, Account $account, string $amount, string $entryDate = '2026-03-10'): void
{
    $entry = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_date' => $entryDate,
        'status' => 'posted',
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $entry->id,
        'account_id' => $account->id,
        'debit' => $amount,
        'credit' => '0.00',
    ]);
}

/**
 * @return array{pr_submit: PipelineTransition, po_submit: PipelineTransition, approver: User}
 */
function pbcSetUpApprovalPipelines(): array
{
    $approver = User::factory()->create();

    $prPipeline = Pipeline::factory()->create([
        'code' => 'pr_lifecycle',
        'entity_type' => PurchaseRequest::class,
        'is_active' => true,
    ]);
    $prDraft = PipelineState::factory()->create(['pipeline_id' => $prPipeline->id, 'code' => 'draft', 'type' => 'initial', 'sort_order' => 0]);
    $prPending = PipelineState::factory()->create(['pipeline_id' => $prPipeline->id, 'code' => 'pending_approval', 'type' => 'intermediate', 'sort_order' => 10]);
    PipelineState::factory()->create(['pipeline_id' => $prPipeline->id, 'code' => 'approved', 'type' => 'intermediate', 'sort_order' => 20]);
    $prSubmit = PipelineTransition::factory()->create([
        'pipeline_id' => $prPipeline->id,
        'from_state_id' => $prDraft->id,
        'to_state_id' => $prPending->id,
        'name' => 'Submit',
        'code' => 'submit',
        'required_permission' => null,
    ]);
    PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $prSubmit->id,
        'action_type' => 'trigger_approval',
        'execution_order' => 5,
        'config' => ['flow_code' => 'purchase_request_default'],
    ]);
    PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $prSubmit->id,
        'action_type' => 'update_field',
        'execution_order' => 10,
        'config' => ['field' => 'status', 'value' => 'pending_approval'],
    ]);
    $prFlow = ApprovalFlow::factory()->create([
        'approvable_type' => PurchaseRequest::class,
        'code' => 'purchase_request_default',
        'is_active' => true,
        'conditions' => null,
    ]);
    ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $prFlow->id,
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    $poPipeline = Pipeline::factory()->create([
        'code' => 'po_lifecycle',
        'entity_type' => PurchaseOrder::class,
        'is_active' => true,
    ]);
    $poDraft = PipelineState::factory()->create(['pipeline_id' => $poPipeline->id, 'code' => 'draft', 'type' => 'initial', 'sort_order' => 0]);
    $poPending = PipelineState::factory()->create(['pipeline_id' => $poPipeline->id, 'code' => 'pending_approval', 'type' => 'intermediate', 'sort_order' => 10]);
    PipelineState::factory()->create(['pipeline_id' => $poPipeline->id, 'code' => 'confirmed', 'type' => 'intermediate', 'sort_order' => 20]);
    $poSubmit = PipelineTransition::factory()->create([
        'pipeline_id' => $poPipeline->id,
        'from_state_id' => $poDraft->id,
        'to_state_id' => $poPending->id,
        'name' => 'Submit',
        'code' => 'submit',
        'required_permission' => null,
    ]);
    PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $poSubmit->id,
        'action_type' => 'trigger_approval',
        'execution_order' => 5,
        'config' => ['flow_code' => 'purchase_order_default'],
    ]);
    PipelineTransitionAction::factory()->create([
        'pipeline_transition_id' => $poSubmit->id,
        'action_type' => 'update_field',
        'execution_order' => 10,
        'config' => ['field' => 'status', 'value' => 'pending_approval'],
    ]);
    $poFlow = ApprovalFlow::factory()->create([
        'approvable_type' => PurchaseOrder::class,
        'code' => 'purchase_order_default',
        'is_active' => true,
        'conditions' => null,
    ]);
    ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $poFlow->id,
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    return ['pr_submit' => $prSubmit, 'po_submit' => $poSubmit, 'approver' => $approver];
}

/**
 * @return array<string, mixed>
 */
function pbcPrPayload(Branch $branch, Department $department, Product $product, Unit $unit, float $qty, float $unitPrice, string $date = '2026-03-15'): array
{
    return [
        'branch_id' => $branch->id,
        'department_id' => $department->id,
        'request_date' => $date,
        'priority' => 'normal',
        'status' => 'draft',
        'items' => [[
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'quantity' => $qty,
            'estimated_unit_price' => $unitPrice,
        ]],
    ];
}

/**
 * @return array<string, mixed>
 */
function pbcPoPayload(Supplier $supplier, Warehouse $warehouse, Product $product, Unit $unit, float $qty, float $unitPrice, ?int $prItemId = null, string $date = '2026-03-15'): array
{
    return [
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => $date,
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [[
            'purchase_request_item_id' => $prItemId,
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'discount_percent' => 0,
            'tax_percent' => 0,
        ]],
    ];
}

test('company budget_control_mode defaults to off and validates allowed values', function () {
    Sanctum::actingAs($this->userA, ['*']);

    putJson("/api/companies/{$this->companyA->ulid}", ['budget_control_mode' => 'warn'])
        ->assertOk()
        ->assertJsonPath('data.budget_control_mode', 'warn');

    putJson("/api/companies/{$this->companyA->ulid}", ['budget_control_mode' => 'block'])
        ->assertOk()
        ->assertJsonPath('data.budget_control_mode', 'block');

    putJson("/api/companies/{$this->companyA->ulid}", ['budget_control_mode' => 'invalid'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['budget_control_mode']);

    expect($this->companyB->refresh()->budget_control_mode)->toBe('off');
});

test('mode off allows over-budget PR and PO with no warnings', function () {
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '1000.00');
    Sanctum::actingAs($this->userA, ['*']);

    $prResponse = postJson('/api/purchase-requests', pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 2, 1000))
        ->assertCreated();
    expect($prResponse->json())->not->toHaveKey('budget_warnings');

    $poResponse = postJson('/api/purchase-orders', pbcPoPayload($this->supplierA, $this->warehouseA, $this->productA, $this->unit, 2, 1000))
        ->assertCreated();
    expect($poResponse->json())->not->toHaveKey('budget_warnings');
});

test('mode warn allows over-budget PR and PO and returns structured budget_warnings', function () {
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_WARN]);
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '1000.00');
    // Revenue line must NOT expand purchasing spending budget pool.
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->revenueAccount, '99999.00');
    pbcPostJournalExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '600.00');

    Sanctum::actingAs($this->userA, ['*']);

    $prResponse = postJson('/api/purchase-requests', pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 1, 550))
        ->assertCreated()
        ->assertJsonPath('budget_warnings.0.budget_amount', '1000.00')
        ->assertJsonPath('budget_warnings.0.actual_spent', '600.00')
        ->assertJsonPath('budget_warnings.0.open_commitments', '0.00')
        ->assertJsonPath('budget_warnings.0.candidate_amount', '550.00')
        ->assertJsonPath('budget_warnings.0.projected_total', '1150.00')
        ->assertJsonPath('budget_warnings.0.remaining_amount', '400.00')
        ->assertJsonPath('budget_warnings.0.exceeded_amount', '150.00');

    expect($prResponse->json('budget_warnings.0.exceeded'))->toBeTrue();

    $poResponse = postJson('/api/purchase-orders', pbcPoPayload($this->supplierA, $this->warehouseA, $this->productA, $this->unit, 1, 450))
        ->assertCreated()
        ->assertJsonPath('budget_warnings.0.budget_amount', '1000.00')
        ->assertJsonPath('budget_warnings.0.actual_spent', '600.00')
        ->assertJsonPath('budget_warnings.0.candidate_amount', '450.00')
        ->assertJsonPath('budget_warnings.0.projected_total', '1050.00')
        ->assertJsonPath('budget_warnings.0.exceeded_amount', '50.00');

    expect($poResponse->json('data.grand_total'))->toBe('450.00');
});

test('mode block rejects over-budget PR and PO create and update with 422 budget.exceeded and rolls back', function () {
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_BLOCK]);
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '1000.00');
    // Draft budgets must be ignored.
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->otherExpenseAccount, '5000.00', 'draft');

    Sanctum::actingAs($this->userA, ['*']);

    postJson('/api/purchase-requests', pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 1, 1001))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect(PurchaseRequest::query()->count())->toBe(0);

    $prUlid = postJson('/api/purchase-requests', pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 1, 900))
        ->assertCreated()
        ->json('data.ulid');

    putJson("/api/purchase-requests/{$prUlid}", pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 1, 1200))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect((string) PurchaseRequest::query()->where('ulid', $prUlid)->value('estimated_amount'))->toBe('900.00');

    postJson('/api/purchase-orders', pbcPoPayload($this->supplierA, $this->warehouseA, $this->productA, $this->unit, 1, 1200))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect(PurchaseOrder::query()->count())->toBe(0);

    $poUlid = postJson('/api/purchase-orders', pbcPoPayload($this->supplierA, $this->warehouseA, $this->productA, $this->unit, 1, 800))
        ->assertCreated()
        ->json('data.ulid');

    putJson("/api/purchase-orders/{$poUlid}", pbcPoPayload($this->supplierA, $this->warehouseA, $this->productA, $this->unit, 1, 1100))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect((string) PurchaseOrder::query()->where('ulid', $poUlid)->value('grand_total'))->toBe('800.00');
});

test('mode block rejects over-budget PR and PO on pipeline submit and final approval', function () {
    $setup = pbcSetUpApprovalPipelines();
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_BLOCK]);
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '1000.00');

    $pr = PurchaseRequest::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'request_date' => '2026-03-15',
        'status' => 'draft',
        'estimated_amount' => '1200.00',
    ]);
    $po = PurchaseOrder::factory()->create([
        'company_id' => $this->companyA->id,
        'supplier_id' => $this->supplierA->id,
        'warehouse_id' => $this->warehouseA->id,
        'order_date' => '2026-03-15',
        'status' => 'draft',
        'grand_total' => '1200.00',
        'base_grand_total' => '1200.00',
        'exchange_rate' => '1.000000',
    ]);

    Sanctum::actingAs($this->userA, ['*']);

    postJson("/api/entity-states/purchase_request/{$pr->id}/transition", ['transition_id' => $setup['pr_submit']->id])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect($pr->refresh()->status)->toBe('draft');

    postJson("/api/entity-states/purchase_order/{$po->id}/transition", ['transition_id' => $setup['po_submit']->id])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect($po->refresh()->status)->toBe('draft');

    // Submit while within budget, then spend the budget before final approval.
    $pr->update(['estimated_amount' => '800.00']);
    $po->update(['grand_total' => '200.00', 'base_grand_total' => '200.00']);

    postJson("/api/entity-states/purchase_request/{$pr->id}/transition", ['transition_id' => $setup['pr_submit']->id])->assertOk();
    postJson("/api/entity-states/purchase_order/{$po->id}/transition", ['transition_id' => $setup['po_submit']->id])->assertOk();

    pbcPostJournalExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '500.00');

    $prApproval = ApprovalRequest::query()->where('approvable_type', PurchaseRequest::class)->where('approvable_id', $pr->id)->firstOrFail();
    $poApproval = ApprovalRequest::query()->where('approvable_type', PurchaseOrder::class)->where('approvable_id', $po->id)->firstOrFail();

    Sanctum::actingAs($setup['approver'], ['*']);

    postJson("/api/my-approvals/{$prApproval->ulid}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect($pr->refresh()->status)->toBe('pending_approval');

    postJson("/api/my-approvals/{$poApproval->ulid}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');
    expect($po->refresh()->status)->toBe('pending_approval');
});

test('PR to PO conversion does not double-count commitment including partial conversion', function () {
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_BLOCK]);
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '1000.00');

    $pr = PurchaseRequest::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'request_date' => '2026-03-10',
        'status' => 'approved',
        'estimated_amount' => '1000.00',
    ]);
    $prItem = PurchaseRequestItem::factory()->create([
        'purchase_request_id' => $pr->id,
        'product_id' => $this->productA->id,
        'unit_id' => $this->unit->id,
        'quantity' => '10.00',
        'quantity_ordered' => '0.00',
        'estimated_unit_price' => '100.00',
        'estimated_total' => '1000.00',
    ]);

    Sanctum::actingAs($this->userA, ['*']);

    // Full conversion of PR (10 x 100 = 1000) into PO must succeed against 1000 budget.
    $poResponse = postJson('/api/purchase-orders', pbcPoPayload($this->supplierA, $this->warehouseA, $this->productA, $this->unit, 10, 100, $prItem->id))
        ->assertCreated();
    expect($poResponse->json('data.grand_total'))->toBe('1000.00');

    // Partial conversion check: confirmed PO for 6 units leaves 4 PR units (400) + 6 PO units (600) = 1000.
    $partialPo = PurchaseOrder::query()->where('ulid', $poResponse->json('data.ulid'))->firstOrFail();
    $partialPo->update(['status' => 'confirmed', 'grand_total' => '600.00', 'base_grand_total' => '600.00']);
    $partialPo->items()->update(['quantity' => '6.00', 'line_total' => '600.00']);

    $check = app(BudgetCommitmentChecker::class)->check(
        companyId: $this->companyA->id,
        branchId: $this->branchA->id,
        departmentId: null,
        date: '2026-03-15',
        candidateLines: [['amount' => '100.00']],
    );

    expect($check['summary']['open_commitments'])->toBe('1000.00')
        ->and($check['summary']['projected_total'])->toBe('1100.00')
        ->and($check['summary']['exceeded_amount'])->toBe('100.00')
        ->and($check['exceeded'])->toBeTrue();
});

test('billed PO items are deducted from open commitments to avoid double-counting journal actuals', function () {
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '1000.00');
    pbcPostJournalExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '600.00');

    $po = PurchaseOrder::factory()->create([
        'company_id' => $this->companyA->id,
        'supplier_id' => $this->supplierA->id,
        'warehouse_id' => $this->warehouseA->id,
        'order_date' => '2026-03-10',
        'status' => 'partially_received',
        'grand_total' => '1000.00',
        'base_grand_total' => '1000.00',
        'exchange_rate' => '1.000000',
    ]);
    $poItem = PurchaseOrderItem::factory()->create([
        'purchase_order_id' => $po->id,
        'product_id' => $this->productA->id,
        'unit_id' => $this->unit->id,
        'quantity' => '10.00',
        'unit_price' => '100.00',
        'line_total' => '1000.00',
    ]);

    $bill = SupplierBill::factory()->create([
        'company_id' => $this->companyA->id,
        'supplier_id' => $this->supplierA->id,
        'branch_id' => $this->branchA->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'purchase_order_id' => $po->id,
        'status' => 'confirmed',
        'bill_date' => '2026-03-12',
        'grand_total' => '600.00',
        'base_grand_total' => '600.00',
    ]);
    SupplierBillItem::factory()->create([
        'supplier_bill_id' => $bill->id,
        'purchase_order_item_id' => $poItem->id,
        'account_id' => $this->expenseAccount->id,
        'quantity' => '6.00',
        'unit_price' => '100.00',
        'line_total' => '600.00',
    ]);

    $check = app(BudgetCommitmentChecker::class)->check(
        companyId: $this->companyA->id,
        branchId: $this->branchA->id,
        departmentId: null,
        date: '2026-03-15',
        candidateLines: [['amount' => '0.00']],
    );

    expect($check['summary']['actual_spent'])->toBe('600.00')
        ->and($check['summary']['open_commitments'])->toBe('400.00')
        ->and($check['summary']['projected_total'])->toBe('1000.00')
        ->and($check['exceeded'])->toBeFalse();
});

test('overlapping budgets for the same account do not double-count journal actuals', function () {
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '600.00', 'approved', '2026-01-01', '2026-06-30');
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '400.00', 'locked', '2026-03-01', '2026-09-30');
    pbcPostJournalExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '350.00', '2026-03-15');

    $check = app(BudgetCommitmentChecker::class)->check(
        companyId: $this->companyA->id,
        branchId: null,
        departmentId: null,
        date: '2026-03-15',
        candidateLines: [['amount' => '100.00']],
    );

    expect($check['summary']['budget_amount'])->toBe('1000.00')
        ->and($check['summary']['actual_spent'])->toBe('350.00')
        ->and($check['summary']['projected_total'])->toBe('450.00')
        ->and($check['exceeded'])->toBeFalse();
});

test('multi-company isolation: company A block does not affect company B off or cross-read budgets', function () {
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_BLOCK]);
    $this->companyB->update(['budget_control_mode' => Company::BUDGET_CONTROL_OFF]);
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '500.00');
    pbcCreateActiveBudget($this->companyB, $this->fiscalYear, $this->expenseAccount, '500.00');
    pbcPostJournalExpense($this->companyB, $this->fiscalYear, $this->expenseAccount, '9999.00');

    // Company A is blocked by its own 500 budget (unaffected by Company B's 9999 journal actual).
    Sanctum::actingAs($this->userA, ['*']);
    postJson('/api/purchase-requests', pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 1, 600))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'budget.exceeded');

    postJson('/api/purchase-requests', pbcPrPayload($this->branchA, $this->department, $this->productA, $this->unit, 1, 400))
        ->assertCreated();

    // Company B is off, so over-budget PR & PO succeed without warnings.
    Sanctum::actingAs($this->userB, ['*']);
    $prB = postJson('/api/purchase-requests', pbcPrPayload($this->branchB, $this->department, $this->productB, $this->unit, 1, 2000))
        ->assertCreated();
    expect($prB->json())->not->toHaveKey('budget_warnings');

    $poB = postJson('/api/purchase-orders', pbcPoPayload($this->supplierB, $this->warehouseB, $this->productB, $this->unit, 1, 2000))
        ->assertCreated();
    expect($poB->json())->not->toHaveKey('budget_warnings');

    // Company A cannot pass Company B's branch or PR into check-commitment.
    Sanctum::actingAs($this->userA, ['*']);
    postJson('/api/budgets/check-commitment', [
        'date' => '2026-03-15',
        'branch_id' => $this->branchB->id,
        'lines' => [['amount' => 100]],
    ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('check-commitment endpoint enforces permissions and supports per-account checks', function () {
    $this->companyA->update(['budget_control_mode' => Company::BUDGET_CONTROL_WARN]);
    pbcCreateActiveBudget($this->companyA, $this->fiscalYear, $this->expenseAccount, '500.00');
    pbcPostJournalExpense($this->companyA, $this->fiscalYear, $this->expenseAccount, '300.00');
    PurchaseRequest::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'request_date' => '2026-03-15',
        'status' => 'approved',
        'estimated_amount' => '400.00',
    ]);

    Sanctum::actingAs(createCompanyUser($this->companyA, []), ['*']);
    postJson('/api/budgets/check-commitment', [
        'date' => '2026-03-15',
        'lines' => [['amount' => 100]],
    ])->assertForbidden()->assertJsonPath('error_code', 'permission.denied');

    Sanctum::actingAs(createCompanyUser($this->companyA, ['purchase_request']), ['*']);
    postJson('/api/budgets/check-commitment', [
        'date' => '2026-03-15',
        'lines' => [['account_id' => $this->expenseAccount->id, 'amount' => 250]],
    ])
        ->assertOk()
        ->assertJsonPath('data.exceeded', true)
        ->assertJsonPath('data.summary.scope', 'account')
        ->assertJsonPath('data.summary.open_commitments', '0.00')
        ->assertJsonPath('data.summary.projected_total', '550.00')
        ->assertJsonPath('budget_warnings.0.exceeded_amount', '50.00');
});

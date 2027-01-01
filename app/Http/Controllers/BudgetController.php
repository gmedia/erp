<?php

namespace App\Http\Controllers;

use App\Actions\Budgets\StoreBudgetAction;
use App\Actions\Budgets\UpdateBudgetAction;
use App\Domain\Budgets\BudgetFilterService;
use App\Exceptions\ApiErrorException;
use App\Exports\BudgetExport;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\Budgets\CheckBudgetCommitmentRequest;
use App\Http\Requests\Budgets\IndexBudgetRequest;
use App\Http\Requests\Budgets\StoreBudgetRequest;
use App\Http\Requests\Budgets\UpdateBudgetRequest;
use App\Http\Resources\Budgets\BudgetCollection;
use App\Http\Resources\Budgets\BudgetResource;
use App\Models\Budget;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Services\Budget\BudgetCommitmentChecker;
use App\Support\Company\CompanyQueryScope;
use App\Support\ExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class BudgetController extends Controller
{
    use LoadsResourceRelations;
    use ResolvesCompanyScope;
    use StoresItemsInTransaction;

    public function __construct(
        private BudgetFilterService $filterService,
    ) {}

    public function index(IndexBudgetRequest $request): JsonResponse
    {
        $query = Budget::query()->with(['fiscalYear', 'creator', 'lines.account']);
        CompanyQueryScope::apply($query, $this->activeCompanyId($request));

        if ($request->filled('search')) {
            $this->filterService->applySearch(
                $query,
                $request->string('search')->toString(),
                ['name', 'description'],
            );
        }

        $this->filterService->applyAdvancedFilters($query, [
            'fiscal_year_id' => $request->get('fiscal_year_id'),
            'budget_type' => $request->get('budget_type'),
            'status' => $request->get('status'),
        ]);

        $this->filterService->applySorting(
            $query,
            $request->get('sort_by', 'created_at'),
            $this->filterService->normalizeSortDirection($request->get('sort_direction', 'desc')),
            ['name', 'budget_type', 'status', 'total_amount', 'created_at'],
        );

        $paginated = $query->paginate(
            $request->integer('per_page', 15),
            ['*'],
            'page',
            $request->integer('page', 1),
        );

        return (new BudgetCollection($paginated))->response();
    }

    public function store(StoreBudgetRequest $request, StoreBudgetAction $action): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $budget = $action->execute($validated);

        return (new BudgetResource($budget->load(['fiscalYear', 'creator', 'approver'])))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Budget $budget): JsonResponse
    {
        return (new BudgetResource($this->loadResourceRelations($budget)))->response();
    }

    public function update(UpdateBudgetRequest $request, Budget $budget, UpdateBudgetAction $action): JsonResponse
    {
        $budget = $action->execute($budget, $request->validated());

        return (new BudgetResource($this->loadResourceRelations($budget)))->response();
    }

    public function destroy(Budget $budget): JsonResponse
    {
        if ($budget->status !== 'draft') {
            throw ApiErrorException::translated(422, 'budget.not_draft', 'budget_api.only_draft_can_be_deleted');
        }

        return $this->destroyModel($budget);
    }

    public function export(Request $request): JsonResponse
    {
        $filters = $request->only(['search', 'fiscal_year_id', 'budget_type', 'status']);
        $filters['company_id'] = $this->activeCompanyId($request);
        $filename = 'budgets_export_' . now()->format('Y-m-d_H-i-s') . '_' . Str::ulid() . '.xlsx';
        $filePath = 'exports/' . $filename;

        ExportStorage::store(new BudgetExport($filters), $filePath);

        return response()->json([
            'url' => ExportStorage::url($filePath),
            'filename' => $filename,
        ]);
    }

    public function approve(Budget $budget): JsonResponse
    {
        if ($budget->status !== 'draft') {
            throw ApiErrorException::translated(422, 'budget.not_draft', 'budget_api.only_draft_can_be_approved');
        }

        $budget->update([
            'status' => 'approved',
            'approved_by' => auth()->id(),
            'approved_at' => now(),
        ]);

        return (new BudgetResource($budget->load(['fiscalYear', 'creator', 'approver'])))->response();
    }

    public function lock(Budget $budget): JsonResponse
    {
        if ($budget->status !== 'approved') {
            throw ApiErrorException::translated(422, 'budget.not_approved', 'budget_api.only_approved_can_be_locked');
        }

        $budget->update([
            'status' => 'locked',
        ]);

        return (new BudgetResource($budget->load(['fiscalYear', 'creator', 'approver'])))->response();
    }

    public function checkCommitment(CheckBudgetCommitmentRequest $request, BudgetCommitmentChecker $checker): JsonResponse
    {
        $validated = $request->validated();
        $result = $checker->check(
            companyId: $this->activeCompanyId($request),
            branchId: isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            departmentId: isset($validated['department_id']) ? (int) $validated['department_id'] : null,
            date: (string) $validated['date'],
            candidateLines: $validated['lines'],
            excludePurchaseRequestId: isset($validated['exclude_purchase_request_id'])
                ? (int) $validated['exclude_purchase_request_id']
                : null,
            excludePurchaseOrderId: isset($validated['exclude_purchase_order_id'])
                ? (int) $validated['exclude_purchase_order_id']
                : null,
        );

        return response()->json([
            'data' => $result,
            'budget_warnings' => $result['warnings'],
        ]);
    }

    protected function payloadReferences(): array
    {
        return [
            'exclude_purchase_request_id' => PurchaseRequest::class,
            'exclude_purchase_order_id' => PurchaseOrder::class,
            'lines.*.purchase_request_item_id' => PurchaseRequestItem::class,
        ];
    }

    protected function resourceRelations(): array
    {
        return ['lines.account', 'fiscalYear', 'creator', 'approver'];
    }
}

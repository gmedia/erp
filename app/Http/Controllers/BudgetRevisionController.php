<?php

namespace App\Http\Controllers;

use App\Actions\Budgets\ApproveBudgetRevisionAction;
use App\Actions\Budgets\CreateBudgetRevisionAction;
use App\Actions\Budgets\DeleteBudgetRevisionAction;
use App\Actions\Budgets\IndexBudgetRevisionsAction;
use App\Actions\Budgets\RejectBudgetRevisionAction;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Budgets\IndexBudgetRevisionRequest;
use App\Http\Requests\Budgets\ReviewBudgetRevisionRequest;
use App\Http\Requests\Budgets\StoreBudgetRevisionRequest;
use App\Http\Resources\Budgets\BudgetRevisionResource;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetRevision;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;

/**
 * Revisi anggaran beraudit (#2357). URL publik memakai ULID; record perusahaan lain ditolak
 * 403 oleh middleware `ResolvesCompanyScope` sebelum validasi, record cabang lain 404.
 */
class BudgetRevisionController extends Controller
{
    use LoadsResourceRelations;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(IndexBudgetRevisionRequest $request, IndexBudgetRevisionsAction $action): JsonResponse
    {
        $paginator = $action->execute(
            $request->validated(),
            $this->activeCompanyId($request),
            $this->resolveBranchFromRequest($request),
        );

        return BudgetRevisionResource::collection($paginator)->response();
    }

    public function store(
        StoreBudgetRevisionRequest $request,
        Budget $budget,
        CreateBudgetRevisionAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $this->enforceBranchOnStore($validated);

        $revision = $action->execute(
            $budget,
            $validated,
            $this->activeCompanyId($request),
            (int) $request->user()->id,
        );

        return (new BudgetRevisionResource($this->loadResourceRelations($revision)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Budget $budget, BudgetRevision $revision): JsonResponse
    {
        $this->ensureRevisionBelongsToBudget($budget, $revision);
        $this->ensureRevisionInBranchScope($revision);

        return (new BudgetRevisionResource($this->loadResourceRelations($revision)))->response();
    }

    public function destroy(
        Budget $budget,
        BudgetRevision $revision,
        DeleteBudgetRevisionAction $action,
    ): JsonResponse {
        $this->ensureRevisionBelongsToBudget($budget, $revision);
        $this->ensureRevisionInBranchScope($revision);

        $action->execute($revision);

        return response()->json(null, 204);
    }

    public function forBudget(
        IndexBudgetRevisionRequest $request,
        Budget $budget,
        IndexBudgetRevisionsAction $action,
    ): JsonResponse {
        $filters = $request->validated();
        $filters['budget_id'] = $budget->id;

        $paginator = $action->execute(
            $filters,
            $this->activeCompanyId($request),
            $this->resolveBranchFromRequest($request),
        );

        return BudgetRevisionResource::collection($paginator)->response();
    }

    public function approve(
        ReviewBudgetRevisionRequest $request,
        Budget $budget,
        BudgetRevision $revision,
        ApproveBudgetRevisionAction $action,
    ): JsonResponse {
        $this->ensureRevisionBelongsToBudget($budget, $revision);
        $this->ensureRevisionInBranchScope($revision);

        $notes = $request->validated('review_notes');

        $updated = $action->execute(
            $revision,
            (int) $request->user()->id,
            is_string($notes) ? $notes : null,
        );

        return (new BudgetRevisionResource($this->loadResourceRelations($updated)))->response();
    }

    public function reject(
        ReviewBudgetRevisionRequest $request,
        Budget $budget,
        BudgetRevision $revision,
        RejectBudgetRevisionAction $action,
    ): JsonResponse {
        $this->ensureRevisionBelongsToBudget($budget, $revision);
        $this->ensureRevisionInBranchScope($revision);

        $notes = $request->validated('review_notes');

        $updated = $action->execute(
            $revision,
            (int) $request->user()->id,
            is_string($notes) ? $notes : null,
        );

        return (new BudgetRevisionResource($this->loadResourceRelations($updated)))->response();
    }

    /**
     * @return array<string, class-string<Model>>
     */
    protected function payloadReferences(): array
    {
        return [
            'lines.*.budget_line_id' => BudgetLine::class,
        ];
    }

    protected function resourceRelations(): array
    {
        return ['budget', 'requester', 'reviewer', 'lines.account'];
    }

    private function ensureRevisionBelongsToBudget(Budget $budget, BudgetRevision $revision): void
    {
        if ((int) $revision->budget_id !== (int) $budget->id) {
            abort(404);
        }
    }

    private function ensureRevisionInBranchScope(BudgetRevision $revision): void
    {
        $this->abortUnlessBranchInActiveCompany(request(), $revision->branch_id);

        $scopedBranchId = $this->resolveBranchScope(null);

        if (
            $scopedBranchId !== null
            && $revision->branch_id !== null
            && (int) $revision->branch_id !== $scopedBranchId
        ) {
            abort(404);
        }
    }
}

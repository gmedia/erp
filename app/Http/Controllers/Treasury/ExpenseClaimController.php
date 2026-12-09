<?php

namespace App\Http\Controllers\Treasury;

use App\Actions\ExpenseClaims\CancelExpenseClaimAction;
use App\Actions\ExpenseClaims\CreateExpenseClaimAction;
use App\Actions\ExpenseClaims\PayExpenseClaimAction;
use App\Actions\ExpenseClaims\PostExpenseClaimAction;
use App\Actions\ExpenseClaims\SubmitExpenseClaimAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SaveExpenseClaimRequest;
use App\Http\Resources\Treasury\ExpenseClaimResource;
use App\Models\ExpenseClaim;
use App\Support\Accounting\PostableAccountRule;
use App\Support\Company\CompanyQueryScope;
use App\Support\Treasury\EmployeeBranchScope;
use App\Support\Treasury\TreasuryListFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Klaim beban (T3B-PR2, #1049). Data dibatasi cabang; rute memakai ULID.
 */
class ExpenseClaimController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = TreasuryListFilters::search($request);
        $term = TreasuryListFilters::likeTerm($search);
        $statuses = TreasuryListFilters::statuses($request);

        $companyId = $this->activeCompanyId($request);

        $claims = ExpenseClaim::query()
            ->with(ExpenseClaim::RESOURCE_RELATIONS)
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('claim_number', 'like', $term)
                ->orWhere('notes', 'like', $term)
                ->orWhereHas('employee', fn ($employee) => $employee->where('name', 'like', $term))))
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->orderByDesc('claim_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return ExpenseClaimResource::collection($claims)->response();
    }

    public function show(ExpenseClaim $expenseClaim): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($expenseClaim->branch_id, $this->resolveBranchScope(null));

        return $this->present($expenseClaim);
    }

    public function store(Request $request, CreateExpenseClaimAction $action): JsonResponse
    {
        $employeeId = $request->input('employee_id');
        $this->ensureEmployeeInAllowedBranch($employeeId);
        $this->abortUnlessCompanyInScope($request, EmployeeBranchScope::currentCompanyIdOf($employeeId));
        $this->abortUnlessCompanyInScope($request, EmployeeBranchScope::cashAdvanceCompanyIdOf($request->input('cash_advance_id')));

        // B8: uang muka harus milik karyawan & cabang yang dipilih, dicek sebelum validasi (404).
        EmployeeBranchScope::ensureCashAdvanceOwnedOrFail(
            $request->input('cash_advance_id'),
            is_scalar($employeeId) && is_numeric($employeeId) ? (int) $employeeId : null,
            EmployeeBranchScope::currentBranchIdOf($employeeId),
        );

        $validated = $request->validate(SaveExpenseClaimRequest::rulesFor());

        return $this->present($action->execute($validated), 201);
    }

    public function destroy(ExpenseClaim $expenseClaim): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($expenseClaim->branch_id, $this->resolveBranchScope(null));
        $this->guardDraft($expenseClaim);

        return $this->destroyModel($expenseClaim);
    }

    public function submit(ExpenseClaim $expenseClaim, SubmitExpenseClaimAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($expenseClaim->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($expenseClaim));
    }

    public function post(ExpenseClaim $expenseClaim, PostExpenseClaimAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($expenseClaim->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($expenseClaim));
    }

    /**
     * Pembayaran klaim: akun bank divalidasi PostableAccountRule (bail di depan); kurs R2 eksplisit.
     */
    public function pay(Request $request, ExpenseClaim $expenseClaim, PayExpenseClaimAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($expenseClaim->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate([
            'bank_account_id' => ['bail', 'required', 'integer', PostableAccountRule::make()],
            'exchange_rate' => ['required', 'string', 'regex:/\A\d{1,12}(\.\d{1,6})?\z/'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
        ]);

        return $this->present($action->execute(
            $expenseClaim,
            (int) $validated['bank_account_id'],
            (string) $validated['exchange_rate'],
            (string) $validated['entry_date'],
        ));
    }

    public function cancel(ExpenseClaim $expenseClaim, CancelExpenseClaimAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($expenseClaim->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($expenseClaim));
    }

    /**
     * Karyawan target harus berada di cabang yang diizinkan sebelum validasi (anti-oracle).
     */
    private function ensureEmployeeInAllowedBranch(mixed $employeeId): void
    {
        EmployeeBranchScope::ensureEmployeeInAllowedBranch(
            $employeeId,
            fn (?int $recordBranchId, ?int $allowedBranchId) => $this->ensureRecordInAllowedBranch($recordBranchId, $allowedBranchId),
            fn (): ?int => $this->resolveBranchScope(null),
        );
    }

    private function guardDraft(ExpenseClaim $claim): void
    {
        if ($claim->status !== ExpenseClaim::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
        }
    }

    private function present(ExpenseClaim $claim, int $status = 200): JsonResponse
    {
        $claim->load(ExpenseClaim::RESOURCE_RELATIONS);

        return (new ExpenseClaimResource($claim))->response()->setStatusCode($status);
    }
}

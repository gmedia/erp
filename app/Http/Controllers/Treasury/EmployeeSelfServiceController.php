<?php

namespace App\Http\Controllers\Treasury;

use App\Actions\CashAdvances\CancelCashAdvanceAction;
use App\Actions\CashAdvances\CreateCashAdvanceAction;
use App\Actions\CashAdvances\SubmitCashAdvanceAction;
use App\Actions\ExpenseClaims\CancelExpenseClaimAction;
use App\Actions\ExpenseClaims\CreateExpenseClaimAction;
use App\Actions\ExpenseClaims\SubmitExpenseClaimAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SaveCashAdvanceRequest;
use App\Http\Requests\Treasury\SaveExpenseClaimRequest;
use App\Http\Resources\Treasury\CashAdvanceResource;
use App\Http\Resources\Treasury\ExpenseClaimResource;
use App\Models\CashAdvance;
use App\Models\Employee;
use App\Models\ExpenseClaim;
use App\Support\Treasury\EmployeeBranchScope;
use App\Support\Treasury\TreasuryListFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Self-service karyawan (ESS, #1049). Semua akses dibatasi ke dokumen milik karyawan yang login.
 *
 * - Identitas karyawan HANYA dari `$request->user()->employee` (bukan input payload).
 * - Dokumen milik karyawan lain, atau user tanpa profil karyawan, dijawab 404 (tidak membocorkan keberadaan).
 * - Karyawan tidak boleh memilih employee_id/branch sendiri: keduanya diturunkan dari profilnya.
 */
class EmployeeSelfServiceController extends Controller
{
    /** Status uang muka yang masih boleh dibatalkan ESS (sebelum jurnal pencairan). */
    private const ESS_CANCELLABLE_CASH_ADVANCE = [CashAdvance::STATUS_DRAFT, CashAdvance::STATUS_PENDING_APPROVAL];

    /** Status klaim yang masih boleh dibatalkan ESS (sebelum jurnal posting). */
    private const ESS_CANCELLABLE_EXPENSE_CLAIM = [ExpenseClaim::STATUS_DRAFT, ExpenseClaim::STATUS_PENDING_APPROVAL, ExpenseClaim::STATUS_REJECTED];

    public function indexCashAdvances(Request $request): JsonResponse
    {
        $employee = $this->employeeOrFail($request);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $search = TreasuryListFilters::search($request);
        $term = TreasuryListFilters::likeTerm($search);
        $statuses = TreasuryListFilters::statuses($request);

        $advances = CashAdvance::query()
            ->with(CashAdvance::RESOURCE_RELATIONS)
            ->where('employee_id', $employee->id)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('advance_number', 'like', $term)
                ->orWhere('purpose', 'like', $term)))
            ->orderByDesc('id')
            ->paginate($perPage);

        return CashAdvanceResource::collection($advances)->response();
    }

    public function storeCashAdvance(Request $request, CreateCashAdvanceAction $action): JsonResponse
    {
        $employee = $this->employeeOrFail($request);

        $validated = $request->validate(SaveCashAdvanceRequest::rulesForSelfService());
        $validated['employee_id'] = $employee->id;

        $advance = $action->execute($validated);

        return (new CashAdvanceResource($advance))->response()->setStatusCode(201);
    }

    public function submitCashAdvance(Request $request, CashAdvance $cashAdvance, SubmitCashAdvanceAction $action): JsonResponse
    {
        $this->ownsCashAdvanceOrFail($request, $cashAdvance);

        return (new CashAdvanceResource($action->execute($cashAdvance)))->response();
    }

    public function cancelCashAdvance(Request $request, CashAdvance $cashAdvance, CancelCashAdvanceAction $action): JsonResponse
    {
        $this->ownsCashAdvanceOrFail($request, $cashAdvance);

        // ESS hanya boleh membatalkan dokumen pra-GL (B4). Setelah dicairkan, pembatalan lewat HR/Keuangan.
        if (! in_array($cashAdvance->status, self::ESS_CANCELLABLE_CASH_ADVANCE, true)) {
            throw ApiErrorException::translated(422, 'treasury.not_cancellable', 'treasury.not_cancellable');
        }

        return (new CashAdvanceResource($action->execute($cashAdvance)))->response();
    }

    public function indexExpenseClaims(Request $request): JsonResponse
    {
        $employee = $this->employeeOrFail($request);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $search = TreasuryListFilters::search($request);
        $term = TreasuryListFilters::likeTerm($search);
        $statuses = TreasuryListFilters::statuses($request);

        $claims = ExpenseClaim::query()
            ->with(ExpenseClaim::RESOURCE_RELATIONS)
            ->where('employee_id', $employee->id)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('claim_number', 'like', $term)
                ->orWhere('notes', 'like', $term)))
            ->orderByDesc('id')
            ->paginate($perPage);

        return ExpenseClaimResource::collection($claims)->response();
    }

    public function storeExpenseClaim(Request $request, CreateExpenseClaimAction $action): JsonResponse
    {
        $employee = $this->employeeOrFail($request);

        // B8: uang muka harus milik karyawan ini dan cabangnya, dicek sebelum validasi (404, anti-oracle).
        EmployeeBranchScope::ensureCashAdvanceOwnedOrFail(
            $request->input('cash_advance_id'),
            (int) $employee->id,
            EmployeeBranchScope::currentBranchIdOf($employee->id),
        );

        // Klaim ESS dibuat untuk karyawan sendiri; cash_advance_id tetap boleh (penyelesaian uang muka).
        $validated = $request->validate(SaveExpenseClaimRequest::rulesForSelfService());
        $validated['employee_id'] = $employee->id;

        $claim = $action->execute($validated);

        return (new ExpenseClaimResource($claim))->response()->setStatusCode(201);
    }

    public function submitExpenseClaim(Request $request, ExpenseClaim $expenseClaim, SubmitExpenseClaimAction $action): JsonResponse
    {
        $this->ownsExpenseClaimOrFail($request, $expenseClaim);

        return (new ExpenseClaimResource($action->execute($expenseClaim)))->response();
    }

    public function cancelExpenseClaim(Request $request, ExpenseClaim $expenseClaim, CancelExpenseClaimAction $action): JsonResponse
    {
        $this->ownsExpenseClaimOrFail($request, $expenseClaim);

        // ESS hanya boleh membatalkan klaim pra-GL (B4). Klaim yang sudah diposting/dibayar dibalik oleh Keuangan.
        if (! in_array($expenseClaim->status, self::ESS_CANCELLABLE_EXPENSE_CLAIM, true)) {
            throw ApiErrorException::translated(422, 'treasury.not_cancellable', 'treasury.not_cancellable');
        }

        return (new ExpenseClaimResource($action->execute($expenseClaim)))->response();
    }

    /**
     * Profil karyawan dari user yang login. Tanpa profil = 404 (bukan 500).
     */
    private function employeeOrFail(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        if ($employee === null) {
            throw ApiErrorException::translated(404, 'treasury.ess_employee_not_found', 'treasury.ess_employee_not_found');
        }

        return $employee;
    }

    private function ownsCashAdvanceOrFail(Request $request, CashAdvance $advance): void
    {
        $employee = $this->employeeOrFail($request);

        if ((int) $advance->employee_id !== (int) $employee->id) {
            throw ApiErrorException::translated(404, 'treasury.not_found', 'treasury.not_found');
        }
    }

    private function ownsExpenseClaimOrFail(Request $request, ExpenseClaim $claim): void
    {
        $employee = $this->employeeOrFail($request);

        if ((int) $claim->employee_id !== (int) $employee->id) {
            throw ApiErrorException::translated(404, 'treasury.not_found', 'treasury.not_found');
        }
    }
}

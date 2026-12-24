<?php

namespace App\Http\Controllers\Hr;

use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Actions\Hr\CalculatePayrollRunAction;
use App\Actions\Hr\CancelPayrollRunAction;
use App\Actions\Hr\CreatePayrollRunAction;
use App\Actions\Hr\MarkPayrollPaidAction;
use App\Actions\Hr\PostPayrollJournalAction;
use App\Actions\Hr\ReversePayrollRunAction;
use App\Actions\Hr\SubmitPayrollRunAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ParsesStrictPositiveInt;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\PayrollRunTransitionRules;
use App\Http\Requests\Hr\StorePayrollRunRules;
use App\Http\Requests\Hr\UpdatePayrollRunRules;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollBankTransferCsv;
use App\Services\Hr\PayslipPresenter;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Payroll run untuk HR/admin (T3A-PR5a #1055). Permission: hr_payroll*.
 *
 * Isolasi cabang dicek SEBELUM validasi agar tidak menjadi oracle lintas cabang.
 * Slip gaji dan CSV transfer: identitas/rekening masked kecuali `hr_payroll.view_sensitive`.
 */
class PayrollRunController extends Controller
{
    use ParsesStrictPositiveInt, ResolvesBranchScope, ResolvesCompanyScope, ResolvesListPerPage, RespondsWithDocumentPdf;

    public function __construct(
        private readonly CreatePayrollRunAction $createAction,
        private readonly CalculatePayrollRunAction $calculateAction,
        private readonly SubmitPayrollRunAction $submitAction,
        private readonly CancelPayrollRunAction $cancelAction,
        private readonly PayrollBankTransferCsv $bankCsv,
        private readonly PostPayrollJournalAction $postAction,
        private readonly MarkPayrollPaidAction $payAction,
        private readonly ReversePayrollRunAction $reverseAction,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->resolveBranchScope($this->intQuery($request, 'branch_id'));
        $status = $request->query('status');
        $runType = $request->query('run_type');

        $search = $this->listSearchTerm($request);

        $runs = PayrollRun::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->with('branch:id,name')
            ->when($search !== '', fn ($query) => $query->where('document_number', 'like', $this->likePattern($search)))
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when(is_string($status) && in_array($status, $this->statuses(), true), fn ($query) => $query->where('status', $status))
            ->when(is_string($runType) && in_array($runType, PayrollRun::RUN_TYPES, true), fn ($query) => $query->where('run_type', $runType))
            ->when($this->intQuery($request, 'period_year') !== null, fn ($query) => $query->where('period_year', $this->intQuery($request, 'period_year')))
            ->when($this->intQuery($request, 'period_month') !== null, fn ($query) => $query->where('period_month', $this->intQuery($request, 'period_month')))
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->paginate($this->listPerPage($request));

        return $this->paginatedJson($runs);
    }

    public function store(Request $request): JsonResponse
    {
        $this->abortUnlessBranchInScope($this->scalarPositiveInt($request->input('branch_id')));
        $this->abortUnlessCompanyInScope($request, $this->scalarPositiveInt($request->input('company_id')));

        $validated = Validator::make($request->all(), StorePayrollRunRules::rules())->validate();
        $this->stampActiveCompany($request, $validated);

        return $this->runResponse($this->createAction->execute($validated), 201);
    }

    public function show(PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        return $this->runResponse($payrollRun);
    }

    public function update(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        $validated = Validator::make($request->all(), UpdatePayrollRunRules::rules())->validate();

        $updated = DB::transaction(function () use ($payrollRun, $validated): PayrollRun {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($payrollRun->getKey());

            if (! in_array($locked->status, PayrollRun::CALCULABLE_STATUSES, true)) {
                throw $this->invalidStatus();
            }

            $locked->update(['notes' => $validated['notes']]);

            return $locked->refresh();
        });

        return $this->runResponse($updated);
    }

    public function destroy(PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        return DB::transaction(function () use ($payrollRun): JsonResponse {
            $locked = PayrollRun::query()->lockForUpdate()->findOrFail($payrollRun->getKey());

            if (! in_array($locked->status, [PayrollRun::STATUS_DRAFT, PayrollRun::STATUS_CANCELLED], true)) {
                throw $this->invalidStatus();
            }

            return $this->destroyModel($locked);
        });
    }

    public function calculate(PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        return $this->runResponse($this->calculateAction->execute($payrollRun));
    }

    public function submit(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        return $this->runResponse($this->submitAction->execute($payrollRun, (int) $request->user()?->id));
    }

    public function cancel(PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        return $this->runResponse($this->cancelAction->execute($payrollRun));
    }

    public function post(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        $validated = Validator::make($request->all(), PayrollRunTransitionRules::post())->validate();

        return $this->runResponse($this->postAction->execute(
            $payrollRun,
            $validated['posting_date'] ?? null,
            (int) $request->user()?->id,
        ));
    }

    public function pay(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        $validated = Validator::make($request->all(), PayrollRunTransitionRules::pay())->validate();

        return $this->runResponse($this->payAction->execute(
            $payrollRun,
            $validated['payment_date'],
            (int) $validated['bank_account_id'],
            (int) $request->user()?->id,
        ));
    }

    public function reverse(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        $validated = Validator::make($request->all(), PayrollRunTransitionRules::reverse())->validate();

        return $this->runResponse($this->reverseAction->execute(
            $payrollRun,
            $validated['reversal_date'],
            $validated['reason'],
            (int) $request->user()?->id,
        ));
    }

    public function items(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        $reveal = $this->canViewSensitive($request);
        $items = $payrollRun->items()
            ->with($reveal ? ['employee.hrProfile'] : ['employee'])
            ->orderBy('id')
            ->paginate($this->listPerPage($request))
            ->through(fn (PayrollItem $item): array => PayslipPresenter::item($item, $reveal));

        return $this->paginatedJson($items);
    }

    public function payslip(Request $request, PayrollRun $payrollRun, PayrollItem $payrollItem): JsonResponse
    {
        $this->ensurePayslipInScope($payrollRun, $payrollItem);

        $reveal = $this->canViewSensitive($request);
        $payrollItem->load($reveal ? ['employee.hrProfile', 'lines'] : ['employee', 'lines']);

        return response()->json([
            'data' => PayslipPresenter::item($payrollItem, $reveal, true),
            'run' => PayslipPresenter::run($payrollRun),
        ]);
    }

    /**
     * PDF slip gaji. Berbeda dari {@see payslip()}, identitas selalu tersamar walau pemanggil memegang
     * `hr_payroll.view_sensitive`.
     */
    public function payslipPdf(Request $request, PayrollRun $payrollRun, PayrollItem $payrollItem, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->ensurePayslipInScope($payrollRun, $payrollItem);

        return $this->documentPdfResponse($request, $action->execute($payrollItem));
    }

    public function bankTransferCsv(Request $request, PayrollRun $payrollRun): Response
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        if (! in_array($payrollRun->status, PayrollRun::PAYABLE_STATUSES, true)) {
            throw ApiErrorException::translated(422, 'hr.payroll_run_not_payable', 'hr.payroll_run_not_payable');
        }

        $content = $this->bankCsv->render($payrollRun, $this->canViewSensitive($request));

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="bank-transfer-' . $payrollRun->ulid . '.csv"',
        ]);
    }

    /**
     * Respons run dengan nama cabang (`branch:id,name`) agar dialog detail tidak menampilkan "-".
     */
    /**
     * Run perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensurePayslipInScope(PayrollRun $payrollRun, PayrollItem $payrollItem): void
    {
        $this->abortUnlessBranchInScope($payrollRun->branch_id);

        if ($payrollItem->payroll_run_id !== $payrollRun->id) {
            abort(404);
        }
    }

    private function runResponse(PayrollRun $run, int $status = 200): JsonResponse
    {
        $run->loadMissing('branch:id,name');

        return response()->json(['data' => $run], $status);
    }

    private function canViewSensitive(Request $request): bool
    {
        return (bool) $request->user()?->employee?->hasPermission('hr_payroll.view_sensitive');
    }

    /**
     * @return list<string>
     */
    private function statuses(): array
    {
        return [
            PayrollRun::STATUS_DRAFT,
            PayrollRun::STATUS_CALCULATED,
            PayrollRun::STATUS_PENDING_APPROVAL,
            PayrollRun::STATUS_APPROVED,
            PayrollRun::STATUS_REJECTED,
            PayrollRun::STATUS_POSTED,
            PayrollRun::STATUS_PAID,
            PayrollRun::STATUS_REVERSED,
            PayrollRun::STATUS_CANCELLED,
        ];
    }

    private function invalidStatus(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'hr.payroll_run_invalid_status', 'hr.payroll_run_invalid_status');
    }
}

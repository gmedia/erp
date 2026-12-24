<?php

namespace App\Http\Controllers\Hr;

use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Http\Controllers\Concerns\RespondsWithDocumentPdf;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\Hr\PayslipPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;

/**
 * Slip gaji self-service (ESS, T3A-PR5a #1055). Permission: ess.
 *
 * Karyawan selalu diresolusi dari sesi di server; `employee_id` klien diabaikan. Hanya run
 * `approved|posted|paid` yang tampil. Slip milik karyawan lain atau run belum final -> 404.
 * Identitas dan rekening selalu masked.
 */
class EssPayslipController extends Controller
{
    use RespondsWithDocumentPdf;

    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $perPage = is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15;
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';

        $items = PayrollItem::query()
            ->with('run')
            ->where('employee_id', $employee->id)
            ->whereHas('run', fn ($query) => $query
                ->whereIn('status', PayrollRun::PAYABLE_STATUSES)
                ->when($search !== '', fn ($inner) => $inner->where('document_number', 'like', "%{$search}%")))
            ->orderByDesc('payroll_run_id')
            ->paginate(min(max($perPage, 1), 100))
            ->through(fn (PayrollItem $item): array => [
                ...PayslipPresenter::item($item, false),
                'run' => $item->run === null ? null : PayslipPresenter::run($item->run),
            ]);

        // Resource collection menyertakan `meta` paginasi yang dibaca SPA (useCrudQuery).
        return JsonResource::collection($items)->response();
    }

    public function show(Request $request, PayrollItem $payrollItem): JsonResponse
    {
        $run = $this->ownFinalRun($request, $payrollItem);
        $payrollItem->load('lines');

        return response()->json([
            'data' => PayslipPresenter::item($payrollItem, false, true),
            'run' => PayslipPresenter::run($run),
        ]);
    }

    public function pdf(Request $request, PayrollItem $payrollItem, ExportBusinessDocumentPdfAction $action): Response
    {
        $this->ownFinalRun($request, $payrollItem);

        return $this->documentPdfResponse($request, $action->execute($payrollItem));
    }

    /**
     * Run final dari slip milik karyawan yang login; slip karyawan lain atau run belum final -> 404.
     */
    private function ownFinalRun(Request $request, PayrollItem $payrollItem): PayrollRun
    {
        $run = $payrollItem->run;

        if (
            $payrollItem->employee_id !== $this->currentEmployee($request)->id
            || $run === null
            || ! in_array($run->status, PayrollRun::PAYABLE_STATUSES, true)
        ) {
            abort(404);
        }

        return $run;
    }

    private function currentEmployee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        if (! $employee instanceof Employee) {
            abort(404);
        }

        return $employee;
    }
}

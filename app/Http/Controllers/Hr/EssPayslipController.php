<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\Hr\PayslipPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Slip gaji self-service (ESS, T3A-PR5a #1055). Permission: ess.
 *
 * Karyawan selalu diresolusi dari sesi di server; `employee_id` klien diabaikan. Hanya run
 * `approved|posted|paid` yang tampil. Slip milik karyawan lain atau run belum final -> 404.
 * Identitas dan rekening selalu masked.
 */
class EssPayslipController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $employee = $this->currentEmployee($request);

        $items = PayrollItem::query()
            ->with('run')
            ->where('employee_id', $employee->id)
            ->whereHas('run', fn ($query) => $query->whereIn('status', PayrollRun::PAYABLE_STATUSES))
            ->orderByDesc('payroll_run_id')
            ->paginate(15)
            ->through(fn (PayrollItem $item): array => [
                ...PayslipPresenter::item($item, false),
                'run' => $item->run === null ? null : PayslipPresenter::run($item->run),
            ]);

        return response()->json($items);
    }

    public function show(Request $request, PayrollItem $payrollItem): JsonResponse
    {
        $employee = $this->currentEmployee($request);
        $payrollItem->load(['run', 'lines']);

        if (
            $payrollItem->employee_id !== $employee->id
            || $payrollItem->run === null
            || ! in_array($payrollItem->run->status, PayrollRun::PAYABLE_STATUSES, true)
        ) {
            abort(404);
        }

        return response()->json([
            'data' => PayslipPresenter::item($payrollItem, false, true),
            'run' => PayslipPresenter::run($payrollItem->run),
        ]);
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

<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\EmployeeSalaryComponentRequest;
use App\Http\Resources\Hr\EmployeeSalaryComponentResource;
use App\Models\EmployeeSalaryComponent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD nilai komponen gaji per karyawan (T3A-PR4, #1037). Route key `ulid`.
 */
class EmployeeSalaryComponentController extends Controller
{
    use ResolvesListPerPage;

    public function index(Request $request): JsonResponse
    {
        $query = EmployeeSalaryComponent::query()->with(['employee:id,name', 'payrollComponent:id,code,name'])->orderByDesc('effective_from')->orderByDesc('id');

        // Filter hanya menerima nilai skalar; array/objek di query string diabaikan (tidak 500).
        $employeeId = $request->input('employee_id');

        if (is_scalar($employeeId) && ctype_digit((string) $employeeId)) {
            $query->where('employee_id', (int) $employeeId);
        }

        $search = $this->listSearchTerm($request);

        if ($search !== '') {
            $pattern = $this->likePattern($search);
            $query->where(fn ($inner) => $inner
                ->whereHas('employee', fn ($employee) => $employee->where('name', 'like', $pattern))
                ->orWhereHas('payrollComponent', fn ($component) => $component
                    ->where('name', 'like', $pattern)
                    ->orWhere('code', 'like', $pattern)));
        }

        return EmployeeSalaryComponentResource::collection($query->paginate($this->listPerPage($request, 50)))->response();
    }

    public function store(EmployeeSalaryComponentRequest $request): JsonResponse
    {
        $row = EmployeeSalaryComponent::query()->create($request->validated());

        return (new EmployeeSalaryComponentResource($row))->response()->setStatusCode(201);
    }

    public function show(EmployeeSalaryComponent $employeeSalaryComponent): JsonResponse
    {
        return (new EmployeeSalaryComponentResource($employeeSalaryComponent))->response();
    }

    public function update(EmployeeSalaryComponentRequest $request, EmployeeSalaryComponent $employeeSalaryComponent): JsonResponse
    {
        $employeeSalaryComponent->update($request->validated());

        return (new EmployeeSalaryComponentResource($employeeSalaryComponent))->response();
    }

    public function destroy(EmployeeSalaryComponent $employeeSalaryComponent): JsonResponse
    {
        return $this->destroyModel($employeeSalaryComponent);
    }
}

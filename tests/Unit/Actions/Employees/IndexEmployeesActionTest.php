<?php

use App\Actions\Employees\IndexEmployeesAction;
use App\Domain\Employees\EmployeeFilterService;
use App\Http\Requests\Employees\IndexEmployeeRequest;
use App\Models\Employee;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('employees');

test('execute returns paginated employees without filters', function () {
    $filterService = Mockery::mock(EmployeeFilterService::class);
    $action = new IndexEmployeesAction($filterService);

    Employee::factory()->count(5)->create();

    // Mock request
    $request = Mockery::mock(IndexEmployeeRequest::class);
    $request->shouldReceive('filled')->with('search')->andReturn(false);
    $request->shouldReceive('input')->with('search')->andReturn(null);
    $request->shouldReceive('input')->with('department_id')->andReturn(null);
    $request->shouldReceive('input')->with('position_id')->andReturn(null);
    $request->shouldReceive('input')->with('branch_id')->andReturn(null);
    $request->shouldReceive('input')->with('employment_status')->andReturn(null);
    $request->shouldReceive('input')->with('company_id')->andReturn(null);
    $request->shouldReceive('input')->with('salary_min')->andReturn(null);
    $request->shouldReceive('input')->with('salary_max')->andReturn(null);
    $request->shouldReceive('input')->with('hire_date_from')->andReturn(null);
    $request->shouldReceive('input')->with('hire_date_to')->andReturn(null);
    $request->shouldReceive('input')->with('sort_by', 'employees.created_at')->andReturn('employees.created_at');
    $request->shouldReceive('input')->with('sort_direction', 'desc')->andReturn('desc');
    $request->shouldReceive('input')->with('per_page', 15)->andReturn(15);
    $request->shouldReceive('input')->with('page', 1)->andReturn(1);

    // Mock filter service calls
    $filterService->shouldReceive('applyAdvancedFilters')
        ->twice()
        ->with(Mockery::type('Illuminate\Database\Eloquent\Builder'), Mockery::type('array'));

    $filterService->shouldReceive('applySorting')
        ->once()
        ->with(
            Mockery::type('Illuminate\Database\Eloquent\Builder'),
            'employees.created_at',
            'desc',
            [
                'id',
                'employee_id',
                'name',
                'email',
                'phone',
                'employments.department_id',
                'employments.position_id',
                'employments.branch_id',
                'employments.salary',
                'employments.employment_status',
                'employments.hire_date',
                'employees.created_at',
                'updated_at',
            ]
        );

    $result = $action->execute($request);

    expect($result)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($result->total())->toBe(5);
});

test('execute applies search filter when provided', function () {
    $filterService = Mockery::mock(EmployeeFilterService::class);
    $action = new IndexEmployeesAction($filterService);

    Employee::factory()->create(['name' => 'John Doe']);
    Employee::factory()->create(['name' => 'Jane Smith']);

    // Mock request with search
    $request = Mockery::mock(IndexEmployeeRequest::class);
    $request->shouldReceive('filled')->with('search')->andReturn(true);
    $request->shouldReceive('input')->with('search')->andReturn('john');
    $request->shouldReceive('input')->with('branch_id')->andReturn(null);
    $request->shouldReceive('input')->with('salary_min')->andReturn(null);
    $request->shouldReceive('input')->with('salary_max')->andReturn(null);
    $request->shouldReceive('input')->with('hire_date_from')->andReturn(null);
    $request->shouldReceive('input')->with('hire_date_to')->andReturn(null);
    $request->shouldReceive('input')->with('sort_by', 'employees.created_at')->andReturn('employees.created_at');
    $request->shouldReceive('input')->with('sort_direction', 'desc')->andReturn('desc');
    $request->shouldReceive('input')->with('per_page', 15)->andReturn(15);
    $request->shouldReceive('input')->with('page', 1)->andReturn(1);

    // Mock filter service calls
    $filterService->shouldReceive('applySearch')
        ->once()
        ->with(
            Mockery::type('Illuminate\Database\Eloquent\Builder'),
            'john',
            ['name', 'email', 'phone', 'employee_id'],
        );

    $filterService->shouldReceive('applyAdvancedFilters')
        ->once()
        ->with(Mockery::type('Illuminate\Database\Eloquent\Builder'), [
            'branch_id' => null,
            'salary_min' => null,
            'salary_max' => null,
            'hire_date_from' => null,
            'hire_date_to' => null,
        ]);

    $filterService->shouldReceive('applySorting')
        ->once()
        ->with(
            Mockery::type('Illuminate\Database\Eloquent\Builder'),
            'employees.created_at',
            'desc',
            [
                'id',
                'employee_id',
                'name',
                'email',
                'phone',
                'employments.department_id',
                'employments.position_id',
                'employments.branch_id',
                'employments.salary',
                'employments.employment_status',
                'employments.hire_date',
                'employees.created_at',
                'updated_at',
            ]
        );

    $result = $action->execute($request);

    expect($result)->toBeInstanceOf(LengthAwarePaginator::class);
});

test('execute applies advanced filters when no search provided', function () {
    $filterService = Mockery::mock(EmployeeFilterService::class);
    $action = new IndexEmployeesAction($filterService);

    Employee::factory()->count(3)->create();

    // Mock request with filters but no search
    $request = Mockery::mock(IndexEmployeeRequest::class);
    $request->shouldReceive('filled')->with('search')->andReturn(false);
    $request->shouldReceive('input')->with('search')->andReturn(null);
    $request->shouldReceive('input')->with('department_id')->andReturn(1);
    $request->shouldReceive('input')->with('position_id')->andReturn(2);
    $request->shouldReceive('input')->with('branch_id')->andReturn(3);
    $request->shouldReceive('input')->with('employment_status')->andReturn('regular');
    $request->shouldReceive('input')->with('company_id')->andReturn(null);
    $request->shouldReceive('input')->with('salary_min')->andReturn(50000);
    $request->shouldReceive('input')->with('salary_max')->andReturn(80000);
    $request->shouldReceive('input')->with('hire_date_from')->andReturn('2023-01-01');
    $request->shouldReceive('input')->with('hire_date_to')->andReturn('2023-12-31');
    $request->shouldReceive('input')->with('sort_by', 'employees.created_at')->andReturn('employees.created_at');
    $request->shouldReceive('input')->with('sort_direction', 'desc')->andReturn('desc');
    $request->shouldReceive('input')->with('per_page', 15)->andReturn(15);
    $request->shouldReceive('input')->with('page', 1)->andReturn(1);

    // Mock filter service calls - should be called twice for different filter groups
    $filterService->shouldReceive('applyAdvancedFilters')
        ->once()
        ->with(Mockery::type('Illuminate\Database\Eloquent\Builder'), [
            'department_id' => 1,
            'position_id' => 2,
            'employment_status' => 'regular',
            'company_id' => null,
        ]);

    $filterService->shouldReceive('applyAdvancedFilters')
        ->once()
        ->with(Mockery::type('Illuminate\Database\Eloquent\Builder'), [
            'branch_id' => 3,
            'salary_min' => 50000,
            'salary_max' => 80000,
            'hire_date_from' => '2023-01-01',
            'hire_date_to' => '2023-12-31',
        ]);

    $filterService->shouldReceive('applySorting')
        ->once()
        ->with(
            Mockery::type('Illuminate\Database\Eloquent\Builder'),
            'employees.created_at',
            'desc',
            [
                'id',
                'employee_id',
                'name',
                'email',
                'phone',
                'employments.department_id',
                'employments.position_id',
                'employments.branch_id',
                'employments.salary',
                'employments.employment_status',
                'employments.hire_date',
                'employees.created_at',
                'updated_at',
            ]
        );

    $result = $action->execute($request);

    expect($result)->toBeInstanceOf(LengthAwarePaginator::class);
});

test('getPaginationParams returns default values', function () {
    $filterService = Mockery::mock(EmployeeFilterService::class);
    $action = new IndexEmployeesAction($filterService);

    $request = Mockery::mock(IndexEmployeeRequest::class);
    $request->shouldReceive('input')->with('per_page', 15)->andReturn(15);
    $request->shouldReceive('input')->with('page', 1)->andReturn(1);

    $reflection = new ReflectionClass($action);
    $method = $reflection->getMethod('getPaginationParams');

    $result = $method->invoke($action, $request);

    expect($result)->toBe([
        'perPage' => 15,
        'page' => 1,
    ]);
});

test('getPaginationParams returns custom values', function () {
    $filterService = Mockery::mock(EmployeeFilterService::class);
    $action = new IndexEmployeesAction($filterService);

    $request = Mockery::mock(IndexEmployeeRequest::class);
    $request->shouldReceive('input')->with('per_page', 15)->andReturn(50);
    $request->shouldReceive('input')->with('page', 1)->andReturn(3);

    $reflection = new ReflectionClass($action);
    $method = $reflection->getMethod('getPaginationParams');

    $result = $method->invoke($action, $request);

    expect($result)->toBe([
        'perPage' => 50,
        'page' => 3,
    ]);
});

<?php

namespace App\Http\Controllers;

use App\Actions\Dashboard\GetHomeDashboardDataAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Models\Asset;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Company\CompanyQueryScope;
use App\Support\Company\EmployeeCompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $branchId = $this->resolveBranchScope(null);
        $companyId = $this->activeCompanyId($request);

        $employees = Employee::query();
        EmployeeCompanyQueryScope::apply($employees, $companyId, $branchId);

        $user = $request->user();
        $homeData = $user instanceof User
            ? app(GetHomeDashboardDataAction::class)->execute($user, $companyId, $branchId)
            : ['widgets' => [], 'shortcuts' => []];

        return response()->json([
            'data' => [
                'totals' => [
                    'customers' => $this->countScoped(Customer::class, $branchId, $companyId),
                    'employees' => $employees->count(),
                    'suppliers' => $this->countScoped(Supplier::class, $branchId, $companyId),
                    'assets' => $this->countScoped(Asset::class, $branchId, $companyId),
                ],
                'widgets' => $homeData['widgets'],
                'shortcuts' => $homeData['shortcuts'],
            ],
        ]);
    }

    /**
     * @param  class-string<Asset|Customer|Supplier>  $modelClass
     */
    private function countScoped(string $modelClass, ?int $branchId, int $companyId): int
    {
        $query = $this->scoped($modelClass::query(), $branchId, $modelClass);
        CompanyQueryScope::apply($query, $companyId);

        return $query->count();
    }
}

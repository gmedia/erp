<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Karyawan pada route (`{employee}`) di luar perusahaan atau cabang pengguna dijawab 404 SEBELUM FormRequest
 * divalidasi, sehingga data, izin, dan akun loginnya tidak bisa dibaca atau diubah, dan 422 tidak membocorkan
 * keberadaannya.
 */
trait GuardsRouteEmployee
{
    use EnforcesEmployeeScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    $employee = $request->route('employee');

                    if ($employee instanceof Employee) {
                        $this->abortUnlessEmployeeInTenantScope($request, $employee->getKey());
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }
}

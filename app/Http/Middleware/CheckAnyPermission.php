<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiErrorException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lolos bila employee memiliki SALAH SATU permission yang disebut (OR).
 *
 * Pemakaian: `permission-any:employee,hr_payroll`. Melengkapi `CheckPermission` (AND tunggal)
 * tanpa mengubah perilakunya. Gagal = 403 `permission.denied` (sama dengan CheckPermission).
 */
class CheckAnyPermission
{
    /**
     * @param  Closure(Request): (Response)  $next
     * @param  string  ...$permissions  daftar nama permission (cukup satu yang dimiliki)
     */
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $employee = $request->user()?->employee;

        $names = array_values(array_filter(
            array_map(static fn (string $name): string => trim($name), $permissions),
            static fn (string $name): bool => $name !== '',
        ));

        if ($employee !== null && $names !== [] && $employee->permissions()->whereIn('name', $names)->exists()) {
            return $next($request);
        }

        throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
    }
}

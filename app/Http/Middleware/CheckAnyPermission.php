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

        foreach ($permissions as $permission) {
            if ($employee !== null && $employee->hasPermission($permission)) {
                return $next($request);
            }
        }

        throw new ApiErrorException(
            403,
            'permission.denied',
            'You do not have permission to perform this action.',
        );
    }
}

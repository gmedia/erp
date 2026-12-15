<?php

namespace App\Support\FieldSales;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Visibilitas koordinat GPS Field Sales, dihitung sekali per request agar daftar
 * kunjungan tidak menjalankan query permission per baris (L-04).
 */
final class FieldSalesCoordinateAccess
{
    private const ATTRIBUTE = 'field_sales.can_view_coordinates';

    public static function canView(Request $request): bool
    {
        $user = $request->user();
        $cacheKey = self::ATTRIBUTE . '.' . ($user instanceof User ? (string) $user->id : 'guest');

        if ($request->attributes->has($cacheKey)) {
            return (bool) $request->attributes->get($cacheKey);
        }

        $canView = false;

        if ($user instanceof User) {
            $user->loadMissing('employee.permissions');
            $employee = $user->employee;
            $canView = $employee !== null
                && $employee->permissions->contains('name', 'field_sales_visit');
        }

        $request->attributes->set($cacheKey, $canView);

        return $canView;
    }
}

<?php

namespace App\Support\Access;

use App\Models\User;

/**
 * Rule shared by every action that must not reach beyond the caller's own access (#2047).
 */
final class PermissionEscalation
{
    /**
     * @param  array<int>  $permissionIds
     * @return list<int> The given permissions that $actor does not hold.
     */
    public static function missingFor(User $actor, array $permissionIds): array
    {
        $held = $actor->employee?->permissions()->pluck('permissions.id')->all() ?? [];

        return array_values(array_diff($permissionIds, $held));
    }
}

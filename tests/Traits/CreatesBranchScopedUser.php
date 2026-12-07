<?php

namespace Tests\Traits;

use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;

/**
 * Membuat user dengan employment di cabang tertentu dan permission transaksi,
 * untuk tes isolasi cabang (AR Receipt, AP Payment).
 */
final class CreatesBranchScopedUser
{
    /**
     * @param  array<string>  $basePermissions  permission dasar modul (mis. ['ar_receipt', 'ar_receipt.edit'])
     * @param  array<string>  $extraPermissions  permission tambahan selain $basePermissions
     */
    public static function make(?int $branchId, array $basePermissions, array $extraPermissions = []): User
    {
        $user = User::factory()->create();
        $employee = Employee::factory()->create(['user_id' => $user->id]);
        // Perusahaan employment mengikuti cabangnya (data nyata); tanpa cabang, factory membuat perusahaan sendiri.
        $companyId = $branchId !== null ? Branch::query()->whereKey($branchId)->value('company_id') : null;
        Employment::factory()->create([
            ...($companyId !== null ? ['company_id' => $companyId] : []),
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'position_id' => null,
        ]);

        $ids = [];
        foreach (array_merge($basePermissions, $extraPermissions) as $name) {
            $ids[] = Permission::firstOrCreate(
                ['name' => $name],
                ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
            )->id;
        }
        $employee->permissions()->sync($ids);

        return $user;
    }
}

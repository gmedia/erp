<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck\Concerns;

use Illuminate\Database\Query\Builder;

/**
 * Pagar isolasi multi-perusahaan/cabang bersama untuk query subledger BHC (BHC-PR3, #1211).
 */
trait ScopesBhcQueries
{
    /**
     * Tabel ber-`warehouse_id`: caller wajib JOIN `warehouses {$w}` dan `branches {$b}` (via `{$w}.branch_id`).
     */
    private function scopeWarehouse(Builder $query, string $w, string $b, int $companyId, ?int $branchId): void
    {
        $query->where("{$b}.company_id", $companyId)
            ->whereRaw("COALESCE({$w}.company_id, {$b}.company_id) = ?", [$companyId])
            ->when($branchId !== null, fn (Builder $q) => $q->where("{$w}.branch_id", $branchId));
    }

    /**
     * Data karyawan (absensi, lembur): dibatasi pada karyawan dengan employment aktif (`is_current = 1`) di
     * perusahaan/cabang terkait, selaras CompanyScopeResolver. EXISTS (bukan JOIN) agar tidak menggandakan baris.
     */
    private function scopeCurrentEmployment(Builder $query, string $employeeColumn, int $companyId, ?int $branchId): void
    {
        $sql = "EXISTS (SELECT 1 FROM employments em LEFT JOIN branches eb ON eb.id = em.branch_id
            WHERE em.employee_id = {$employeeColumn} AND em.is_current = 1 AND COALESCE(em.company_id, eb.company_id) = ?";
        $bindings = [$companyId];
        if ($branchId !== null) {
            $sql .= ' AND em.branch_id = ?';
            $bindings[] = $branchId;
        }

        $query->whereRaw($sql . ')', $bindings);
    }
}

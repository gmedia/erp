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
     * Dokumen ber-`branch_id` (payroll, pajak, tagihan): caller wajib JOIN `branches {$branchAlias}` via `{$docAlias}.branch_id`.
     * Cabang harus milik perusahaan DAN `company_id` dokumen (bila ada) harus sama; tanpa fallback lintas perusahaan.
     */
    private function scopeBranch(Builder $query, string $docAlias, string $branchAlias, int $companyId, ?int $branchId): void
    {
        $query->where("{$branchAlias}.company_id", $companyId)
            ->whereRaw("COALESCE({$docAlias}.company_id, {$branchAlias}.company_id) = ?", [$companyId])
            ->when($branchId !== null, fn (Builder $q) => $q->where("{$docAlias}.branch_id", $branchId));
    }

    /**
     * Tabel ber-`warehouse_id`: caller wajib JOIN `warehouses {$w}`; cabang di-LEFT JOIN sebagai `b` agar gudang pusat
     * (`branch_id` NULL, `company_id` terisi) tetap terhitung pada BHC konsolidasi perusahaan tanpa bocor lintas perusahaan.
     */
    private function scopeWarehouse(Builder $query, string $w, int $companyId, ?int $branchId): void
    {
        $query->leftJoin('branches as b', 'b.id', '=', "{$w}.branch_id")
            ->whereRaw('(b.id IS NULL OR b.company_id = ?)', [$companyId])
            ->whereRaw("COALESCE({$w}.company_id, b.company_id) = ?", [$companyId])
            ->when($branchId !== null, fn (Builder $q) => $q->where("{$w}.branch_id", $branchId));
    }

    /**
     * Data karyawan (absensi, lembur): dibatasi pada karyawan dengan employment aktif (`is_current = 1`) di
     * perusahaan/cabang terkait, selaras CompanyScopeResolver. EXISTS (bukan JOIN) agar tidak menggandakan baris.
     * Query pemanggil juga wajib memanggil scopeBranch() atas catatan itu sendiri.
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

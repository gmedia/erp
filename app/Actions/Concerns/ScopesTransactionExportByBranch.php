<?php

namespace App\Actions\Concerns;

use App\Http\Controllers\Concerns\ResolvesBranchScope;

/**
 * Memaksa filter cabang export mengikuti scope cabang index (lihat ResolvesBranchScope),
 * supaya export tidak pernah memuat baris yang tidak bisa dilihat pemanggil.
 * Dipakai oleh export transaksi yang memiliki kolom branch_id.
 */
trait ScopesTransactionExportByBranch
{
    use ResolvesBranchScope;

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function buildFilters(array $validated): array
    {
        return parent::buildFilters($this->scopeExportBranchFilter($validated));
    }
}

<?php

namespace App\Http\Requests\Reports\Concerns;

use App\Http\Controllers\Concerns\ResolvesBranchScope;

/**
 * Menegakkan scope cabang pada request laporan AR/AP (Issue #874, keputusan S2).
 *
 * Dijalankan di prepareForValidation(), sebelum rules dievaluasi dan sebelum
 * validated() dihitung. Dengan begitu query data (membaca input) dan export
 * (membaca validated()) memakai branch_id yang sama, tanpa perlu menyentuh
 * validator dari controller.
 */
trait ForcesBranchScopeOnReportRequest
{
    use ResolvesBranchScope;

    protected function prepareForValidation(): void
    {
        $requested = $this->input('branch_id');
        $requestedBranchId = is_numeric($requested) ? (int) $requested : null;

        $effective = $this->resolveBranchScope($requestedBranchId);

        if ($effective === null) {
            $this->offsetUnset('branch_id');

            return;
        }

        $this->merge(['branch_id' => $effective]);
    }
}

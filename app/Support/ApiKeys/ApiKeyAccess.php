<?php

namespace App\Support\ApiKeys;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\ApiKey;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cakupan perusahaan + cabang operator terhadap sebuah API key (T4E-PR1, #1088).
 * Key di luar cakupan diperlakukan sebagai tidak ada (404 seragam, bukan 403/422).
 */
final class ApiKeyAccess
{
    public static function inScope(Request $request, ApiKey $apiKey): bool
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($companyId === null || (int) $apiKey->company_id !== $companyId) {
            return false;
        }

        $branchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

        return $branchId === null || (int) $apiKey->branch_id === $branchId;
    }
}

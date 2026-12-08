<?php

namespace App\Support\Webhooks;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\WebhookEndpoint;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Cakupan perusahaan + cabang operator terhadap sebuah endpoint webhook (T4E-PR2, #1091).
 * Endpoint di luar cakupan diperlakukan sebagai tidak ada (404 seragam, bukan 403/422).
 */
final class WebhookEndpointAccess
{
    public static function inScope(Request $request, WebhookEndpoint $endpoint): bool
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($companyId === null || (int) $endpoint->company_id !== $companyId) {
            return false;
        }

        $branchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null, companyId: $companyId);

        return $branchId === null || (int) $endpoint->branch_id === $branchId;
    }
}

<?php

namespace App\Http\Requests\Subscriptions;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SubscriptionBillingRecord;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aksi atas satu catatan penagihan (retry). `authorize()` berjalan sebelum validasi: catatan di luar cabang
 * atau perusahaan aktif pengguna dijawab 404 polos (anti-oracle lintas cabang/perusahaan).
 */
class SubscriptionBillingRecordActionRequest extends AuthorizedFormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('billingRecord');

        if ($record instanceof SubscriptionBillingRecord) {
            $user = Auth::user();
            $companyId = app(CompanyScopeResolver::class)->resolve($this, $user);
            $allowed = $companyId === null ? null : app(BranchScopeResolver::class)->allowedBranchIds($user, $companyId);

            if ($allowed !== null && ! in_array((int) $record->branch_id, $allowed, true)) {
                throw new NotFoundHttpException;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}

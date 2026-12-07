<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SubscriptionBillingRecord;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aksi atas satu catatan penagihan (retry). `authorize()` berjalan sebelum validasi: catatan di luar cabang
 * pengguna ber-scope dijawab 404 polos (anti-oracle lintas cabang).
 */
class SubscriptionBillingRecordActionRequest extends AuthorizedFormRequest
{
    public function authorize(): bool
    {
        $record = $this->route('billingRecord');

        if ($record instanceof SubscriptionBillingRecord) {
            $scopedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

            if ($scopedBranchId !== null && (int) $record->branch_id !== $scopedBranchId) {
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

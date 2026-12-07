<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\CustomerSubscription;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Dasar request langganan bercakupan cabang (T4A-PR2a, #1079).
 *
 * `authorize()` berjalan SEBELUM validasi: langganan di luar cabang pengguna ber-scope dijawab 404 polos,
 * sehingga isi payload (mis. `customer_id` lintas cabang) tidak pernah menjadi oracle 422 keberadaan record.
 * Subclass tanpa aturan dipakai untuk aksi tanpa body (activate, pause, resume, cancel, destroy).
 */
class SubscriptionActionRequest extends AuthorizedFormRequest
{
    public function authorize(): bool
    {
        $subscription = $this->route('subscription');

        if ($subscription instanceof CustomerSubscription) {
            $scopedBranchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null);

            if ($scopedBranchId !== null && (int) $subscription->branch_id !== $scopedBranchId) {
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

    protected function currentSubscription(): ?CustomerSubscription
    {
        $subscription = $this->route('subscription');

        return $subscription instanceof CustomerSubscription ? $subscription : null;
    }
}

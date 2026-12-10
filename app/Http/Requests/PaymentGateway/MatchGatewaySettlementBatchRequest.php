<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentGateway;

use App\Actions\PaymentGateway\MatchGatewaySettlementBatchAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\BankReconciliation;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MatchGatewaySettlementBatchRequest extends FormRequest
{
    /**
     * Cakupan perusahaan & cabang diperiksa SEBELUM validasi: rekonsiliasi lintas perusahaan/cabang = 404 seragam
     * (anti-oracle 422).
     */
    public function authorize(): bool
    {
        $reconciliation = $this->route('bank_reconciliation');

        if (! $reconciliation instanceof BankReconciliation) {
            throw new NotFoundHttpException;
        }

        $user = $this->user();
        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($this, $user);
        $ownerCompanyId = MatchGatewaySettlementBatchAction::reconciliationCompanyId($reconciliation);

        if ($activeCompanyId === null || $ownerCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $branchResolver = app(BranchScopeResolver::class);

        if ($reconciliation->branch_id !== null
            && ! in_array((int) $reconciliation->branch_id, $branchResolver->allowedBranchIds($user, $activeCompanyId), true)) {
            throw new NotFoundHttpException;
        }

        // Rekonsiliasi tingkat perusahaan (tanpa cabang) tidak boleh dimutasi user yang terkunci pada satu cabang.
        if ($reconciliation->branch_id === null
            && ! $branchResolver->userCanViewAllBranches($user)
            && $branchResolver->resolveUserBranchId($user) !== null) {
            throw new NotFoundHttpException;
        }

        // {item} wajib milik rekonsiliasi ini: 404 seragam sebelum rules() berjalan (anti-oracle 422 / TypeError 500).
        $rawItem = $this->route('item');

        if (preg_match('/\A[1-9]\d{0,17}\z/', (string) $rawItem) !== 1
            || ! $reconciliation->items()->whereKey((int) $rawItem)->exists()) {
            throw new NotFoundHttpException;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_gateway_config' => ['bail', 'required', 'string', 'size:26'],
            'payment_intents' => ['bail', 'nullable', 'array', 'max:500'],
            'payment_intents.*' => ['bail', 'string', 'size:26', 'distinct'],
            'paid_from' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'paid_to' => ['bail', 'nullable', 'date_format:Y-m-d', Rule::when($this->filled('paid_from'), ['after_or_equal:paid_from'])],
            'settlement_batch_ref' => ['bail', 'nullable', 'string', 'max:128'],
            'allow_large_fee_variance' => ['bail', 'nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $hasIntents = $this->input('payment_intents') !== null && $this->input('payment_intents') !== [];
                $hasWindow = $this->filled('paid_from') || $this->filled('paid_to');

                if (! $hasIntents && ! $hasWindow) {
                    $validator->errors()->add('payment_intents', __('payment_gateway.settlement_intents_invalid'));
                }
            },
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\PaymentGateway;

use App\Actions\PaymentGateway\MatchGatewaySettlementBatchAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentGateway\MatchGatewaySettlementBatchRequest;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\JsonResponse;

class PaymentGatewaySettlementController extends Controller
{
    public function matchBatch(
        MatchGatewaySettlementBatchRequest $request,
        BankReconciliation $bankReconciliation,
        int $item,
        MatchGatewaySettlementBatchAction $action,
    ): JsonResponse {
        $companyId = (int) app(CompanyScopeResolver::class)->resolve($request, $request->user());
        /** @var BankReconciliationItem $bankItem */
        $bankItem = $bankReconciliation->items()->findOrFail($item);
        /** @var PaymentGatewayConfig $config */
        $config = PaymentGatewayConfig::query()
            ->where('company_id', $companyId)
            ->where('ulid', (string) $request->validated('payment_gateway_config'))
            ->firstOrFail();

        $intentUlids = array_values((array) ($request->validated('payment_intents') ?? []));
        $branchResolver = app(BranchScopeResolver::class);
        $intentIds = $intentUlids === []
            ? []
            : PaymentIntent::query()
                ->where('company_id', $companyId)
                ->where('payment_gateway_config_id', $config->id)
                ->when(
                    ! $branchResolver->userCanViewAllBranches($request->user()),
                    fn ($query) => $query->whereIn('branch_id', $branchResolver->allowedBranchIds($request->user(), $companyId)),
                )
                ->whereIn('ulid', $intentUlids)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

        // ULID tak dikenal (atau milik config/perusahaan lain) tidak boleh diam-diam dilewati.
        if (count($intentIds) !== count($intentUlids)) {
            $intentIds = array_merge($intentIds, [0]);
        }

        $paidFrom = $request->validated('paid_from');
        $paidTo = $request->validated('paid_to');

        $result = $action->execute(
            $bankReconciliation,
            $bankItem,
            $config,
            $intentIds,
            $request->validated('settlement_batch_ref'),
            $request->user(),
            ($paidFrom !== null || $paidTo !== null) ? [
                'paid_from' => $paidFrom !== null ? "{$paidFrom} 00:00:00" : null,
                'paid_to' => $paidTo !== null ? "{$paidTo} 23:59:59" : null,
            ] : null,
            (bool) $request->validated('allow_large_fee_variance'),
        );

        return response()->json(['data' => [
            'journal_entry_id' => $result['journal_entry']->id,
            'intent_count' => $result['intent_count'],
            'clearing_total' => $result['clearing_total'],
            'bank_payout_net' => $result['bank_payout_net'],
            'additional_fee' => $result['additional_fee'],
            'settlement_batch_ref' => $result['settlement_batch_ref'],
            'item_id' => $bankItem->id,
            'is_reconciled' => true,
        ]]);
    }
}

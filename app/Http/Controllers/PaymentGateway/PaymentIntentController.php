<?php

declare(strict_types=1);

namespace App\Http\Controllers\PaymentGateway;

use App\Actions\PaymentGateway\CancelActivePaymentIntentsAction;
use App\Actions\PaymentGateway\CreatePaymentIntentAction;
use App\Actions\PaymentGateway\SettlePaymentIntentAction;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\CustomerInvoice;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\Access\BranchScopeResolver;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Endpoint instruksi pembayaran online (T5B-PG-PR5, #1210). Route key `ulid` (Rule 10).
 *
 * Terlingkup ke perusahaan aktif + cabang operator; di luar cakupan = 404 seragam, dicek SEBELUM
 * validasi payload atau mutasi (anti-oracle lintas perusahaan/cabang). Karena itu middleware 403
 * generik `ResolvesCompanyScope` sengaja tidak dipasang.
 */
class PaymentIntentController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    private const SORTABLE = ['created_at', 'expires_at', 'paid_at', 'status', 'requested_amount'];

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [];
    }

    public function index(Request $request): JsonResponse
    {
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? (string) $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $status = $request->query('status');
        $search = $request->query('search');
        $invoiceId = $request->query('customer_invoice_id');
        $perPage = max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));

        $intents = $this->scopedQuery($request)
            ->when(is_string($status) && $status !== '', fn (Builder $q) => $q->where('status', $status))
            ->when(is_string($search) && $search !== '', fn (Builder $q) => $q->where('merchant_reference', 'like', '%' . $search . '%'))
            ->when(is_scalar($invoiceId) && ctype_digit((string) $invoiceId), fn (Builder $q) => $q->where('customer_invoice_id', (int) $invoiceId))
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            ...$intents->toArray(),
            'data' => $intents->getCollection()->map(fn (PaymentIntent $intent): array => $this->serialize($intent))->values()->all(),
        ]);
    }

    public function store(Request $request, CreatePaymentIntentAction $action): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        // Hanya bentuk payload (tanpa aturan `exists`): kepemilikan dicek manual agar lintas
        // perusahaan/cabang menjawab 404 seragam, bukan 422 yang membocorkan keberadaan data.
        $validated = $request->validate([
            'customer_invoice_id' => ['bail', 'required', 'integer', 'min:1'],
            'payment_gateway_config_id' => ['bail', 'required', 'integer', 'min:1'],
            'channel_category' => ['bail', 'required', 'string', 'max:32'],
            'channel_code' => ['bail', 'required', 'string', 'max:32'],
            'idempotency_key' => ['bail', 'required', 'string', 'min:8', 'max:64'],
            'customer_subscription_id' => ['bail', 'nullable', 'integer', 'min:1'],
        ]);

        $invoice = $this->scopedInvoice($request, (int) $validated['customer_invoice_id']);
        $config = PaymentGatewayConfig::query()
            ->whereKey((int) $validated['payment_gateway_config_id'])
            ->where('company_id', $companyId)
            ->first() ?? throw new NotFoundHttpException;

        $intent = $action->execute(
            $invoice,
            $config,
            (string) $validated['channel_category'],
            (string) $validated['channel_code'],
            (string) $validated['idempotency_key'],
            Auth::user(),
            isset($validated['customer_subscription_id']) ? (int) $validated['customer_subscription_id'] : null,
        );

        return response()->json(['data' => $this->serialize($intent)], $intent->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, PaymentIntent $paymentIntent): JsonResponse
    {
        $this->ensureInScope($request, $paymentIntent);

        return response()->json(['data' => $this->serialize($paymentIntent)]);
    }

    public function cancel(Request $request, PaymentIntent $paymentIntent, CancelActivePaymentIntentsAction $action): JsonResponse
    {
        $this->ensureInScope($request, $paymentIntent);

        if (! $action->cancelIntent($paymentIntent)) {
            throw ApiErrorException::translated(422, 'payment_gateway.intent_not_cancellable', 'payment_gateway_api.intent_not_cancellable');
        }

        return response()->json(['data' => $this->serialize($paymentIntent->refresh())]);
    }

    public function inquire(
        Request $request,
        PaymentIntent $paymentIntent,
        PaymentGatewayManager $manager,
        SettlePaymentIntentAction $settle,
    ): JsonResponse {
        $this->ensureInScope($request, $paymentIntent);

        $config = PaymentGatewayConfig::query()->findOrFail($paymentIntent->payment_gateway_config_id);

        try {
            $result = $manager->forConfig($config)->inquireStatus($config, $paymentIntent);
        } catch (Throwable $e) {
            Log::warning('payment_gateway.inquire_failed', [
                'payment_intent_id' => $paymentIntent->id,
                'driver' => $config->driver,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw new ApiErrorException(502, 'payment_gateway.provider_request_failed', __('payment_gateway_api.provider_request_failed'), $e);
        }

        if ($result->status !== GatewayStatusInquiryResult::STATUS_PENDING) {
            $paymentIntent = $settle->execute(
                $paymentIntent->id,
                $result->status,
                $result->paidGrossAmount,
                $result->gatewayFeeAmount,
                $result->paidAt,
            );
        }

        return response()->json(['data' => $this->serialize($paymentIntent)]);
    }

    public function replayLatePeriod(Request $request, PaymentIntent $paymentIntent, SettlePaymentIntentAction $settle): JsonResponse
    {
        $this->ensureInScope($request, $paymentIntent);

        if ($paymentIntent->status !== PaymentIntent::STATUS_LATE_PERIOD_REVIEW) {
            throw ApiErrorException::translated(422, 'payment_gateway.intent_not_in_review', 'payment_gateway_api.intent_not_in_review');
        }

        $settled = $settle->replay($paymentIntent);

        if ($settled->status === PaymentIntent::STATUS_LATE_PERIOD_REVIEW) {
            throw ApiErrorException::translated(422, 'payment_gateway.period_still_closed', 'payment_gateway_api.period_still_closed');
        }

        return response()->json(['data' => $this->serialize($settled)]);
    }

    /**
     * @return Builder<PaymentIntent>
     */
    private function scopedQuery(Request $request): Builder
    {
        $companyId = $this->activeCompanyId($request);
        $query = PaymentIntent::query()->where('company_id', $companyId);
        $branchId = $this->operatorBranchId($companyId);

        return $branchId === null ? $query : $query->where('branch_id', $branchId);
    }

    private function scopedInvoice(Request $request, int $invoiceId): CustomerInvoice
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->operatorBranchId($companyId);

        return CustomerInvoice::query()
            ->whereKey($invoiceId)
            ->where('company_id', $companyId)
            ->when($branchId !== null, fn (Builder $q) => $q->where('branch_id', $branchId))
            ->first() ?? throw new NotFoundHttpException;
    }

    private function ensureInScope(Request $request, PaymentIntent $intent): void
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->operatorBranchId($companyId);

        if ((int) $intent->company_id !== $companyId || ($branchId !== null && (int) $intent->branch_id !== $branchId)) {
            throw new NotFoundHttpException;
        }
    }

    private function operatorBranchId(int $companyId): ?int
    {
        try {
            return app(BranchScopeResolver::class)->resolve(Auth::user(), null, companyId: $companyId);
        } catch (ApiErrorException) {
            // Cabang operator di luar perusahaan aktif: perlakukan sebagai tidak ada (404 seragam).
            throw new NotFoundHttpException;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(PaymentIntent $intent): array
    {
        return [
            'id' => $intent->id,
            'ulid' => $intent->ulid,
            'company_id' => $intent->company_id,
            'branch_id' => $intent->branch_id,
            'payment_gateway_config_id' => $intent->payment_gateway_config_id,
            'customer_id' => $intent->customer_id,
            'customer_invoice_id' => $intent->customer_invoice_id,
            'customer_subscription_id' => $intent->customer_subscription_id,
            'merchant_reference' => $intent->merchant_reference,
            'channel_category' => $intent->channel_category,
            'channel_code' => $intent->channel_code,
            'currency' => $intent->currency,
            'exchange_rate' => (string) $intent->exchange_rate,
            'requested_amount' => (string) $intent->requested_amount,
            'customer_surcharge_amount' => (string) $intent->customer_surcharge_amount,
            'paid_gross_amount' => (string) $intent->paid_gross_amount,
            'gateway_fee_amount' => (string) $intent->gateway_fee_amount,
            'net_settled_amount' => (string) $intent->net_settled_amount,
            'presentation_payload' => $intent->presentation_payload,
            'status' => $intent->status,
            'ar_receipt_id' => $intent->ar_receipt_id,
            'fee_journal_entry_id' => $intent->fee_journal_entry_id,
            'expires_at' => $intent->expires_at->toIso8601String(),
            'paid_at' => $intent->paid_at?->toIso8601String(),
            'cancelled_at' => $intent->cancelled_at?->toIso8601String(),
            'created_at' => $intent->created_at?->toIso8601String(),
        ];
    }
}

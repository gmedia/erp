<?php

namespace App\Http\Controllers\Portal;

use App\Actions\PaymentGateway\CancelActivePaymentIntentsAction;
use App\Actions\PaymentGateway\CreatePaymentIntentAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithCustomerPortal;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\TaxInvoice;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Faktur, faktur pajak, dan pembayaran online pelanggan portal (T5B-PR2, #1293).
 *
 * Parameter rute selalu ULID dan diresolusi manual dengan scope `(company_id, customer_id)` dari
 * akun portal; id numerik legacy tidak pernah diterima. Pembayaran online didelegasikan ke
 * `CreatePaymentIntentAction` / `PaymentGatewayManager` — controller ini tidak mengenal merek
 * penyedia mana pun.
 */
class CustomerPortalInvoiceController extends Controller
{
    use InteractsWithCustomerPortal;

    /**
     * Status faktur pajak yang sudah disetujui/terbit dan boleh dilihat pelanggan.
     *
     * @var list<string>
     */
    private const CUSTOMER_VISIBLE_TAX_STATUSES = [
        TaxInvoice::STATUS_READY_TO_EXPORT,
        TaxInvoice::STATUS_EXPORTED,
        TaxInvoice::STATUS_REPORTED,
    ];

    /**
     * Instruksi pembayaran yang masih bisa dilanjutkan pelanggan.
     *
     * @var list<string>
     */
    private const ACTIVE_INTENT_STATUSES = [
        PaymentIntent::STATUS_CREATED,
        PaymentIntent::STATUS_AWAITING_PAYMENT,
    ];

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);
        $status = $request->query('status');
        $search = $request->query('search');

        $invoices = CustomerInvoice::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('status', self::VISIBLE_INVOICE_STATUSES)
            ->when(
                is_string($status) && in_array($status, self::VISIBLE_INVOICE_STATUSES, true),
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when(
                is_string($search) && trim($search) !== '',
                fn (Builder $query) => $query->where('invoice_number', 'like', '%' . trim($search) . '%'),
            )
            ->orderByDesc('invoice_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json([
            ...$invoices->toArray(),
            'data' => $invoices->getCollection()
                ->map(fn (CustomerInvoice $invoice): array => $this->serializeInvoice($invoice))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, string $invoiceUlid): JsonResponse
    {
        $invoice = $this->resolvePortalInvoice($request, $invoiceUlid);
        $invoice->load(['items.product:id,name,code', 'items.unit:id,name']);

        return response()->json([
            'data' => [
                ...$this->serializeInvoice($invoice),
                'notes' => $invoice->notes,
                'items' => $invoice->items
                    ->map(fn (CustomerInvoiceItem $item): array => $this->serializeInvoiceItem($item))
                    ->values()
                    ->all(),
                'tax_invoices' => $this->visibleTaxInvoices($invoice)
                    ->map(fn (TaxInvoice $taxInvoice): array => $this->serializeTaxInvoice($taxInvoice))
                    ->values()
                    ->all(),
                'active_payment_intents' => $this->activePaymentIntents($invoice)
                    ->map(fn (PaymentIntent $intent): array => $this->serializePaymentIntent($intent))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    /**
     * Data faktur pajak (JSON siap cetak/unduh) untuk satu faktur pelanggan.
     */
    public function taxInvoice(Request $request, string $invoiceUlid): JsonResponse
    {
        $invoice = $this->resolvePortalInvoice($request, $invoiceUlid);
        $taxInvoices = $this->visibleTaxInvoices($invoice);

        if ($taxInvoices->isEmpty()) {
            throw ApiErrorException::translated(404, 'portal.tax_invoice_not_available', 'portal.tax_invoice_not_available');
        }

        return response()->json([
            'data' => $taxInvoices
                ->map(fn (TaxInvoice $taxInvoice): array => $this->serializeTaxInvoice($taxInvoice))
                ->values()
                ->all(),
        ]);
    }

    /**
     * Memulai (atau mengembalikan) instruksi VA/QRIS idempoten untuk faktur yang belum lunas.
     */
    public function pay(
        Request $request,
        string $invoiceUlid,
        CreatePaymentIntentAction $action,
        CancelActivePaymentIntentsAction $cancelAction,
    ): JsonResponse {
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);

        // Faktur non-visible (draf/batal/void/lunas) tetap diresolusi ketat per pemilik agar
        // pelanggan menerima 422 yang jelas; ULID milik pihak lain tetap 404.
        $invoice = CustomerInvoice::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->where('ulid', $this->normalizeUlid($invoiceUlid))
            ->first();

        if ($invoice === null) {
            throw $this->portalNotFound();
        }

        if (in_array($invoice->status, ['draft', 'cancelled', 'void', 'paid'], true)
            || bccomp($this->outstandingBalance($invoice), '0.00', 2) <= 0) {
            throw ApiErrorException::translated(422, 'payment_gateway.invoice_not_payable', 'payment_gateway_api.invoice_not_payable');
        }

        $validated = $request->validate([
            'channel_category' => ['bail', 'required', 'string', 'in:virtual_account,qris'],
            'channel_code' => ['bail', 'required', 'string', 'max:32'],
            'idempotency_key' => ['bail', 'nullable', 'string', 'min:8', 'max:64'],
        ]);

        $category = (string) $validated['channel_category'];
        $code = (string) $validated['channel_code'];
        $explicitKey = isset($validated['idempotency_key']) ? (string) $validated['idempotency_key'] : null;

        $config = $this->resolveGatewayConfig($companyId, $category, $code);

        /** @var array{intent: PaymentIntent, reused: bool} $result */
        $result = Cache::lock("portal-pay:{$companyId}:{$invoice->id}", 10)->block(
            5,
            /**
             * @return array{intent: PaymentIntent, reused: bool}
             */
            function () use ($invoice, $action, $cancelAction, $config, $category, $code, $explicitKey, $companyId): array {
                $fresh = CustomerInvoice::query()->whereKey($invoice->id)->firstOrFail();

                // Replay eksplisit diserahkan ke aksi agar assertReplayable() membedakan replay sah
                // dengan 422 konflik idempotency key.
                if ($explicitKey !== null && PaymentIntent::query()
                    ->where('company_id', $companyId)
                    ->where('idempotency_key', $explicitKey)
                    ->exists()) {
                    $intent = $action->execute($fresh, $config, $category, $code, $explicitKey, null);

                    return ['intent' => $intent, 'reused' => ! $intent->wasRecentlyCreated];
                }

                $payable = $this->outstandingBalance($fresh);

                if (bccomp($payable, '0.00', 2) <= 0) {
                    throw ApiErrorException::translated(422, 'payment_gateway.invoice_not_payable', 'payment_gateway_api.invoice_not_payable');
                }

                $active = $this->activePaymentIntents($fresh);

                $reusable = $active->first(fn (PaymentIntent $intent): bool => $intent->channel_category === $category
                    && $intent->channel_code === $code
                    && bccomp(
                        bcsub($this->decimal($intent->requested_amount), $this->decimal($intent->customer_surcharge_amount), 2),
                        $payable,
                        2,
                    ) === 0);

                if ($reusable !== null) {
                    return ['intent' => $reusable, 'reused' => true];
                }

                // Pindah kanal atau nominal berubah (penerimaan/nota kredit parsial): batalkan
                // instruksi lama agar paling banyak satu instruksi aktif per faktur.
                $cancelAction->execute($fresh);

                $intent = $action->execute($fresh, $config, $category, $code, $explicitKey ?? (string) Str::ulid(), null);

                return ['intent' => $intent, 'reused' => ! $intent->wasRecentlyCreated];
            },
        );

        return response()->json([
            'data' => $this->serializePaymentIntent($result['intent']),
            'reused' => $result['reused'],
        ], $result['intent']->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeInvoice(CustomerInvoice $invoice): array
    {
        $outstanding = $this->outstandingBalance($invoice);

        return [
            'id' => $invoice->id,
            'ulid' => $invoice->ulid,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'payment_terms' => $invoice->payment_terms,
            'currency' => $invoice->currency,
            'exchange_rate' => $this->money($invoice->exchange_rate),
            'subtotal' => $this->money($invoice->subtotal),
            'tax_amount' => $this->money($invoice->tax_amount),
            'discount_amount' => $this->money($invoice->discount_amount),
            'grand_total' => $this->money($invoice->grand_total),
            'amount_received' => $this->money($invoice->amount_received),
            'credit_note_amount' => $this->money($invoice->credit_note_amount),
            'withholding_tax_amount' => $this->money($invoice->withholding_tax_amount),
            'down_payment_applied' => $this->money($invoice->down_payment_applied),
            'amount_due' => $this->money($invoice->amount_due),
            'outstanding_amount' => $outstanding,
            'status' => $invoice->status,
            'is_overdue' => $invoice->due_date->lt(now()->startOfDay())
                && bccomp($outstanding, '0.00', 2) > 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeInvoiceItem(CustomerInvoiceItem $item): array
    {
        $lineTotal = $this->decimal($item->line_total);
        $taxPercent = $this->decimal($item->tax_percent);

        // `line_total` sudah inklusif pajak (CalculatesTransactionLineTotals), jadi pajak baris
        // dihitung ulang dari komponen dasar agar tidak terjadi pajak atas pajak.
        $gross = bcmul($this->decimal($item->quantity), $this->decimal($item->unit_price), 6);
        $taxable = bcdiv(bcmul($gross, bcsub('100', $this->decimal($item->discount_percent), 6), 10), '100', 6);
        $taxAmount = BcMath::round(bcdiv(bcmul($taxable, $taxPercent, 10), '100', 6), 2);

        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'product_name' => $item->product?->name,
            'description' => $item->description,
            'quantity' => $this->money($item->quantity),
            'unit_name' => $item->unit?->name,
            'unit_price' => $this->money($item->unit_price),
            'discount_percent' => $this->money($item->discount_percent),
            'tax_percent' => $this->money($taxPercent),
            'tax_amount' => $taxAmount,
            'line_total' => $this->money($lineTotal),
            'notes' => $item->notes,
        ];
    }

    /**
     * @return Collection<int, TaxInvoice>
     */
    private function visibleTaxInvoices(CustomerInvoice $invoice): Collection
    {
        return TaxInvoice::query()
            ->where('company_id', $invoice->company_id)
            ->where('source_type', CustomerInvoice::class)
            ->where('source_id', $invoice->id)
            ->where('direction', TaxInvoice::DIRECTION_OUTPUT)
            ->whereIn('status', self::CUSTOMER_VISIBLE_TAX_STATUSES)
            ->orderByDesc('tax_date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return Collection<int, PaymentIntent>
     */
    private function activePaymentIntents(CustomerInvoice $invoice): Collection
    {
        return PaymentIntent::query()
            ->where('company_id', $invoice->company_id)
            ->where('customer_id', $invoice->customer_id)
            ->where('customer_invoice_id', $invoice->id)
            ->whereIn('status', self::ACTIVE_INTENT_STATUSES)
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeTaxInvoice(TaxInvoice $taxInvoice): array
    {
        return [
            'id' => $taxInvoice->id,
            'ulid' => $taxInvoice->ulid,
            'document_kind' => $taxInvoice->document_kind,
            'tax_invoice_number' => $taxInvoice->tax_invoice_number,
            'transaction_code' => $taxInvoice->transaction_code,
            'replacement_sequence' => $taxInvoice->replacement_sequence,
            'tax_date' => $taxInvoice->tax_date->toDateString(),
            'tax_period_month' => $taxInvoice->tax_period_month,
            'tax_period_year' => $taxInvoice->tax_period_year,
            'counterparty_name' => $taxInvoice->counterparty_name,
            'counterparty_npwp_16' => $taxInvoice->counterparty_npwp_16,
            'counterparty_address' => $taxInvoice->counterparty_address,
            'currency' => $taxInvoice->currency,
            'tax_exchange_rate' => $this->money($taxInvoice->tax_exchange_rate),
            'dpp_idr' => $this->money($taxInvoice->dpp_idr),
            'ppn_idr' => $this->money($taxInvoice->ppn_idr),
            'ppnbm_idr' => $this->money($taxInvoice->ppnbm_idr),
            'status' => $taxInvoice->status,
            'approved_at' => $taxInvoice->approved_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePaymentIntent(PaymentIntent $intent): array
    {
        return [
            'id' => $intent->id,
            'ulid' => $intent->ulid,
            'merchant_reference' => $intent->merchant_reference,
            'channel_category' => $intent->channel_category,
            'channel_code' => $intent->channel_code,
            'currency' => $intent->currency,
            'requested_amount' => $this->money($intent->requested_amount),
            'customer_surcharge_amount' => $this->money($intent->customer_surcharge_amount),
            'status' => $intent->status,
            'presentation_payload' => $intent->presentation_payload,
            'expires_at' => $intent->expires_at->toIso8601String(),
            'paid_at' => $intent->paid_at?->toIso8601String(),
        ];
    }

    /**
     * Konfigurasi gateway aktif yang driver-nya terdaftar dan mendukung kanal diminta; tanpa
     * konfigurasi yang bisa dipakai = 422 bersih.
     */
    private function resolveGatewayConfig(int $companyId, string $category, string $code): PaymentGatewayConfig
    {
        $manager = app(PaymentGatewayManager::class);

        $configs = PaymentGatewayConfig::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (PaymentGatewayConfig $config): bool => $manager->has((string) $config->driver));

        if ($configs->isEmpty()) {
            throw ApiErrorException::translated(422, 'portal.payment_gateway_unavailable', 'portal.payment_gateway_unavailable');
        }

        foreach ($configs as $config) {
            if ($this->configSupportsChannel((array) ($config->supported_channels ?? []), $category, $code)) {
                return $config;
            }
        }

        throw ApiErrorException::translated(422, 'payment_gateway.channel_not_supported', 'payment_gateway_api.channel_not_supported');
    }

    /**
     * Bentuk `supported_channels`: peta `[kategori][kode] => konfigurasi` atau daftar `[kategori] => [kode, ...]`.
     *
     * @param  array<int|string, mixed>  $channels
     */
    private function configSupportsChannel(array $channels, string $category, string $code): bool
    {
        $supported = $channels[$category] ?? null;

        if (! is_array($supported)) {
            return false;
        }

        if (array_key_exists($code, $supported)) {
            $entry = $supported[$code];

            if ($entry === false) {
                return false;
            }

            return ! is_array($entry)
                || ! array_key_exists('is_active', $entry)
                || filter_var($entry['is_active'], FILTER_VALIDATE_BOOLEAN);
        }

        return in_array($code, $supported, true);
    }
}

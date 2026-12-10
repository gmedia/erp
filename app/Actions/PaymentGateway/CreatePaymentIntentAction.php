<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\Exceptions\ApiErrorException;
use App\Models\CustomerInvoice;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Support\Accounting\BcMath;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Menerbitkan instruksi pembayaran (VA, QRIS, e-wallet, payment link) atas satu faktur piutang.
 *
 * Baris `payment_intents` disimpan sinkron (status `created`) SEBELUM panggilan HTTP keluar,
 * sehingga webhook yang datang sangat cepat selalu menemukan barisnya. Karena itu aksi ini
 * sengaja tidak membungkus panggilan driver dalam DB::transaction().
 */
class CreatePaymentIntentAction
{
    private const NON_PAYABLE_STATUSES = ['draft', 'cancelled', 'void', 'paid'];

    public function __construct(private readonly PaymentGatewayManager $manager) {}

    public function execute(
        CustomerInvoice $invoice,
        PaymentGatewayConfig $config,
        string $channelCategory,
        string $channelCode,
        string $idempotencyKey,
        ?User $actor = null,
        ?int $customerSubscriptionId = null,
    ): PaymentIntent {
        $this->assertConfigUsable($invoice, $config);

        $existing = $this->findByIdempotencyKey($invoice, $idempotencyKey);
        if ($existing !== null) {
            return $this->assertSameInvoice($existing, $invoice);
        }

        $this->assertInvoicePayable($invoice);
        $this->assertCurrencySupported($invoice, $channelCategory);

        $driver = $this->manager->forConfig($config);

        $amountDue = (string) $invoice->amount_due;
        $surcharge = $this->customerSurcharge($config, $channelCategory, $channelCode, $amountDue);
        $requestedAmount = bcadd($amountDue, $surcharge, 2);

        $intent = $this->persistCreated(
            $invoice,
            $config,
            $channelCategory,
            $channelCode,
            $idempotencyKey,
            $requestedAmount,
            $surcharge,
            $actor,
            $customerSubscriptionId,
        );

        if (! $intent->wasRecentlyCreated) {
            return $this->assertSameInvoice($intent, $invoice);
        }

        return $this->dispatchToDriver($driver, $config, $invoice, $intent);
    }

    private function assertConfigUsable(CustomerInvoice $invoice, PaymentGatewayConfig $config): void
    {
        if ($invoice->company_id === null || (int) $config->company_id !== (int) $invoice->company_id) {
            throw ApiErrorException::translated(404, 'payment_gateway.config_not_found', 'payment_gateway_api.config_not_found');
        }

        if ($config->is_active !== true) {
            throw ApiErrorException::translated(422, 'payment_gateway.config_inactive', 'payment_gateway_api.config_inactive');
        }
    }

    private function findByIdempotencyKey(CustomerInvoice $invoice, string $idempotencyKey): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->where('company_id', $invoice->company_id)
            ->where('idempotency_key', $idempotencyKey)
            ->first();
    }

    private function assertSameInvoice(PaymentIntent $intent, CustomerInvoice $invoice): PaymentIntent
    {
        if ((int) $intent->customer_invoice_id !== (int) $invoice->id) {
            throw ApiErrorException::translated(422, 'payment_gateway.idempotency_key_conflict', 'payment_gateway_api.idempotency_key_conflict');
        }

        return $intent;
    }

    private function assertInvoicePayable(CustomerInvoice $invoice): void
    {
        if (in_array($invoice->status, self::NON_PAYABLE_STATUSES, true)
            || bccomp((string) $invoice->amount_due, '0.00', 2) <= 0) {
            throw ApiErrorException::translated(422, 'payment_gateway.invoice_not_payable', 'payment_gateway_api.invoice_not_payable');
        }
    }

    private function assertCurrencySupported(CustomerInvoice $invoice, string $channelCategory): void
    {
        $domesticCategories = (array) config('payment-gateways.domestic_idr_only_categories', []);

        if (in_array($channelCategory, $domesticCategories, true) && strtoupper((string) $invoice->currency) !== 'IDR') {
            throw ApiErrorException::translated(
                422,
                'payment_gateway.currency_not_supported_by_channel',
                'payment_gateway_api.currency_not_supported_by_channel',
            );
        }
    }

    /**
     * Biaya layanan transparan yang ditanggung pelanggan. Konfigurasi kanal pada
     * `supported_channels[kategori][kode]` boleh memuat `flat_fee` dan/atau `percent_fee`
     * (persen, mis. "0.70" = 0,70%). Mode `merchant` selalu 0.00.
     */
    private function customerSurcharge(PaymentGatewayConfig $config, string $category, string $code, string $amountDue): string
    {
        if ($config->fee_bearing_mode !== PaymentGatewayConfig::FEE_BEARING_CUSTOMER) {
            return '0.00';
        }

        $channel = $config->supported_channels[$category][$code] ?? null;
        if (! is_array($channel)) {
            return '0.00';
        }

        $flat = $this->decimalOrZero($channel['flat_fee'] ?? null);
        $percent = $this->decimalOrZero($channel['percent_fee'] ?? null);

        $percentPart = bcdiv(bcmul($amountDue, $percent, 6), '100', 6);

        return BcMath::round(bcadd($flat, $percentPart, 6), 2);
    }

    private function decimalOrZero(mixed $value): string
    {
        if (! is_int($value) && ! is_string($value) && ! is_float($value)) {
            return '0';
        }

        $string = is_float($value) ? rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') : (string) $value;

        return preg_match('/^\d{1,12}(\.\d{1,6})?$/', $string) === 1 ? $string : '0';
    }

    private function persistCreated(
        CustomerInvoice $invoice,
        PaymentGatewayConfig $config,
        string $channelCategory,
        string $channelCode,
        string $idempotencyKey,
        string $requestedAmount,
        string $surcharge,
        ?User $actor,
        ?int $customerSubscriptionId,
    ): PaymentIntent {
        $ulid = strtolower((string) Str::ulid());

        $intent = new PaymentIntent([
            'company_id' => $invoice->company_id,
            'branch_id' => $invoice->branch_id,
            'payment_gateway_config_id' => $config->id,
            'customer_id' => $invoice->customer_id,
            'customer_invoice_id' => $invoice->id,
            'customer_subscription_id' => $customerSubscriptionId,
            'merchant_reference' => 'PI-' . strtoupper($ulid),
            'idempotency_key' => $idempotencyKey,
            'channel_category' => $channelCategory,
            'channel_code' => $channelCode,
            'currency' => strtoupper((string) $invoice->currency),
            'exchange_rate' => (string) ($invoice->exchange_rate ?? '1.000000'),
            'requested_amount' => $requestedAmount,
            'customer_surcharge_amount' => $surcharge,
            'status' => PaymentIntent::STATUS_CREATED,
            'expires_at' => now()->addMinutes((int) config('payment-gateways.default_intent_ttl_minutes', 1440)),
            'created_by' => $actor?->id,
        ]);
        $intent->ulid = $ulid;

        try {
            $intent->save();
        } catch (UniqueConstraintViolationException $e) {
            // Permintaan paralel dengan idempotency key sama: kembalikan baris pemenang.
            $winner = $this->findByIdempotencyKey($invoice, $idempotencyKey);
            if ($winner === null) {
                throw $e;
            }

            return $winner;
        }

        return $intent;
    }

    private function dispatchToDriver(
        PaymentGatewayDriver $driver,
        PaymentGatewayConfig $config,
        CustomerInvoice $invoice,
        PaymentIntent $intent,
    ): PaymentIntent {
        $customer = $invoice->customer;

        $input = new CreatePaymentIntentInput(
            merchantReference: $intent->merchant_reference,
            amount: (string) $intent->requested_amount,
            currency: (string) $intent->currency,
            channelCategory: $intent->channel_category,
            channelCode: $intent->channel_code,
            expiresAt: $intent->expires_at,
            description: 'Invoice ' . ($invoice->invoice_number ?? $invoice->id),
            customerName: (string) ($customer->name ?? ''),
            customerEmail: $customer->email ?? null,
            customerPhone: $customer->phone ?? null,
        );

        try {
            $result = $driver->createIntent($config, $input);
        } catch (Throwable $e) {
            $intent->update(['status' => PaymentIntent::STATUS_FAILED]);

            Log::warning('payment_gateway.create_intent_failed', [
                'payment_intent_id' => $intent->id,
                'driver' => $config->driver,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw new ApiErrorException(
                502,
                'payment_gateway.provider_request_failed',
                __('payment_gateway_api.provider_request_failed'),
                $e,
            );
        }

        $intent->update([
            'provider_intent_id' => $result->providerIntentId,
            'presentation_payload' => $result->presentation,
            'expires_at' => $result->expiresAt ?? $intent->expires_at,
            'status' => PaymentIntent::STATUS_AWAITING_PAYMENT,
        ]);

        return $intent;
    }
}

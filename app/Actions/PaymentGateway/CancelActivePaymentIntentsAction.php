<?php

declare(strict_types=1);

namespace App\Actions\PaymentGateway;

use App\Models\CustomerInvoice;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Membatalkan seluruh instruksi pembayaran aktif (`created` / `awaiting_payment`) milik satu faktur,
 * mis. saat faktur dibatalkan/void. Kegagalan di sisi penyedia dicatat ke log dan tidak menghalangi
 * pembatalan lokal (instruksi bisa saja sudah kedaluwarsa di penyedia).
 */
class CancelActivePaymentIntentsAction
{
    public function __construct(private readonly PaymentGatewayManager $manager) {}

    /**
     * @return int jumlah instruksi yang dibatalkan secara lokal
     */
    public function execute(CustomerInvoice $invoice): int
    {
        $intents = PaymentIntent::query()
            ->with('paymentGatewayConfig')
            ->where('customer_invoice_id', $invoice->id)
            ->whereIn('status', [PaymentIntent::STATUS_CREATED, PaymentIntent::STATUS_AWAITING_PAYMENT])
            ->get();

        $cancelled = 0;

        foreach ($intents as $intent) {
            $this->cancelRemote($intent);

            // Kondisional: pelunasan webhook yang masuk bersamaan tidak boleh ditimpa menjadi `cancelled`.
            $cancelled += PaymentIntent::query()
                ->whereKey($intent->id)
                ->whereIn('status', [PaymentIntent::STATUS_CREATED, PaymentIntent::STATUS_AWAITING_PAYMENT])
                ->update([
                    'status' => PaymentIntent::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                ]);
        }

        return $cancelled;
    }

    private function cancelRemote(PaymentIntent $intent): void
    {
        /** @var PaymentGatewayConfig|null $config */
        $config = $intent->paymentGatewayConfig;

        // Tanpa ID penyedia, instruksi belum pernah terbit di sisi penyedia.
        if ($config === null || $intent->provider_intent_id === null) {
            return;
        }

        try {
            $this->manager->forConfig($config)->cancelIntent($config, $intent);
        } catch (Throwable $e) {
            Log::warning('payment_gateway.cancel_intent_failed', [
                'payment_intent_id' => $intent->id,
                'driver' => $config->driver,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }
}

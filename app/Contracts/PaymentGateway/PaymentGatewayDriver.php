<?php

declare(strict_types=1);

namespace App\Contracts\PaymentGateway;

use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use Illuminate\Http\Request;

interface PaymentGatewayDriver
{
    public function driverKey(): string;

    /**
     * Membuat instruksi tagihan (VA, QRIS string, atau URL redirect pembayaran)
     * menggunakan kredensial terenkripsi milik satu perusahaan.
     */
    public function createIntent(
        PaymentGatewayConfig $config,
        CreatePaymentIntentInput $input,
    ): GatewayIntentResult;

    /**
     * Membatalkan instruksi pembayaran aktif pada sisi penyedia bila didukung protokol.
     */
    public function cancelIntent(
        PaymentGatewayConfig $config,
        PaymentIntent $intent,
    ): void;

    /**
     * Inkuiri status server-to-server untuk rekonsiliasi aktif atau verifikasi silang callback.
     */
    public function inquireStatus(
        PaymentGatewayConfig $config,
        PaymentIntent $intent,
    ): GatewayStatusInquiryResult;

    /**
     * Memverifikasi tanda tangan/token kriptografis webhook secara constant-time (hash_equals)
     * dan menormalisasi payload ke DTO kanonis ERP. Melempar WebhookSignatureException bila gagal.
     */
    public function verifyAndParseWebhook(
        PaymentGatewayConfig $config,
        Request $request,
    ): VerifiedWebhookPayload;
}

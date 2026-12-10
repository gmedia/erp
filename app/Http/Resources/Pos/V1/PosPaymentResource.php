<?php

namespace App\Http\Resources\Pos\V1;

use App\Models\PosPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi pembayaran POS native (T6C-POS-PR7, #1256). Nominal tetap string desimal.
 *
 * @mixin PosPayment
 */
class PosPaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'pos_order_id' => $this->pos_order_id,
            'payment_method' => $this->payment_method,
            'amount' => (string) $this->amount,
            'mdr_fee_amount' => (string) $this->mdr_fee_amount,
            'net_amount' => (string) $this->net_amount,
            'target_account_id' => $this->target_account_id,
            'payment_intent_id' => $this->payment_intent_id,
            'external_reference' => $this->external_reference,
            'proof_status' => $this->proof_status,
            'proof_upload_path' => $this->proof_upload_path,
            'paid_at' => $this->paid_at->toIso8601String(),
            'payment_intent' => $this->whenLoaded('paymentIntent', fn (): ?array => $this->paymentIntent === null ? null : [
                'id' => $this->paymentIntent->id,
                'ulid' => $this->paymentIntent->ulid,
                'status' => $this->paymentIntent->status,
                'provider_intent_id' => $this->paymentIntent->provider_intent_id,
                'requested_amount' => (string) $this->paymentIntent->requested_amount,
                'presentation_payload' => $this->paymentIntent->presentation_payload,
                'expires_at' => $this->paymentIntent->expires_at->toIso8601String(),
            ]),
        ];
    }
}

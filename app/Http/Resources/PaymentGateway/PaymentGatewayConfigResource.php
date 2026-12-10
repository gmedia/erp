<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentGateway;

use App\Models\Account;
use App\Models\PaymentGatewayConfig;
use App\Support\PaymentGateway\PaymentGatewayCredentialCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi konfigurasi payment gateway untuk admin. TIDAK PERNAH memuat isi
 * `credentials_encrypted` maupun `webhook_secret_encrypted`; hanya indikator boolean dan daftar
 * kunci kredensial yang sudah terisi.
 *
 * @mixin PaymentGatewayConfig
 */
class PaymentGatewayConfigResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $credentials = (array) $this->credentials_encrypted;
        $configuredKeys = PaymentGatewayCredentialCatalog::configuredKeys($credentials);

        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'company_id' => $this->company_id,
            'driver' => $this->driver,
            'display_label' => $this->display_label,
            'is_active' => $this->is_active,
            'is_sandbox' => $this->is_sandbox,
            'supported_channels' => $this->supported_channels,
            'fee_bearing_mode' => $this->fee_bearing_mode,
            'has_credentials' => $configuredKeys !== [],
            'configured_credential_keys' => $configuredKeys,
            'has_webhook_secret' => trim((string) $this->webhook_secret_encrypted) !== '',
            'webhook_url' => url("/api/webhooks/payment-gateways/{$this->driver}/{$this->ulid}"),
            'clearing_account_id' => $this->clearing_account_id,
            'settlement_bank_account_id' => $this->settlement_bank_account_id,
            'fee_expense_account_id' => $this->fee_expense_account_id,
            'clearing_account' => $this->accountSummary('clearingAccount'),
            'settlement_bank_account' => $this->accountSummary('settlementBankAccount'),
            'fee_expense_account' => $this->accountSummary('feeExpenseAccount'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, code: string, name: string}|null
     */
    private function accountSummary(string $relation): ?array
    {
        $account = $this->resource->relationLoaded($relation) ? $this->resource->getRelation($relation) : null;

        if (! $account instanceof Account) {
            return null;
        }

        return ['id' => $account->id, 'code' => $account->code, 'name' => $account->name];
    }
}

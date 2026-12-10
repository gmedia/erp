<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Konfigurasi adapter pembayaran online per perusahaan (T5B-PG-PR1, #1195).
 * Kredensial dan secret webhook terenkripsi dan tidak pernah diserialisasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $driver
 * @property string $display_label
 * @property bool $is_active
 * @property bool $is_sandbox
 * @property array<string, mixed> $credentials_encrypted
 * @property string $webhook_secret_encrypted
 * @property array<int|string, mixed> $supported_channels
 * @property string $fee_bearing_mode
 * @property int $clearing_account_id
 * @property int $settlement_bank_account_id
 * @property int $fee_expense_account_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PaymentGatewayConfig extends Model
{
    use HasPublicUlid;

    public const FEE_BEARING_MERCHANT = 'merchant';

    public const FEE_BEARING_CUSTOMER = 'customer';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'driver',
        'display_label',
        'is_active',
        'is_sandbox',
        'credentials_encrypted',
        'webhook_secret_encrypted',
        'supported_channels',
        'fee_bearing_mode',
        'clearing_account_id',
        'settlement_bank_account_id',
        'fee_expense_account_id',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'credentials_encrypted',
        'webhook_secret_encrypted',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function clearingAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'clearing_account_id');
    }

    public function settlementBankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'settlement_bank_account_id');
    }

    public function feeExpenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'fee_expense_account_id');
    }

    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credentials_encrypted' => 'encrypted:array',
            'webhook_secret_encrypted' => 'encrypted',
            'supported_channels' => 'array',
            'is_active' => 'boolean',
            'is_sandbox' => 'boolean',
        ];
    }
}

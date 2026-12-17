<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Konfigurasi konektor e-Meterai per perusahaan (T7B2-PR4, #1623).
 *
 * Nonaktif secara default (`driver = disabled`). Kredensial `api_key_encrypted` memakai cast
 * `encrypted`, tersembunyi dari serialisasi model, dan tidak pernah dikembalikan endpoint.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $driver
 * @property string|null $endpoint_url
 * @property string|null $client_id
 * @property string|null $api_key_encrypted
 * @property numeric $threshold_amount_idr
 * @property numeric $stamp_duty_amount_idr
 * @property bool $auto_post_journal
 * @property int|null $prepaid_account_id
 * @property int|null $expense_account_id
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Account|null $prepaidAccount
 * @property-read Account|null $expenseAccount
 *
 * @mixin \Eloquent
 */
class EmeteraiConfig extends Model
{
    use HasPublicUlid;

    public const DRIVER_DISABLED = 'disabled';

    public const DRIVER_GENERIC_HTTPS = 'generic_https';

    /**
     * @var list<string>
     */
    public const DRIVERS = [
        self::DRIVER_DISABLED,
        self::DRIVER_GENERIC_HTTPS,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'driver',
        'endpoint_url',
        'client_id',
        'api_key_encrypted',
        'threshold_amount_idr',
        'stamp_duty_amount_idr',
        'auto_post_journal',
        'prepaid_account_id',
        'expense_account_id',
        'is_active',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'driver' => self::DRIVER_DISABLED,
        'threshold_amount_idr' => '5000000.0000',
        'stamp_duty_amount_idr' => '10000.0000',
        'auto_post_journal' => false,
        'is_active' => false,
    ];

    /**
     * Kredensial tidak pernah ikut serialisasi model mentah.
     *
     * @var list<string>
     */
    protected $hidden = [
        'api_key_encrypted',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function prepaidAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'prepaid_account_id');
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'prepaid_account_id' => 'integer',
            'expense_account_id' => 'integer',
            'api_key_encrypted' => 'encrypted',
            'threshold_amount_idr' => 'decimal:4',
            'stamp_duty_amount_idr' => 'decimal:4',
            'auto_post_journal' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}

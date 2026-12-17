<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Koneksi Bank Indonesia SNAP BI per perusahaan (T7B2-PR2, #1621).
 *
 * Kredensial (`client_secret_encrypted`, `private_key_pem_encrypted`,
 * `webhook_secret_encrypted`) memakai cast `encrypted`, tersembunyi dari serialisasi
 * model, dan tidak pernah dikembalikan endpoint. URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $bank_account_id
 * @property string $name
 * @property string $provider_code
 * @property string $environment
 * @property string $base_url
 * @property string $token_path
 * @property string $balance_inquiry_path
 * @property string $bank_statement_path
 * @property string $account_no
 * @property string $partner_id
 * @property string $channel_id
 * @property string $client_id
 * @property string $client_secret_encrypted
 * @property string $private_key_pem_encrypted
 * @property string|null $bank_public_key_pem
 * @property string $inbound_signature_mode
 * @property string|null $webhook_secret_encrypted
 * @property array<int, string>|null $allowed_webhook_cidrs
 * @property bool $is_active
 * @property Carbon|null $last_synced_at
 * @property string|null $last_sync_status
 * @property string|null $last_sync_summary
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read Account $bankAccount
 * @property-read Collection<int, SnapBiWebhookEvent> $webhookEvents
 *
 * @mixin \Eloquent
 */
class SnapBiConnection extends Model
{
    use HasPublicUlid;

    public const DRIVER_SNAP_BI = 'snap_bi';

    public const DEFAULT_PROVIDER_CODE = 'snap_bi_generic';

    public const DEFAULT_CHANNEL_ID = '95221';

    public const ENVIRONMENT_SANDBOX = 'sandbox';

    public const ENVIRONMENT_PRODUCTION = 'production';

    public const INBOUND_MODE_ASYMMETRIC_RSA = 'asymmetric_rsa';

    public const INBOUND_MODE_SYMMETRIC_HMAC = 'symmetric_hmac';

    /**
     * @var list<string>
     */
    public const ENVIRONMENTS = [
        self::ENVIRONMENT_SANDBOX,
        self::ENVIRONMENT_PRODUCTION,
    ];

    /**
     * @var list<string>
     */
    public const INBOUND_SIGNATURE_MODES = [
        self::INBOUND_MODE_ASYMMETRIC_RSA,
        self::INBOUND_MODE_SYMMETRIC_HMAC,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'bank_account_id',
        'name',
        'provider_code',
        'environment',
        'base_url',
        'token_path',
        'balance_inquiry_path',
        'bank_statement_path',
        'account_no',
        'partner_id',
        'channel_id',
        'client_id',
        'client_secret_encrypted',
        'private_key_pem_encrypted',
        'bank_public_key_pem',
        'inbound_signature_mode',
        'webhook_secret_encrypted',
        'allowed_webhook_cidrs',
        'is_active',
        'last_synced_at',
        'last_sync_status',
        'last_sync_summary',
    ];

    /**
     * Kredensial tidak pernah ikut serialisasi model mentah.
     *
     * @var list<string>
     */
    protected $hidden = [
        'client_secret_encrypted',
        'private_key_pem_encrypted',
        'webhook_secret_encrypted',
    ];

    /**
     * Default in-memory sama dengan default kolom migrasi agar model baru langsung lengkap.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'provider_code' => self::DEFAULT_PROVIDER_CODE,
        'environment' => self::ENVIRONMENT_SANDBOX,
        'token_path' => '/openapi/v1.0/access-token/b2b',
        'balance_inquiry_path' => '/openapi/v1.0/balance-inquiry',
        'bank_statement_path' => '/openapi/v1.0/bank-statement',
        'channel_id' => self::DEFAULT_CHANNEL_ID,
        'inbound_signature_mode' => self::INBOUND_MODE_SYMMETRIC_HMAC,
        'is_active' => true,
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    /**
     * @return HasMany<SnapBiWebhookEvent, $this>
     */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(SnapBiWebhookEvent::class);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'bank_account_id' => 'integer',
            'client_secret_encrypted' => 'encrypted',
            'private_key_pem_encrypted' => 'encrypted',
            'webhook_secret_encrypted' => 'encrypted',
            'allowed_webhook_cidrs' => 'array',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }
}

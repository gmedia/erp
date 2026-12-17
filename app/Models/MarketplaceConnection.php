<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Koneksi marketplace (T6C-MKT-PR1, #1460): satu integrasi penyedia marketplace milik satu perusahaan.
 *
 * Kredensial API (`credentials`) dan rahasia webhook (`webhook_secret`) disimpan terenkripsi
 * dan disembunyikan dari serialisasi, sehingga tidak pernah ikut payload API atau log.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property string $provider
 * @property string $name
 * @property array<string, mixed>|null $credentials
 * @property string|null $webhook_secret
 * @property array<string, mixed>|null $config
 * @property bool $is_active
 * @property string $safety_buffer_qty
 * @property Carbon|null $last_synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Collection<int, MarketplaceProductMapping> $productMappings
 * @property-read Collection<int, MarketplaceOrderMapping> $orderMappings
 * @property-read Collection<int, MarketplaceSyncLog> $syncLogs
 *
 * @method static \Database\Factories\MarketplaceConnectionFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class MarketplaceConnection extends Model
{
    use HasFactory, HasPublicUlid;

    public const PROVIDER_SHOPEE = 'shopee';

    public const PROVIDER_TOKOPEDIA = 'tokopedia';

    public const PROVIDER_LAZADA = 'lazada';

    public const PROVIDER_TIKTOK_SHOP = 'tiktok_shop';

    public const PROVIDER_OTHER = 'other';

    /**
     * @var list<string>
     */
    public const PROVIDERS = [
        self::PROVIDER_SHOPEE,
        self::PROVIDER_TOKOPEDIA,
        self::PROVIDER_LAZADA,
        self::PROVIDER_TIKTOK_SHOP,
        self::PROVIDER_OTHER,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'provider',
        'name',
        'credentials',
        'webhook_secret',
        'config',
        'is_active',
        'safety_buffer_qty',
        'last_synced_at',
    ];

    /**
     * Kredensial dan rahasia webhook tidak pernah ikut serialisasi (toArray/toJson).
     *
     * @var list<string>
     */
    protected $hidden = [
        'credentials',
        'webhook_secret',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'credentials' => 'encrypted:array',
        'webhook_secret' => 'encrypted',
        'config' => 'array',
        'is_active' => 'boolean',
        'safety_buffer_qty' => 'decimal:4',
        'last_synced_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return HasMany<MarketplaceProductMapping, $this>
     */
    public function productMappings(): HasMany
    {
        return $this->hasMany(MarketplaceProductMapping::class, 'marketplace_connection_id');
    }

    /**
     * @return HasMany<MarketplaceOrderMapping, $this>
     */
    public function orderMappings(): HasMany
    {
        return $this->hasMany(MarketplaceOrderMapping::class, 'marketplace_connection_id');
    }

    /**
     * @return HasMany<MarketplaceSyncLog, $this>
     */
    public function syncLogs(): HasMany
    {
        return $this->hasMany(MarketplaceSyncLog::class, 'marketplace_connection_id');
    }
}

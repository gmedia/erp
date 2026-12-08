<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\WebhookEndpointFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Endpoint webhook keluar (T4E-PR2, #1091). Route key publik: `ulid`.
 *
 * `signing_secret` dan `previous_secret` terenkripsi (cast aman: ciphertext rusak dibaca null),
 * tersembunyi dari serialisasi, dan TIDAK PERNAH masuk activity log.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $name
 * @property string $url
 * @property list<string> $events
 * @property string|null $signing_secret
 * @property string|null $previous_secret
 * @property Carbon|null $previous_secret_expires_at
 * @property bool $is_active
 * @property int $consecutive_failures
 * @property Carbon|null $disabled_at
 * @property string|null $disabled_reason
 * @property Carbon|null $last_delivered_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 *
 * @method static \Database\Factories\WebhookEndpointFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|WebhookEndpoint newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|WebhookEndpoint newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|WebhookEndpoint query()
 *
 * @mixin \Eloquent
 */
class WebhookEndpoint extends Model
{
    /** @use HasFactory<WebhookEndpointFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const SECRET_PREFIX = 'whsec_';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'company_id',
        'branch_id',
        'url',
        'events',
        'signing_secret',
        'previous_secret',
        'previous_secret_expires_at',
        'is_active',
        'consecutive_failures',
        'disabled_at',
        'disabled_reason',
        'last_delivered_at',
        'created_by',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['signing_secret', 'previous_secret'];

    public static function generateSecret(): string
    {
        return self::SECRET_PREFIX . bin2hex(random_bytes(32));
    }

    public function subscribesTo(string $event): bool
    {
        return in_array($event, $this->events ?? [], true);
    }

    /**
     * Secret lama masih ikut menandatangani selama masa tenggang rotasi.
     */
    public function hasActivePreviousSecret(): bool
    {
        return $this->previous_secret !== null
            && $this->previous_secret_expires_at?->isFuture() === true;
    }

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
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'events' => 'array',
            'signing_secret' => SafeEncryptedString::class,
            'previous_secret' => SafeEncryptedString::class,
            'previous_secret_expires_at' => 'datetime',
            'is_active' => 'boolean',
            'consecutive_failures' => 'integer',
            'disabled_at' => 'datetime',
            'last_delivered_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    /**
     * Kedua secret (saat ini & sebelumnya) tidak pernah masuk jejak audit/activity log.
     *
     * @return list<string>
     */
    protected function auditExcludedAttributes(): array
    {
        return [...self::defaultAuditExcludedAttributes(), 'signing_secret', 'previous_secret'];
    }
}

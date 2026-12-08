<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\ApiKeyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * API key terlingkup untuk integrasi pihak ketiga (T4E-PR1, #1088). Route key publik: `ulid`.
 *
 * Format kunci plaintext: `erp_live_<8 hex>_<64 hex>`. `key_prefix` menyimpan `erp_live_<8 hex>`
 * (unik; kunci pencarian), `key_hash` = SHA-256 hex seluruh plaintext, `last4` = 4 karakter terakhir.
 * Plaintext hanya dikembalikan sekali saat create/rotate dan TIDAK PERNAH disimpan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $name
 * @property string $key_prefix
 * @property string $key_hash
 * @property string $last4
 * @property list<string> $scopes
 * @property array<string, list<string>> $allowed_fields
 * @property list<string>|null $allowed_ips
 * @property int $rate_limit_per_minute
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $last_used_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 *
 * @method static \Database\Factories\ApiKeyFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ApiKey newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ApiKey newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ApiKey query()
 *
 * @mixin \Eloquent
 */
class ApiKey extends Model
{
    /** @use HasFactory<ApiKeyFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const KEY_PREFIX_LABEL = 'erp_live_';

    /** Pola kunci plaintext; grup 1 = 8 hex prefix, grup 2 = 64 hex secret. */
    public const KEY_PATTERN = '/\Aerp_live_([0-9a-f]{8})_([0-9a-f]{64})\z/';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'company_id',
        'branch_id',
        'key_prefix',
        'key_hash',
        'last4',
        'scopes',
        'allowed_fields',
        'allowed_ips',
        'rate_limit_per_minute',
        'expires_at',
        'revoked_at',
        'last_used_at',
        'created_by',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['key_hash'];

    /**
     * Buat kunci plaintext baru beserta atribut turunannya (prefix, hash, last4).
     *
     * @return array{plain: string, key_prefix: string, key_hash: string, last4: string}
     */
    public static function generateCredentials(): array
    {
        $prefix = bin2hex(random_bytes(4));
        $plain = self::KEY_PREFIX_LABEL . $prefix . '_' . bin2hex(random_bytes(32));

        return [
            'plain' => $plain,
            'key_prefix' => self::KEY_PREFIX_LABEL . $prefix,
            'key_hash' => self::hashKey($plain),
            'last4' => substr($plain, -4),
        ];
    }

    public static function hashKey(string $plainKey): string
    {
        return hash('sha256', $plainKey);
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scopes ?? [], true);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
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
     * @return HasMany<ApiKeyUsageLog, $this>
     */
    public function usageLogs(): HasMany
    {
        return $this->hasMany(ApiKeyUsageLog::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'scopes' => 'array',
            'allowed_fields' => 'array',
            'allowed_ips' => 'array',
            'rate_limit_per_minute' => 'integer',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    /**
     * Hash kunci tidak pernah masuk jejak audit/activity log.
     *
     * @return list<string>
     */
    protected function auditExcludedAttributes(): array
    {
        return [...self::defaultAuditExcludedAttributes(), 'key_hash'];
    }
}

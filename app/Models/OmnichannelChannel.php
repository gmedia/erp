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
 * Kanal omnichannel (T6C-PR1, #1452): satu koneksi WhatsApp atau Email milik satu perusahaan.
 *
 * Kredensial disimpan terenkripsi (`encrypted:array`) dan disembunyikan dari serialisasi,
 * sehingga tidak pernah ikut payload API atau log.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property string $name
 * @property string $channel_type
 * @property array<string, mixed>|null $credentials
 * @property array<string, mixed>|null $config
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read Collection<int, OmnichannelConversation> $conversations
 *
 * @method static \Database\Factories\OmnichannelChannelFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class OmnichannelChannel extends Model
{
    use HasFactory, HasPublicUlid;

    public const TYPE_WHATSAPP = 'whatsapp';

    public const TYPE_EMAIL = 'email';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_WHATSAPP,
        self::TYPE_EMAIL,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'name',
        'channel_type',
        'credentials',
        'config',
        'is_active',
    ];

    /**
     * Kredensial tidak pernah ikut serialisasi (toArray/toJson).
     *
     * @var list<string>
     */
    protected $hidden = [
        'credentials',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'credentials' => 'encrypted:array',
        'config' => 'array',
        'is_active' => 'boolean',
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
     * @return HasMany<OmnichannelConversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(OmnichannelConversation::class, 'omnichannel_channel_id');
    }
}

<?php

namespace App\Models;

use Database\Factories\ApiKeyUsageLogFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Satu baris pemakaian API key (T4E-PR1, #1088). Hanya `created_at`; dipangkas oleh
 * `api-keys:prune-usage-logs`.
 *
 * @property int $id
 * @property int $api_key_id
 * @property int $company_id
 * @property string $method
 * @property string $path
 * @property int $status_code
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property int|null $duration_ms
 * @property Carbon $created_at
 * @property-read ApiKey $apiKey
 *
 * @method static \Database\Factories\ApiKeyUsageLogFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ApiKeyUsageLog newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ApiKeyUsageLog newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ApiKeyUsageLog query()
 *
 * @mixin \Eloquent
 */
class ApiKeyUsageLog extends Model
{
    /** @use HasFactory<ApiKeyUsageLogFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'api_key_id',
        'company_id',
        'method',
        'path',
        'status_code',
        'ip_address',
        'user_agent',
        'duration_ms',
        'created_at',
    ];

    /**
     * @return BelongsTo<ApiKey, $this>
     */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_key_id' => 'integer',
            'company_id' => 'integer',
            'status_code' => 'integer',
            'duration_ms' => 'integer',
            'created_at' => 'datetime',
        ];
    }
}

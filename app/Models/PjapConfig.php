<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Konfigurasi adapter PJAP/CoreTax API opsional per perusahaan (T5B-PR11, #1303).
 *
 * Nonaktif secara default; ekspor XML/CSV mandiri tetap berjalan tanpa baris ini. Kredensial
 * (`api_key_encrypted`, `webhook_secret_encrypted`) memakai cast `encrypted`, tersembunyi dari
 * serialisasi model, dan tidak pernah dikembalikan endpoint.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $driver
 * @property string|null $endpoint_url
 * @property string|null $api_key_encrypted
 * @property string|null $webhook_secret_encrypted
 * @property bool $is_active
 * @property int|null $updated_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read User|null $updatedBy
 *
 * @mixin \Eloquent
 */
class PjapConfig extends Model
{
    use HasPublicUlid;

    public const DRIVER_GENERIC_HTTPS = 'generic_https';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'driver',
        'endpoint_url',
        'api_key_encrypted',
        'webhook_secret_encrypted',
        'is_active',
        'updated_by_user_id',
    ];

    /**
     * Kredensial tidak pernah ikut serialisasi model mentah.
     *
     * @var list<string>
     */
    protected $hidden = [
        'api_key_encrypted',
        'webhook_secret_encrypted',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'api_key_encrypted' => 'encrypted',
            'webhook_secret_encrypted' => 'encrypted',
            'is_active' => 'boolean',
            'updated_by_user_id' => 'integer',
        ];
    }
}

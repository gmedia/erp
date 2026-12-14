<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Definisi laporan pivot BI ad-hoc (T6A-PR8, #1420). `config` hanya berisi kunci whitelist registri.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $name
 * @property string $dataset
 * @property array{rows?: list<string>, columns?: list<string>, metrics?: list<string>, filters?: list<array{dimension: string, value: string|int}>} $config
 * @property bool $is_shared
 * @property int|null $created_by
 *
 * @mixin \Eloquent
 */
class PivotReportDefinition extends Model
{
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'name',
        'dataset',
        'config',
        'is_shared',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'config' => 'array',
        'is_shared' => 'boolean',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Entitas baru: hanya ULID yang diterima di URL (tanpa fallback id numerik). */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}

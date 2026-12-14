<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Indikator KPI dengan bobot data-driven (T6D-PR3, #1393).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $weight
 * @property string $max_score
 * @property bool $is_active
 */
class KpiIndicator extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'weight',
        'max_score',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'weight' => 'decimal:4',
        'max_score' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function scores(): HasMany
    {
        return $this->hasMany(AppraisalScore::class);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\TaxGroupFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $code
 * @property string $name
 * @property string $tax_category
 * @property string|null $description
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Collection<int, TaxRule> $taxRules
 *
 * @method static \Database\Factories\TaxGroupFactory factory($count = null, $state = [])
 * @method static Builder<static>|TaxGroup active()
 * @method static Builder<static>|TaxGroup newModelQuery()
 * @method static Builder<static>|TaxGroup newQuery()
 * @method static Builder<static>|TaxGroup query()
 *
 * @mixin \Eloquent
 */
class TaxGroup extends Model
{
    /** @use HasFactory<TaxGroupFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'code',
        'name',
        'tax_category',
        'description',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function taxRules(): HasMany
    {
        return $this->hasMany(TaxRule::class);
    }

    /**
     * @param  Builder<TaxGroup>  $query
     * @return Builder<TaxGroup>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}

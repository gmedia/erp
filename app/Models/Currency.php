<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\CurrencyFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Master mata uang (T2A-PR1, #990). Basis pelaporan selalu IDR.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $code
 * @property string $name
 * @property string $symbol
 * @property int $decimal_places
 * @property bool $is_base
 * @property bool $is_active
 *
 * @method static \Database\Factories\CurrencyFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class Currency extends Model
{
    /** @use HasFactory<CurrencyFactory> */
    use HasFactory, HasPublicUlid;

    public const BASE_IDR = 'IDR';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'code',
        'name',
        'symbol',
        'decimal_places',
        'is_base',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'decimal_places' => 'integer',
        'is_base' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}

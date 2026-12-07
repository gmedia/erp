<?php

namespace App\Models;

use App\Models\Concerns\HasEffectiveDateRange;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lapisan progresif Pasal 17 UU PPh (tarif tahunan, PKP) (T3A-PR4, #1037).
 *
 * @property int $id
 * @property string $ulid
 * @property string $taxable_from
 * @property string|null $taxable_to null untuk lapisan tertinggi
 * @property string $rate_percent
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class Pph21ProgressiveBracket extends Model
{
    use HasEffectiveDateRange, HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'taxable_from',
        'taxable_to',
        'rate_percent',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'taxable_from' => 'decimal:2',
        'taxable_to' => 'decimal:2',
        'rate_percent' => 'decimal:4',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];
}

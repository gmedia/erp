<?php

namespace App\Models;

use App\Models\Concerns\HasEffectiveDateRange;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Lapisan tarif TER PPh 21 (PP 58/2023 & PMK 168/2023) per kategori A/B/C (T3A-PR4, #1037).
 *
 * @property int $id
 * @property string $ulid
 * @property string $category A|B|C
 * @property string $gross_from
 * @property string|null $gross_to null untuk lapisan tertinggi
 * @property string $rate_percent
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class Pph21TerBracket extends Model
{
    use HasEffectiveDateRange, HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'category',
        'gross_from',
        'gross_to',
        'rate_percent',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'gross_from' => 'decimal:2',
        'gross_to' => 'decimal:2',
        'rate_percent' => 'decimal:4',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];
}

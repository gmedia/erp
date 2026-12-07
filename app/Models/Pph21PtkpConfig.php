<?php

namespace App\Models;

use App\Models\Concerns\HasEffectiveDateRange;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Nilai PTKP tahunan per kode status, plus pemetaan kategori TER dan parameter Biaya Jabatan (T3A-PR4, #1037).
 *
 * @property int $id
 * @property string $ulid
 * @property string $ptkp_code TK/0 .. K/I/3
 * @property string $ter_category A|B|C
 * @property string $annual_ptkp_amount
 * @property string $biaya_jabatan_rate_percent
 * @property string $biaya_jabatan_monthly_cap
 * @property string $biaya_jabatan_annual_cap
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class Pph21PtkpConfig extends Model
{
    use HasEffectiveDateRange, HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'ptkp_code',
        'ter_category',
        'annual_ptkp_amount',
        'biaya_jabatan_rate_percent',
        'biaya_jabatan_monthly_cap',
        'biaya_jabatan_annual_cap',
        'effective_from',
        'effective_to',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'annual_ptkp_amount' => 'decimal:2',
        'biaya_jabatan_rate_percent' => 'decimal:4',
        'biaya_jabatan_monthly_cap' => 'decimal:2',
        'biaya_jabatan_annual_cap' => 'decimal:2',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
    ];
}

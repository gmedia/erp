<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\ExchangeRateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Kurs bertanggal efektif (T2A-PR1, #990).
 *
 * Dua jenis dipisah ketat dan TIDAK saling fallback:
 * - `commercial_psak10`: kurs untuk akuntansi komersial (PSAK 10).
 * - `tax_kmk`: kurs untuk perpajakan (KMK).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $branch_id
 * @property int|null $company_id
 * @property string $from_currency
 * @property string $to_currency
 * @property string $rate_type
 * @property string $rate
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property string|null $source
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Database\Factories\ExchangeRateFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class ExchangeRate extends Model
{
    /** @use HasFactory<ExchangeRateFactory> */
    use HasFactory, HasPublicUlid;

    public const TYPE_COMMERCIAL_PSAK10 = 'commercial_psak10';

    public const TYPE_TAX_KMK = 'tax_kmk';

    /**
     * Perusahaan fallback bila tidak ada company_id maupun branch_id yang bisa diturunkan.
     */
    public const DEFAULT_COMPANY_ID = 1;

    /**
     * @var list<string>
     */
    public const RATE_TYPES = [
        self::TYPE_COMMERCIAL_PSAK10,
        self::TYPE_TAX_KMK,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'branch_id',
        'company_id',
        'from_currency',
        'to_currency',
        'rate_type',
        'rate',
        'effective_from',
        'effective_to',
        'source',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'created_by' => 'integer',
        'rate' => 'decimal:6',
        'effective_from' => 'date',
        'effective_to' => 'date',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

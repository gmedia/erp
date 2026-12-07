<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Versi BOM (T4B-PR2, #1080). Hanya satu versi `active` per header; versi lain `draft` atau `archived`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $bom_header_id
 * @property int $version_number
 * @property string $status
 * @property numeric $standard_batch_size Jumlah produk jadi yang dihasilkan satu kali resep ini
 * @property numeric $standard_overhead_cost Biaya overhead standar per satu batch
 * @property Carbon|null $effective_from
 * @property Carbon|null $effective_to
 * @property string|null $notes
 * @property string|null $attachment_path
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BomHeader $header
 * @property-read Collection<int, BillOfMaterial> $lines
 *
 * @mixin \Eloquent
 */
class BomVersion extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'bom_header_id',
        'version_number',
        'status',
        'standard_batch_size',
        'standard_overhead_cost',
        'effective_from',
        'effective_to',
        'notes',
        'attachment_path',
        'created_by',
        'updated_by',
    ];

    public function header(): BelongsTo
    {
        return $this->belongsTo(BomHeader::class, 'bom_header_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BillOfMaterial::class, 'bom_version_id')->orderBy('sequence')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'standard_batch_size' => 'decimal:4',
            'standard_overhead_cost' => 'decimal:2',
            'effective_from' => 'date',
            'effective_to' => 'date',
        ];
    }
}

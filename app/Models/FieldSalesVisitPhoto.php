<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Foto kunjungan Field Sales (T6C-FS-PR1, #1456): metadata berkas yang diunggah lewat
 * chunk upload beserta waktu dan koordinat pengambilan foto.
 *
 * @property int $id
 * @property string $ulid
 * @property int $field_sales_visit_id
 * @property string $path
 * @property string|null $original_name
 * @property string|null $mime_type
 * @property int|null $size_bytes
 * @property Carbon|null $taken_at
 * @property string|null $lat
 * @property string|null $lng
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read FieldSalesVisit $visit
 * @property-read FieldSalesVisit $fieldSalesVisit
 *
 * @method static \Database\Factories\FieldSalesVisitPhotoFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class FieldSalesVisitPhoto extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'field_sales_visit_id',
        'path',
        'original_name',
        'mime_type',
        'size_bytes',
        'taken_at',
        'lat',
        'lng',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'field_sales_visit_id' => 'integer',
        'size_bytes' => 'integer',
        'taken_at' => 'datetime',
        'lat' => 'decimal:7',
        'lng' => 'decimal:7',
    ];

    /**
     * @return BelongsTo<FieldSalesVisit, $this>
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(FieldSalesVisit::class, 'field_sales_visit_id');
    }

    /**
     * @return BelongsTo<FieldSalesVisit, $this>
     */
    public function fieldSalesVisit(): BelongsTo
    {
        return $this->belongsTo(FieldSalesVisit::class, 'field_sales_visit_id');
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riwayat disposisi status lot karena inspeksi mutu (T6B-PR4, #1335).
 *
 * Append-only: satu baris per transisi status lot. `qc_inspection_id` menautkan disposisi
 * ke inspeksi pemicu sehingga rilis otomatis hanya berlaku untuk karantina inspeksi tersebut.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $product_lot_id
 * @property int|null $qc_inspection_id
 * @property string $from_status
 * @property string $to_status
 * @property string $reason
 * @property int|null $disposed_by_user_id
 * @property Carbon $disposed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ProductLot $productLot
 * @property-read QcInspection|null $inspection
 * @property-read User|null $disposedBy
 */
class QcLotDisposition extends Model
{
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'product_lot_id',
        'qc_inspection_id',
        'from_status',
        'to_status',
        'reason',
        'disposed_by_user_id',
        'disposed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'product_lot_id' => 'integer',
        'qc_inspection_id' => 'integer',
        'disposed_by_user_id' => 'integer',
        'disposed_at' => 'datetime',
    ];

    public function productLot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(QcInspection::class, 'qc_inspection_id');
    }

    public function disposedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disposed_by_user_id');
    }
}

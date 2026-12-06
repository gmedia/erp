<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Alokasi lot/serial pada baris dokumen (GR/DO/dsb.) lewat morph sederhana (T2B-PR1, #991).
 *
 * `document_item_type` menyimpan nama kelas/alias baris dokumen; `document_item_id` adalah id baris.
 *
 * @property int $id
 * @property string $document_item_type
 * @property int $document_item_id
 * @property int|null $product_lot_id
 * @property int|null $product_serial_id
 * @property string|null $lot_number
 * @property Carbon|null $expiry_date
 * @property string|null $serial_number
 * @property numeric $quantity
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model|null $documentItem
 * @property-read ProductLot|null $lot
 * @property-read ProductSerial|null $serial
 *
 * @mixin \Eloquent
 */
class DocumentLotAllocation extends Model
{
    use BuildsAttributeCasts, HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'document_item_type',
        'document_item_id',
        'product_lot_id',
        'product_serial_id',
        'lot_number',
        'expiry_date',
        'serial_number',
        'quantity',
    ];

    public function documentItem(): MorphTo
    {
        return $this->morphTo('documentItem', 'document_item_type', 'document_item_id');
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(ProductLot::class, 'product_lot_id');
    }

    public function serial(): BelongsTo
    {
        return $this->belongsTo(ProductSerial::class, 'product_serial_id');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'document_item_id',
                'product_lot_id',
                'product_serial_id',
            ]),
            ...$this->dateCasts([
                'expiry_date',
            ]),
            ...$this->decimalCasts([
                'quantity',
            ]),
        ];
    }
}

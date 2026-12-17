<?php

namespace App\Models;

use Database\Factories\KontrabonItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris dokumen Kontrabon (T7B1-PR3, #1582): tepat satu dari customer_invoice_id
 * (kontrabon receivable) atau supplier_bill_id (kontrabon payable).
 *
 * @property int $id
 * @property int $kontrabon_id
 * @property int|null $customer_invoice_id
 * @property int|null $supplier_bill_id
 * @property-read Kontrabon $kontrabon
 * @property-read CustomerInvoice|null $customerInvoice
 * @property-read SupplierBill|null $supplierBill
 *
 * @method static \Database\Factories\KontrabonItemFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class KontrabonItem extends Model
{
    /** @use HasFactory<KontrabonItemFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kontrabon_id',
        'customer_invoice_id',
        'supplier_bill_id',
    ];

    public function kontrabon(): BelongsTo
    {
        return $this->belongsTo(Kontrabon::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    protected function casts(): array
    {
        return [
            'kontrabon_id' => 'integer',
            'customer_invoice_id' => 'integer',
            'supplier_bill_id' => 'integer',
        ];
    }
}

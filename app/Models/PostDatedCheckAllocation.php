<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Alokasi Giro Mundur ke faktur pelanggan (AR) atau tagihan pemasok (AP).
 *
 * @property int $id
 * @property int $post_dated_check_id
 * @property int|null $customer_invoice_id
 * @property int|null $supplier_bill_id
 * @property numeric $allocated_amount
 * @property numeric $allocated_base_amount
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PostDatedCheck $postDatedCheck
 * @property-read CustomerInvoice|null $customerInvoice
 * @property-read SupplierBill|null $supplierBill
 *
 * @mixin \Eloquent
 */
class PostDatedCheckAllocation extends Model
{
    use BuildsAttributeCasts;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'post_dated_check_id',
        'customer_invoice_id',
        'supplier_bill_id',
        'allocated_amount',
        'allocated_base_amount',
    ];

    public function postDatedCheck(): BelongsTo
    {
        return $this->belongsTo(PostDatedCheck::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    /**
     * Alokasi giro AR yang saat ini masih menjadi pelunasan faktur (giro belum bounced/cancelled).
     *
     * @param  Builder<PostDatedCheckAllocation>  $query
     * @return Builder<PostDatedCheckAllocation>
     */
    public function scopeContributingAr(Builder $query): Builder
    {
        return $query
            ->whereNotNull('customer_invoice_id')
            ->whereHas('postDatedCheck', fn (Builder $q) => $q
                ->where('direction', PostDatedCheck::DIRECTION_RECEIVABLE)
                ->whereIn('status', PostDatedCheck::AR_SETTLED_STATUSES));
    }

    protected function casts(): array
    {
        return [
            'post_dated_check_id' => 'integer',
            'customer_invoice_id' => 'integer',
            'supplier_bill_id' => 'integer',
            ...$this->decimalCasts([
                'allocated_amount',
                'allocated_base_amount',
            ]),
        ];
    }
}

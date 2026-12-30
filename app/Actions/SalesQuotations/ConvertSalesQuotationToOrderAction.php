<?php

namespace App\Actions\SalesQuotations;

use App\Actions\SalesOrders\GenerateSalesOrderNumberAction;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Support\Database\TransactionRetrier;
use Illuminate\Validation\ValidationException;

/**
 * Mengonversi penawaran yang disetujui/terkirim/diterima menjadi pesanan penjualan `draft`.
 *
 * - Penawaran dikunci (lockForUpdate) lalu statusnya diperiksa ulang di dalam transaksi,
 *   sehingga dua konversi serentak tidak bisa menghasilkan dua SO.
 * - Harga dan pajak baris disalin apa adanya (snapshot), tidak dihitung ulang.
 * - Setelah berhasil, status penawaran menjadi `converted` (tidak bisa dikonversi lagi).
 *
 * @throws ValidationException 422 bila status penawaran tidak memenuhi syarat konversi
 */
class ConvertSalesQuotationToOrderAction
{
    /** @var list<string> */
    private const CONVERTIBLE_STATUSES = [
        SalesQuotation::STATUS_APPROVED,
        SalesQuotation::STATUS_SENT,
        SalesQuotation::STATUS_ACCEPTED,
    ];

    public function __construct(
        private readonly GenerateSalesOrderNumberAction $numbers,
    ) {}

    public function execute(SalesQuotation $salesQuotation, ?int $createdBy): SalesOrder
    {
        return TransactionRetrier::run(function () use ($salesQuotation, $createdBy): SalesOrder {
            /** @var SalesQuotation $quotation */
            $quotation = SalesQuotation::query()->whereKey($salesQuotation->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($quotation->status, self::CONVERTIBLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => [__('sales_orders.quotation_not_convertible')],
                ]);
            }

            $quotation->loadMissing('items');

            $order = SalesOrder::query()->create([
                'sales_quotation_id' => $quotation->id,
                'order_number' => $this->numbers->execute(
                    branchId: (int) $quotation->branch_id,
                    date: $quotation->quotation_date,
                    companyId: $quotation->company_id,
                ),
                'customer_id' => $quotation->customer_id,
                'branch_id' => $quotation->branch_id,
                'company_id' => $quotation->company_id,
                'department_id' => $quotation->department_id,
                'order_date' => $quotation->quotation_date,
                'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
                'currency' => 'IDR',
                'subtotal' => $quotation->subtotal,
                'discount_amount' => $quotation->discount_amount,
                'tax_amount' => $quotation->tax_amount,
                'grand_total' => $quotation->grand_total,
                'billed_amount' => 0,
                'status' => SalesOrder::STATUS_DRAFT,
                'payment_terms' => $quotation->payment_terms,
                'notes' => $quotation->notes,
                'created_by' => $createdBy,
            ]);

            foreach ($quotation->items as $item) {
                $this->copyItem($order, $item);
            }

            $quotation->forceFill(['status' => SalesQuotation::STATUS_CONVERTED])->save();

            return $order;
        }, 'concurrency.conflict');
    }

    /**
     * Menyalin baris penawaran ke pesanan dengan harga dan pajak snapshot (tidak dihitung ulang).
     */
    private function copyItem(SalesOrder $order, SalesQuotationItem $item): void
    {
        SalesOrderItem::query()->create([
            'sales_order_id' => $order->id,
            'sales_quotation_item_id' => $item->id,
            'product_id' => $item->product_id,
            'item_type' => $item->item_type,
            'unit_id' => $item->unit_id,
            'conversion_factor' => $item->conversionFactor(),
            'account_id' => $item->account_id,
            'description' => $item->description,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price,
            'price_source' => $item->price_source ?? SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE,
            'discount_percent' => $item->discount_percent,
            'tax_group_id' => $item->tax_group_id,
            'tax_rule_id' => $item->tax_rule_id,
            'tax_percent' => $item->tax_percent,
            'is_tax_inclusive' => $item->is_tax_inclusive,
            'tax_amount' => $item->tax_amount,
            'line_total' => $item->line_total,
            'sort_order' => $item->sort_order,
        ]);
    }
}

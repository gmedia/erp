<?php

namespace App\Actions\Intercompany;

use App\Actions\Intercompany\Concerns\RecordsAutoDocLinks;
use App\Actions\SalesOrders\GenerateSalesOrderNumberAction;
use App\Models\IntercompanyAutoDocLink;
use App\Models\IntercompanyAutoDocRule;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Services\Currency\DocumentFxSnapshotService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Mirror Purchase Order milik perusahaan buyer menjadi DRAFT Sales Order di perusahaan seller (#2310).
 *
 * - Hanya draft: tanpa konfirmasi, jurnal, reservasi/pemotongan stok, dan tanpa menyentuh kolom
 *   tax snapshot #2280.
 * - Idempoten: kunci baris PO + unique index (source_type, source_id, target_type) mencegah
 *   dokumen target ganda; pemanggilan ulang dijawab 409 `intercompany_auto_doc.already_mirrored`.
 * - Nilai baris & total disalin apa adanya (decimal string BCMath) agar paritas dengan PO terjaga.
 */
class MirrorPurchaseOrderToSalesOrderAction
{
    use RecordsAutoDocLinks;

    public function __construct(
        private readonly GenerateSalesOrderNumberAction $salesOrderNumbers,
        private readonly DocumentFxSnapshotService $fxSnapshot,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function execute(IntercompanyAutoDocRule $rule, PurchaseOrder $purchaseOrder, ?int $userId): array
    {
        try {
            return DB::transaction(function () use ($rule, $purchaseOrder, $userId): array {
                /** @var PurchaseOrder $po */
                $po = PurchaseOrder::query()
                    ->with(['items.product:id,name,type'])
                    ->whereKey($purchaseOrder->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertNotMirrored(
                    IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER,
                    (int) $po->id,
                    IntercompanyAutoDocLink::TARGET_SALES_ORDER,
                );
                $this->assertSourceStatusMirrorable($po->status, [PurchaseOrder::STATUS_DRAFT, 'cancelled', 'closed']);

                /** @var IntercompanyAutoDocRule $lockedRule */
                $lockedRule = IntercompanyAutoDocRule::query()->whereKey($rule->id)->firstOrFail();
                $sellerCompanyId = (int) $lockedRule->seller_company_id;
                $branchId = $this->resolveTargetBranchId(
                    $lockedRule->seller_branch_id !== null ? (int) $lockedRule->seller_branch_id : null,
                    $sellerCompanyId,
                    'intercompany_auto_doc.seller_branch_required',
                );

                $this->assertItemsVisibleToCompany($po->items, $sellerCompanyId);

                $orderDate = $po->order_date;
                $currency = strtoupper((string) ($po->currency ?: 'IDR'));
                $subtotal = $this->money($po->subtotal);
                $discount = $this->money($po->discount_amount);
                $tax = $this->money($po->tax_amount);
                $grandTotal = $this->money($po->grand_total);

                $order = SalesOrder::query()->create([
                    'order_number' => $this->salesOrderNumbers->execute($branchId, $orderDate, $sellerCompanyId),
                    'company_id' => $sellerCompanyId,
                    'customer_id' => (int) $lockedRule->seller_customer_id,
                    'branch_id' => $branchId,
                    'default_warehouse_id' => $lockedRule->seller_warehouse_id !== null ? (int) $lockedRule->seller_warehouse_id : null,
                    'order_date' => $orderDate->toDateString(),
                    'expected_delivery_date' => $po->expected_delivery_date?->toDateString(),
                    'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
                    'currency' => $currency,
                    'subtotal' => $subtotal,
                    'discount_amount' => $discount,
                    'tax_amount' => $tax,
                    'grand_total' => $grandTotal,
                    'billed_amount' => '0.00',
                    'status' => SalesOrder::STATUS_DRAFT,
                    'credit_override_approved' => false,
                    'payment_terms' => $po->payment_terms,
                    'notes' => $po->notes,
                    'created_by' => $userId,
                    ...$this->fxSnapshot->invoiceTotals(
                        $currency,
                        $orderDate->toDateString(),
                        $branchId,
                        $sellerCompanyId,
                        null,
                        $subtotal,
                        $tax,
                        $grandTotal,
                    ),
                ]);

                foreach ($po->items->sortBy('id')->values() as $index => $item) {
                    $lineTotal = $this->money($item->line_total);
                    $taxAmount = $this->lineTaxAmount(
                        $this->money($item->quantity),
                        $this->money($item->unit_price),
                        $this->money($item->discount_percent),
                        $lineTotal,
                    );

                    SalesOrderItem::query()->create([
                        'sales_order_id' => $order->id,
                        'product_id' => $item->product_id,
                        'warehouse_id' => $lockedRule->seller_warehouse_id !== null ? (int) $lockedRule->seller_warehouse_id : null,
                        'item_type' => $item->product->type === 'service'
                            ? SalesOrderItem::ITEM_TYPE_SERVICE
                            : SalesOrderItem::ITEM_TYPE_STOCKABLE,
                        'unit_id' => $item->unit_id,
                        'conversion_factor' => $item->conversionFactor(),
                        'account_id' => null,
                        'description' => (string) $item->product->name,
                        'quantity' => $this->money($item->quantity),
                        'unit_price' => $this->money($item->unit_price),
                        'price_source' => SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE,
                        'discount_percent' => $this->money($item->discount_percent),
                        'tax_percent' => $this->money($item->tax_percent),
                        'is_tax_inclusive' => false,
                        'tax_amount' => $taxAmount,
                        'line_total' => $lineTotal,
                        'sort_order' => $index,
                    ]);
                }

                $link = $this->recordLink(
                    $lockedRule,
                    IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER,
                    (int) $po->id,
                    (int) $lockedRule->buyer_company_id,
                    IntercompanyAutoDocLink::TARGET_SALES_ORDER,
                    (int) $order->id,
                    $sellerCompanyId,
                    $userId,
                );

                return $this->mirrorResponse(
                    $link,
                    IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER,
                    (string) $po->ulid,
                    $po->po_number,
                    $order->refresh(),
                    'order_number',
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            $existing = IntercompanyAutoDocLink::query()
                ->where('source_type', IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER)
                ->where('source_id', (int) $purchaseOrder->id)
                ->where('target_type', IntercompanyAutoDocLink::TARGET_SALES_ORDER)
                ->first();

            if ($existing !== null) {
                throw $this->alreadyMirroredException($existing);
            }

            throw $exception;
        }
    }

    /**
     * Pajak baris diturunkan dari line_total kontrak dikurangi dasar setelah diskon (BCMath).
     */
    private function lineTaxAmount(string $quantity, string $unitPrice, string $discountPercent, string $lineTotal): string
    {
        $gross = bcmul($quantity, $unitPrice, 2);
        $discount = bcdiv(bcmul($gross, $discountPercent, 4), '100', 2);
        $base = bcsub($gross, $discount, 2);
        $tax = bcsub($lineTotal, $base, 2);

        return bccomp($tax, '0', 2) > 0 ? $tax : '0.00';
    }
}

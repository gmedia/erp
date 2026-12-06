<?php

namespace App\Actions\SalesOrders;

use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Actions\Sales\CalculatesSalesDocumentLines;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Membuat atau memperbarui pesanan penjualan berstatus `draft` beserta barisnya dan termin milestone.
 *
 * - Nomor SO otomatis (GenerateSalesOrderNumberAction) bila tidak dikirim.
 * - Harga baris: bila `unit_price` kosong dan produk ada, memakai ResolveProductPriceAction.
 * - Pajak & total baris: CalculatesSalesDocumentLines (sama dengan penawaran; tidak ada rumus ganda).
 * - Mode milestone: `SUM(percentage) = 100.00` ATAU `SUM(amount) = grand_total` (bcmath, skala 2).
 */
class StoreSalesOrderAction
{
    private const MONEY_SCALE = 2;

    private const FULL_PERCENTAGE = '100.00';

    public function __construct(
        private readonly GenerateSalesOrderNumberAction $numbers,
        private readonly ResolveProductPriceAction $prices,
        private readonly CalculatesSalesDocumentLines $lines,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Atribut header tervalidasi (tanpa `items` dan `milestones`).
     * @param  list<array<string, mixed>>  $items  Baris tervalidasi.
     * @param  list<array<string, mixed>>  $milestones  Termin tervalidasi (hanya untuk billing_mode milestone).
     *
     * @throws ValidationException 422 bila jadwal milestone tidak menutup 100%
     */
    public function execute(array $attributes, array $items, array $milestones, ?int $createdBy): SalesOrder
    {
        return TransactionRetrier::run(function () use ($attributes, $items, $milestones, $createdBy): SalesOrder {
            $orderDate = Carbon::parse($attributes['order_date']);
            $billingMode = (string) ($attributes['billing_mode'] ?? SalesOrder::BILLING_MODE_STANDARD);
            $companyId = (int) ($attributes['company_id'] ?? DocumentSequence::DEFAULT_COMPANY_ID);
            $branchId = (int) $attributes['branch_id'];

            $orderNumber = $attributes['order_number'] ?? $this->numbers->execute(
                branchId: $branchId,
                date: $orderDate,
                companyId: $companyId,
            );

            $order = SalesOrder::query()->create([
                ...$attributes,
                'order_number' => $orderNumber,
                'billing_mode' => $billingMode,
                'currency' => 'IDR',
                'status' => SalesOrder::STATUS_DRAFT,
                'created_by' => $createdBy,
                'subtotal' => 0,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'grand_total' => 0,
                'billed_amount' => 0,
            ]);

            $totals = $this->syncItems($order, $items, $orderDate);

            $order->forceFill($totals)->save();

            $this->syncMilestones($order, $milestones, $billingMode, $totals['grand_total']);

            return $order;
        }, 'concurrency.conflict');
    }

    /**
     * Sinkron ulang baris & total untuk SO draft (dipakai saat update). Baris lama dihapus dahulu.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $milestones
     */
    public function replaceDraftLines(SalesOrder $order, array $items, array $milestones): void
    {
        TransactionRetrier::run(function () use ($order, $items, $milestones): void {
            $order->items()->delete();
            $order->billingMilestones()->delete();

            $totals = $this->syncItems($order, $items, Carbon::parse($order->order_date));

            $order->forceFill($totals)->save();

            $this->syncMilestones($order, $milestones, (string) $order->billing_mode, $totals['grand_total']);
        }, 'concurrency.conflict');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private function syncItems(SalesOrder $order, array $items, Carbon $orderDate): array
    {
        $subtotal = '0';
        $discount = '0';
        $tax = '0';
        $grand = '0';

        foreach ($items as $index => $row) {
            $product = isset($row['product_id']) ? Product::query()->find((int) $row['product_id']) : null;
            $quantity = (string) $row['quantity'];
            $resolved = $this->resolveUnitPrice($row, $product, $order, $orderDate, $quantity);
            $calc = $this->lines->calculateLine($row, $resolved, $quantity, $orderDate);

            SalesOrderItem::query()->create([
                'sales_order_id' => $order->id,
                'product_id' => $product?->id,
                'warehouse_id' => $row['warehouse_id'] ?? null,
                'item_type' => $row['item_type'] ?? SalesOrderItem::ITEM_TYPE_STOCKABLE,
                'unit_id' => $row['unit_id'] ?? null,
                'account_id' => $row['account_id'] ?? null,
                'description' => $row['description'] ?? ($product !== null ? $product->name : ''),
                'quantity' => $quantity,
                'unit_price' => $resolved['unit_price'],
                'price_source' => $resolved['price_source'],
                'discount_percent' => $row['discount_percent'] ?? 0,
                'tax_group_id' => $row['tax_group_id'] ?? null,
                'tax_rule_id' => $calc['tax_rule_id'],
                'tax_percent' => $calc['tax_percent'],
                'is_tax_inclusive' => $calc['is_tax_inclusive'],
                'tax_amount' => $calc['tax_amount'],
                'line_total' => $calc['line_total'],
                'sort_order' => $row['sort_order'] ?? $index,
            ]);

            $subtotal = bcadd($subtotal, $calc['gross'], self::MONEY_SCALE);
            $discount = bcadd($discount, $calc['discount'], self::MONEY_SCALE);
            $tax = bcadd($tax, $calc['tax_amount'], self::MONEY_SCALE);
            $grand = bcadd($grand, $calc['line_total'], self::MONEY_SCALE);
        }

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => $grand,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{unit_price: string, price_source: string, is_tax_inclusive: bool}
     */
    private function resolveUnitPrice(array $row, ?Product $product, SalesOrder $order, Carbon $date, string $quantity): array
    {
        $explicitInclusive = array_key_exists('is_tax_inclusive', $row) ? (bool) $row['is_tax_inclusive'] : null;

        if (isset($row['unit_price']) && $row['unit_price'] !== '') {
            return [
                'unit_price' => (string) $row['unit_price'],
                'price_source' => $row['price_source'] ?? SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE,
                'is_tax_inclusive' => $explicitInclusive ?? false,
            ];
        }

        if ($product === null) {
            return [
                'unit_price' => '0',
                'price_source' => SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE,
                'is_tax_inclusive' => $explicitInclusive ?? false,
            ];
        }

        $resolved = $this->prices->execute(
            product: $product,
            customerCategoryId: $order->customer->category_id,
            branchId: $order->branch_id,
            transactionDate: $date,
            quantity: $quantity,
        );

        return [
            'unit_price' => $resolved['unit_price'],
            'price_source' => $resolved['price_source'],
            'is_tax_inclusive' => $resolved['is_tax_inclusive'],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $milestones
     *
     * @throws ValidationException
     */
    private function syncMilestones(SalesOrder $order, array $milestones, string $billingMode, string $grandTotal): void
    {
        if ($billingMode !== SalesOrder::BILLING_MODE_MILESTONE) {
            return;
        }

        $this->assertMilestoneSchedule($milestones, $grandTotal);

        foreach ($milestones as $index => $row) {
            SalesOrderBillingMilestone::query()->create([
                'sales_order_id' => $order->id,
                'branch_id' => $order->branch_id,
                'company_id' => $order->company_id,
                'sequence' => (int) ($row['sequence'] ?? $index + 1),
                'name' => (string) $row['name'],
                'percentage' => (string) $row['percentage'],
                'amount' => (string) $row['amount'],
                'due_condition' => $row['due_condition'] ?? null,
                'status' => SalesOrderBillingMilestone::STATUS_PENDING,
            ]);
        }
    }

    /**
     * Jadwal valid bila total persentase = 100.00 ATAU total nominal = grand_total (bcmath).
     * Nilai yang tidak menutup keduanya ditolak agar SO tidak pernah tertagih melebihi/kurang dari total.
     *
     * @param  list<array<string, mixed>>  $milestones
     *
     * @throws ValidationException
     */
    private function assertMilestoneSchedule(array $milestones, string $grandTotal): void
    {
        if ($milestones === []) {
            throw ValidationException::withMessages([
                'milestones' => [__('sales_orders.milestones_required')],
            ]);
        }

        $percentSum = '0';
        $amountSum = '0';

        foreach ($milestones as $row) {
            $percentSum = bcadd($percentSum, (string) $row['percentage'], self::MONEY_SCALE);
            $amountSum = bcadd($amountSum, (string) $row['amount'], self::MONEY_SCALE);
        }

        $percentOk = bccomp($percentSum, self::FULL_PERCENTAGE, self::MONEY_SCALE) === 0;
        $amountOk = bccomp($amountSum, $grandTotal, self::MONEY_SCALE) === 0;

        if (! $percentOk && ! $amountOk) {
            throw ValidationException::withMessages([
                'milestones' => [__('sales_orders.milestones_must_total_full')],
            ]);
        }
    }
}

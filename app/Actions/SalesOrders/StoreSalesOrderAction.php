<?php

namespace App\Actions\SalesOrders;

use App\Actions\Sales\CalculatesSalesDocumentLines;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Services\Inventory\ProductUnitFactorResolver;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Membuat atau memperbarui pesanan penjualan berstatus `draft` beserta barisnya dan termin milestone.
 *
 * - Nomor SO otomatis (GenerateSalesOrderNumberAction) bila tidak dikirim.
 * - Harga baris: bila `unit_price` kosong dan produk ada, memakai ResolveProductPriceAction.
 * - Pajak & total baris: CalculatesSalesDocumentLines (sama dengan penawaran; tidak ada rumus ganda).
 * - Mode milestone: `SUM(percentage) = 100.00` DAN `SUM(amount) = grand_total` (bcmath, skala 2).
 */
class StoreSalesOrderAction
{
    private const MONEY_SCALE = 2;

    private const FULL_PERCENTAGE = '100.00';

    public function __construct(
        private readonly GenerateSalesOrderNumberAction $numbers,
        private readonly CalculatesSalesDocumentLines $lines,
        private readonly ProductUnitFactorResolver $unitFactors,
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
            $storedLines = $order->items()->get();
            $order->items()->delete();
            $order->billingMilestones()->delete();

            $totals = $this->syncItems($order, $items, Carbon::parse($order->order_date), $storedLines);

            $order->forceFill($totals)->save();

            $this->syncMilestones($order, $milestones, (string) $order->billing_mode, $totals['grand_total']);
        }, 'concurrency.conflict');
    }

    /**
     * @param  list<array<string, mixed>>  $milestones
     */
    public function replaceDraftMilestones(SalesOrder $order, string $billingMode, array $milestones): void
    {
        TransactionRetrier::run(function () use ($order, $billingMode, $milestones): void {
            $order->billingMilestones()->delete();

            $this->syncMilestones($order, $milestones, $billingMode, (string) $order->grand_total);
        }, 'concurrency.conflict');
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<int, SalesOrderItem>|null  $storedLines  baris sebelum disimpan ulang
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private function syncItems(SalesOrder $order, array $items, Carbon $orderDate, ?Collection $storedLines = null): array
    {
        $subtotal = '0';
        $discount = '0';
        $tax = '0';
        $grand = '0';
        $factors = $this->unitFactors->forItems($items, $storedLines);

        foreach ($items as $index => $row) {
            $product = isset($row['product_id']) ? Product::query()->find((int) $row['product_id']) : null;
            $quantity = (string) $row['quantity'];
            $resolved = $this->lines->resolveUnitPrice(
                $row,
                $product,
                $order->customer->category_id,
                $order->branch_id,
                $orderDate,
                $quantity,
                $factors[$index],
            );
            $calc = $this->lines->calculateLine($row, $resolved, $quantity, $orderDate);

            SalesOrderItem::query()->create([
                'sales_order_id' => $order->id,
                'product_id' => $product?->id,
                'warehouse_id' => $row['warehouse_id'] ?? null,
                'item_type' => $row['item_type'] ?? SalesOrderItem::ITEM_TYPE_STOCKABLE,
                'unit_id' => $row['unit_id'] ?? null,
                'conversion_factor' => $factors[$index],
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
     * Jadwal valid bila total persentase = 100.00 DAN total nominal = grand_total (bcmath, skala 2).
     * Keduanya wajib cocok agar `percentage` dan `amount` tidak pernah saling bertentangan
     * (mis. [50,50]% dengan nominal [900000,900000] pada grand_total 1.000.000 ditolak).
     * `amount` wajib dikirim (lihat StoreSalesOrderRequest), sehingga tidak ada nominal yang diturunkan diam-diam.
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

            if (bccomp($grandTotal, '0', self::MONEY_SCALE) > 0
                && bccomp((string) $row['amount'], '0', self::MONEY_SCALE) <= 0) {
                throw ValidationException::withMessages([
                    'milestones' => [__('sales_orders.milestones_must_total_full')],
                ]);
            }
        }

        $percentOk = bccomp($percentSum, self::FULL_PERCENTAGE, self::MONEY_SCALE) === 0;
        $amountOk = bccomp($amountSum, $grandTotal, self::MONEY_SCALE) === 0;

        if (! $percentOk || ! $amountOk) {
            throw ValidationException::withMessages([
                'milestones' => [__('sales_orders.milestones_must_total_full')],
            ]);
        }
    }
}

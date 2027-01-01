<?php

namespace App\Actions\CustomerInvoices;

use App\Actions\Concerns\CalculatesTransactionLineTotals;
use App\Actions\Concerns\RecreatesItems;
use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\TaxRule;
use App\Services\Tax\LineTaxSnapshotCalculator;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class SyncCustomerInvoiceItemsAction
{
    use CalculatesTransactionLineTotals;
    use RecreatesItems;
    use SnapshotsDocumentFx;

    private const SOURCE_LINKS = ['sales_order_item_id', 'delivery_order_item_id'];

    public function __construct(
        private readonly SyncCustomerInvoiceTaxLinesAction $syncTaxLines,
        private readonly LineTaxSnapshotCalculator $lineTax,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  int|null  $taxGroupId  grup pajak yang dipilih pengguna; null = dicari oleh SyncCustomerInvoiceTaxLinesAction
     */
    public function execute(CustomerInvoice $customerInvoice, array $items, ?int $taxGroupId = null): void
    {
        if ($customerInvoice->journal_entry_id !== null && $customerInvoice->status !== 'draft') {
            $this->updatePostedLines($customerInvoice, $items);

            return;
        }

        $items = $this->withSourceLinks($customerInvoice, $items);

        $taxRules = $this->loadTaxRules($items);
        $lineSummaries = [];
        $hasTaxRule = false;

        $normalized = $this->recreateItems($customerInvoice->items(), $items, function (array $item, int|string $index) use ($customerInvoice, $taxRules, &$lineSummaries, &$hasTaxRule): array {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $discountPercent = (float) ($item['discount_percent'] ?? 0);
            $taxRuleId = isset($item['tax_rule_id']) && $item['tax_rule_id'] !== '' ? (int) $item['tax_rule_id'] : null;
            $taxRule = $taxRuleId !== null ? $taxRules->get($taxRuleId) : null;

            if ($taxRuleId !== null) {
                $this->assertUsableTaxRule($taxRule, $customerInvoice, $index);
            }

            if ($taxRule instanceof TaxRule) {
                $hasTaxRule = true;
                $taxCalc = $this->lineTax->calculate(
                    $item['quantity'],
                    $item['unit_price'],
                    $item['discount_percent'] ?? '0',
                    $taxRule,
                );
                $lineSummaries[] = $taxCalc;
                $taxPercent = $taxCalc['tax_percent'];
                $taxRuleId = $taxCalc['tax_rule_id'];
                $dppMultiplierSnapshot = $taxCalc['dpp_multiplier_snapshot'];
                $dppAmount = $taxCalc['dpp_amount'];
                $taxAmount = $taxCalc['tax_amount'];
                $lineTotal = $taxCalc['line_total'];
            } else {
                $taxPercent = (float) ($item['tax_percent'] ?? 0);
                $taxRuleId = null;
                $dppMultiplierSnapshot = null;
                $dppAmount = null;
                $taxAmount = null;
                $lineTotal = $this->calculateLineTotal($quantity, $unitPrice, $discountPercent, $taxPercent);

                if ($taxRules->isNotEmpty()) {
                    $lineSummaries[] = $this->lineTax->summarizeLegacyLine(
                        $item['quantity'],
                        $item['unit_price'],
                        $item['discount_percent'] ?? '0',
                        $lineTotal,
                    );
                }
            }

            return [
                'product_id' => $item['product_id'] ?? null,
                'account_id' => (int) $item['account_id'],
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_id' => $item['unit_id'] ?? null,
                'unit_price' => $unitPrice,
                'discount_percent' => $discountPercent,
                'tax_percent' => $taxPercent,
                'tax_rule_id' => $taxRuleId,
                'dpp_multiplier_snapshot' => $dppMultiplierSnapshot,
                'dpp_amount' => $dppAmount,
                'tax_amount' => $taxAmount,
                'line_total' => $lineTotal,
                'sales_order_item_id' => $item['sales_order_item_id'],
                'delivery_order_item_id' => $item['delivery_order_item_id'],
                'notes' => $item['notes'] ?? null,
            ];
        });

        if ($hasTaxRule) {
            $totals = $this->lineTax->sumHeaderTotals($lineSummaries);
            $subtotal = $totals['subtotal'];
            $discountAmount = $totals['discount_amount'];
            $taxAmount = $totals['tax_amount'];
            $grandTotal = $totals['grand_total'];
        } else {
            $subtotal = (string) $this->calculateSubtotal($normalized);
            $discountAmount = (string) $this->calculateDiscountAmount($normalized);
            $taxAmount = (string) $this->calculateTaxAmount($normalized);
            $grandTotal = (string) $this->calculateGrandTotal($normalized);
        }

        $customerInvoice->fill([
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            ...$this->fxSnapshot($customerInvoice, $subtotal, $taxAmount, $grandTotal),
        ]);
        $customerInvoice->update(['amount_due' => $customerInvoice->balanceBeforeWithholding()]);

        // Baris pajak belum ada, atau masih menunjuk baris yang baru saja dihapus (#1993, #2021).
        $this->syncTaxLines->execute($customerInvoice, $taxGroupId);
    }

    /**
     * Draft PUT tanpa items: kurs & base_* dihitung ulang dari total tersimpan (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    public function refreshHeaderFx(CustomerInvoice $customerInvoice, array $changes, bool $currencyChanged): void
    {
        $this->refreshInvoiceLikeFx($customerInvoice, $changes, 'invoice_date', $currencyChanged);
    }

    /**
     * @throws ValidationException 422 bila aturan yang dipilih tidak berlaku untuk baris penjualan
     */
    private function assertUsableTaxRule(?TaxRule $taxRule, CustomerInvoice $invoice, int|string $index): void
    {
        if (! $taxRule instanceof TaxRule) {
            throw ValidationException::withMessages([
                "items.{$index}.tax_rule_id" => [__('customer_invoices.tax_rule_not_effective', [
                    'date' => $invoice->invoice_date->toDateString(),
                ])],
            ]);
        }

        if (! $this->lineTax->supportsDirection($taxRule, LineTaxSnapshotCalculator::OUTPUT_VAT_TYPE)) {
            throw ValidationException::withMessages([
                "items.{$index}.tax_rule_id" => [__('customer_invoices.tax_rule_direction_invalid')],
            ]);
        }

        if (! $taxRule->isConsultantApproved()) {
            throw ValidationException::withMessages([
                "items.{$index}.tax_rule_id" => [__('customer_invoices.tax_rule_u6_required')],
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return EloquentCollection<int, TaxRule>
     */
    private function loadTaxRules(array $items): EloquentCollection
    {
        $ids = [];

        foreach ($items as $item) {
            if (isset($item['tax_rule_id']) && $item['tax_rule_id'] !== '') {
                $ids[] = (int) $item['tax_rule_id'];
            }
        }

        if ($ids === []) {
            return new EloquentCollection;
        }

        return TaxRule::query()->whereKey(array_values(array_unique($ids)))->get()->keyBy('id');
    }

    /**
     * Baris draf dibuat ulang setiap disimpan, jadi tautan ke baris pesanan dan surat jalan dibawa dari baris lama.
     * Tanpa tautan itu, surat jalan yang sama bisa ditagih dua kali (#2006).
     *
     * Tautan hanya bisa dipertahankan, tidak bisa dibuat: pasangan yang dikirim harus sudah tersimpan di faktur ini.
     * Klien yang tidak mengirim field tautan dicocokkan lewat `id` baris; tanpa keduanya, baris dianggap manual.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException 422 bila tautan atau id baris bukan milik faktur ini
     */
    private function withSourceLinks(CustomerInvoice $customerInvoice, array $items): array
    {
        /** @var EloquentCollection<int, CustomerInvoiceItem> $storedLines */
        $storedLines = $customerInvoice->items()->get();

        foreach ($items as $index => $item) {
            $salesOrderItemId = StrictPositiveInt::coerce($item['sales_order_item_id'] ?? null);
            $deliveryOrderItemId = StrictPositiveInt::coerce($item['delivery_order_item_id'] ?? null);
            $lineId = Arr::hasAny($item, self::SOURCE_LINKS) ? null : StrictPositiveInt::coerce($item['id'] ?? null);

            if ($salesOrderItemId === null && $deliveryOrderItemId === null && $lineId === null) {
                $items[$index] = [...$item, ...array_fill_keys(self::SOURCE_LINKS, null)];

                continue;
            }

            $source = $lineId !== null
                ? $storedLines->find($lineId)
                : $storedLines->first(fn (CustomerInvoiceItem $line): bool => $line->sales_order_item_id === $salesOrderItemId
                    && $line->delivery_order_item_id === $deliveryOrderItemId);

            if ($source === null) {
                $field = match (true) {
                    $lineId !== null => 'id',
                    $storedLines->contains('sales_order_item_id', $salesOrderItemId) => 'delivery_order_item_id',
                    default => 'sales_order_item_id',
                };

                throw ValidationException::withMessages([
                    "items.{$index}.{$field}" => [__('customer_invoices.line_source_mismatch')],
                ]);
            }

            $items[$index] = [...$item, ...$source->only(self::SOURCE_LINKS)];
        }

        return $items;
    }

    /**
     * Faktur yang sudah dijurnal: nilai, akun, dan jumlah baris sudah dikunci LocksPostedDocumentValues, jadi hanya
     * teks baris yang bisa berubah. Baris tidak dibuat ulang agar tautan pajak, pesanan, dan returnya tetap utuh.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function updatePostedLines(CustomerInvoice $customerInvoice, array $items): void
    {
        $rows = array_values($items);

        foreach ($customerInvoice->items()->orderBy('id')->get() as $index => $line) {
            if (isset($rows[$index])) {
                $line->update([
                    'description' => $rows[$index]['description'],
                    'notes' => $rows[$index]['notes'] ?? null,
                ]);
            }
        }

        $customerInvoice->update(['amount_due' => $customerInvoice->outstandingAmountDue()]);
    }
}

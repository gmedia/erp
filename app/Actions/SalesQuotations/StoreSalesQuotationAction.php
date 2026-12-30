<?php

namespace App\Actions\SalesQuotations;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\DocumentSequences\SyncYearlyDocumentCounterAction;
use App\Actions\Sales\CalculatesSalesDocumentLines;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Services\Inventory\ProductUnitFactorResolver;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Membuat penawaran penjualan beserta barisnya dalam satu transaksi.
 *
 * - Nomor dokumen otomatis (kode `sales_quotation`) bila tidak dikirim.
 * - Harga baris: bila `unit_price` kosong dan produk ada, memakai ResolveProductPriceAction.
 * - Pajak baris: tarif diambil dari baris `tax_rules` yang berlaku (TaxRuleLookupService),
 *   tidak pernah dari konstanta kode.
 */
class StoreSalesQuotationAction
{
    private const DOCUMENT_TYPE = 'sales_quotation';

    private const DEFAULT_PREFIX = 'SQ';

    private const DEFAULT_FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const DEFAULT_PADDING = 6;

    public function __construct(
        private readonly GenerateDocumentNumberAction $numbers,
        private readonly CalculatesSalesDocumentLines $lines,
        private readonly ProductUnitFactorResolver $unitFactors,
        private readonly EnsureDefaultDocumentSequenceAction $defaults,
        private readonly SyncYearlyDocumentCounterAction $syncCounter,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  Atribut header tervalidasi (tanpa `items`).
     * @param  list<array<string, mixed>>  $items  Baris tervalidasi.
     */
    public function execute(array $attributes, array $items, ?int $createdBy): SalesQuotation
    {
        return TransactionRetrier::run(function () use ($attributes, $items, $createdBy): SalesQuotation {
            $quotationDate = Carbon::parse($attributes['quotation_date']);
            $companyId = (int) ($attributes['company_id'] ?? DocumentSequence::DEFAULT_COMPANY_ID);

            $quotationNumber = $attributes['quotation_number'] ?? null;

            if ($quotationNumber === null) {
                $branchId = (int) $attributes['branch_id'];
                $resolvedCompanyId = $this->ensureDefaultSequence($companyId, $branchId);

                $this->syncCounter->execute(
                    companyId: $resolvedCompanyId,
                    documentType: self::DOCUMENT_TYPE,
                    prefix: self::DEFAULT_PREFIX,
                    formatPattern: self::DEFAULT_FORMAT_PATTERN,
                    padding: self::DEFAULT_PADDING,
                    date: $quotationDate,
                    modelClass: SalesQuotation::class,
                    numberColumn: 'quotation_number',
                    branchId: $branchId,
                );

                $quotationNumber = $this->numbers->execute(
                    documentType: self::DOCUMENT_TYPE,
                    branchId: $branchId,
                    date: $quotationDate,
                    companyId: $resolvedCompanyId,
                );
            }

            $quotation = SalesQuotation::query()->create([
                ...$attributes,
                'quotation_number' => $quotationNumber,
                'currency' => 'IDR',
                'status' => $attributes['status'] ?? SalesQuotation::STATUS_DRAFT,
                'created_by' => $createdBy,
                'subtotal' => 0,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'grand_total' => 0,
            ]);

            $quotation->setRelation('customer', $quotation->customer()->first());

            $totals = $this->syncItems($quotation, $items, $quotationDate);

            $quotation->forceFill($totals)->save();

            return $quotation;
        }, 'concurrency.conflict');
    }

    /**
     * Sinkron ulang baris & total untuk penawaran draft (dipakai saat update). Baris lama dihapus dahulu.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function syncItemsOnly(SalesQuotation $quotation, array $items): void
    {
        $quotation->setRelation('customer', $quotation->customer()->first());

        $storedLines = $quotation->items()->get();
        $quotation->items()->delete();

        $totals = $this->syncItems($quotation, $items, Carbon::parse($quotation->quotation_date), $storedLines);

        $quotation->forceFill($totals)->save();
    }

    /**
     * Memastikan ada definisi nomor `sales_quotation` yang aktif sebelum nomor dibuat.
     *
     * Definisi yang sudah dikonfigurasi admin (spesifik cabang maupun global) tidak pernah ditimpa:
     * bila sudah ada, method ini tidak mengubah apa pun. Bila belum, dibuat default `SQ` global
     * (`period_key = ALL`, `yearly`, padding 6). Pembuatan idempoten: pembuat kedua yang kalah
     * balapan menerima 1062 dan cukup membaca baris yang sudah dibuat pesaingnya.
     */
    private function ensureDefaultSequence(int $companyId, int $branchId): ?int
    {
        return $this->defaults->execute(
            documentType: self::DOCUMENT_TYPE,
            companyId: $companyId,
            prefix: self::DEFAULT_PREFIX,
            formatPattern: self::DEFAULT_FORMAT_PATTERN,
            padding: self::DEFAULT_PADDING,
            branchId: $branchId,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  Collection<int, SalesQuotationItem>|null  $storedLines  baris sebelum disimpan ulang
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private function syncItems(SalesQuotation $quotation, array $items, Carbon $quotationDate, ?Collection $storedLines = null): array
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
                $quotation->customer->category_id,
                $quotation->branch_id,
                $quotationDate,
                $quantity,
                $factors[$index],
            );
            $calc = $this->lines->calculateLine($row, $resolved, $quantity, $quotationDate);

            SalesQuotationItem::query()->create([
                'sales_quotation_id' => $quotation->id,
                'product_id' => $product?->id,
                'item_type' => $row['item_type'] ?? SalesQuotationItem::TYPE_STOCKABLE,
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

            $subtotal = bcadd($subtotal, $calc['gross'], 2);
            $discount = bcadd($discount, $calc['discount'], 2);
            $tax = bcadd($tax, $calc['tax_amount'], 2);
            $grand = bcadd($grand, $calc['line_total'], 2);
        }

        return [
            'subtotal' => $subtotal,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'grand_total' => $grand,
        ];
    }
}

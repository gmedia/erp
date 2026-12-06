<?php

namespace App\Actions\SalesQuotations;

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\ProductPrices\ResolveProductPriceAction;
use App\Models\Company;
use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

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

    private const MYSQL_DUPLICATE_ENTRY = 1062;

    public function __construct(
        private readonly GenerateDocumentNumberAction $numbers,
        private readonly ResolveProductPriceAction $prices,
        private readonly TaxRuleLookupService $taxRules,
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
                $this->ensureDefaultSequence($companyId);

                $quotationNumber = $this->numbers->execute(
                    documentType: self::DOCUMENT_TYPE,
                    branchId: (int) $attributes['branch_id'],
                    date: $quotationDate,
                    companyId: $companyId,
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
     * Sinkron ulang baris & total untuk penawaran draft (dipakai saat update).
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function syncItemsOnly(SalesQuotation $quotation, array $items): void
    {
        $quotation->setRelation('customer', $quotation->customer()->first());

        $totals = $this->syncItems($quotation, $items, Carbon::parse($quotation->quotation_date));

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
    private function ensureDefaultSequence(int $companyId): void
    {
        // Kunci pencarian harus sama dengan kunci penyimpanan dan kunci resolve di GenerateDocumentNumberAction.
        $resolvedCompanyId = $this->resolveCompanyId($companyId);

        $exists = DocumentSequence::query()
            ->active()
            ->where('company_id', $resolvedCompanyId)
            ->where('document_type', self::DOCUMENT_TYPE)
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->exists();

        if ($exists) {
            return;
        }

        try {
            DocumentSequence::query()->create([
                'company_id' => $this->resolveCompanyId($companyId),
                'branch_id' => null,
                'document_type' => self::DOCUMENT_TYPE,
                'prefix' => self::DEFAULT_PREFIX,
                'format_pattern' => self::DEFAULT_FORMAT_PATTERN,
                'period_key' => DocumentSequence::PERIOD_ALL,
                'reset_policy' => 'yearly',
                'padding' => self::DEFAULT_PADDING,
                'last_number' => 0,
                'is_active' => true,
            ]);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) !== self::MYSQL_DUPLICATE_ENTRY) {
                throw $exception;
            }
        }
    }

    /**
     * Perusahaan yang dirujuk harus ada di tabel `companies`; bila tidak, kembalikan null
     * (kolom nullable) agar definisi default tidak gagal FK. Selaras dengan GenerateDocumentNumberAction.
     */
    private function resolveCompanyId(int $companyId): ?int
    {
        return Company::query()->whereKey($companyId)->exists() ? $companyId : null;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{subtotal: string, discount_amount: string, tax_amount: string, grand_total: string}
     */
    private function syncItems(SalesQuotation $quotation, array $items, Carbon $quotationDate): array
    {
        $subtotal = '0';
        $discount = '0';
        $tax = '0';
        $grand = '0';

        foreach ($items as $index => $row) {
            $product = isset($row['product_id']) ? Product::query()->find((int) $row['product_id']) : null;
            $quantity = (string) $row['quantity'];
            $resolved = $this->resolveUnitPrice($row, $product, $quotation, $quotationDate, $quantity);
            $calc = $this->calculateLine($row, $resolved, $quantity, $quotationDate);

            SalesQuotationItem::query()->create([
                'sales_quotation_id' => $quotation->id,
                'product_id' => $product?->id,
                'item_type' => $row['item_type'] ?? SalesQuotationItem::TYPE_STOCKABLE,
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

    /**
     * @param  array<string, mixed>  $row
     * @return array{unit_price: string, price_source: string, is_tax_inclusive: bool}
     */
    private function resolveUnitPrice(array $row, ?Product $product, SalesQuotation $quotation, Carbon $date, string $quantity): array
    {
        $priceSource = $row['price_source'] ?? null;
        $explicitInclusive = array_key_exists('is_tax_inclusive', $row) ? (bool) $row['is_tax_inclusive'] : null;

        if (isset($row['unit_price']) && $row['unit_price'] !== '') {
            // Harga dari price list (payload UI: unit_price + price_source=price_list) tanpa flag eksplisit:
            // flag diambil dari price list secara otoritatif agar pajak tidak dihitung ganda / terlewat.
            if ($explicitInclusive === null && $product !== null && $priceSource === SalesQuotationItem::PRICE_SOURCE_PRICE_LIST) {
                $explicitInclusive = (bool) $this->prices->execute(
                    product: $product,
                    customerCategoryId: $quotation->customer->category_id,
                    branchId: $quotation->branch_id,
                    transactionDate: $date,
                    quantity: $quantity,
                )['is_tax_inclusive'];
            }

            return [
                'unit_price' => (string) $row['unit_price'],
                'price_source' => $priceSource ?? SalesQuotationItem::PRICE_SOURCE_MANUAL_OVERRIDE,
                'is_tax_inclusive' => $explicitInclusive ?? false,
            ];
        }

        if ($product === null) {
            return [
                'unit_price' => '0',
                'price_source' => SalesQuotationItem::PRICE_SOURCE_MANUAL_OVERRIDE,
                'is_tax_inclusive' => $explicitInclusive ?? false,
            ];
        }

        $resolved = $this->prices->execute(
            product: $product,
            customerCategoryId: $quotation->customer->category_id,
            branchId: $quotation->branch_id,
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
     * Rumus pajak (DPP Nilai Lain memakai `dpp_multiplier`, mis. 11/12 = 0.91666667):
     * - Eksklusif: DPP = base * m; pajak = DPP * rate / 100; total = base + pajak.
     * - Inklusif:  tarif efektif = rate * m; pajak = base * efektif / (100 + efektif); total = base.
     *
     * Harga dari price list berstatus is_tax_inclusive diperlakukan inklusif (hindari pajak ganda).
     *
     * @param  array<string, mixed>  $row
     * @param  array{unit_price: string, price_source: string, is_tax_inclusive: bool}  $resolved
     * @return array{
     *     gross: string, discount: string, tax_amount: string, line_total: string,
     *     tax_rule_id: int|null, tax_percent: string, is_tax_inclusive: bool
     * }
     */
    private function calculateLine(array $row, array $resolved, string $quantity, Carbon $date): array
    {
        $gross = bcmul($quantity, $resolved['unit_price'], 2);
        $discountPercent = (string) ($row['discount_percent'] ?? '0');
        $discount = bcdiv(bcmul($gross, $discountPercent, 4), '100', 2);
        $base = bcsub($gross, $discount, 2);

        $rule = $this->resolveTaxRule($row, $date);
        $ratePercent = $rule !== null ? (string) $rule->rate_percent : '0';
        $multiplier = $rule !== null ? (string) $rule->dpp_multiplier : '1';
        $isInclusive = $rule !== null && ((bool) $rule->is_inclusive || $resolved['is_tax_inclusive']);

        if ($isInclusive) {
            $effectiveRate = bcmul($ratePercent, $multiplier, 8);
            $tax = bcdiv(bcmul($base, $effectiveRate, 4), bcadd('100', $effectiveRate, 8), 2);
            $lineTotal = $base;
        } else {
            // DPP dijaga presisi 8 digit (tidak dipotong 2 digit) agar pajak akhir tidak bergeser 1 sen.
            $dpp = bcmul($base, $multiplier, 8);
            $tax = bcdiv(bcmul($dpp, $ratePercent, 8), '100', 2);
            $lineTotal = bcadd($base, $tax, 2);
        }

        return [
            'gross' => $gross,
            'discount' => $discount,
            'tax_amount' => $tax,
            'line_total' => $lineTotal,
            'tax_rule_id' => $rule?->id,
            'tax_percent' => $ratePercent,
            'is_tax_inclusive' => $isInclusive,
        ];
    }

    /**
     * Aturan PPN penjualan (non-withholding) yang berlaku pada tanggal penawaran. Aturan PPh
     * (withholding) tidak pernah ikut menambah `line_total`. `tax_rule_id` eksplisit diutamakan
     * bila memenuhi syarat; selain itu dipilih `ppn_output` pertama.
     */
    private function resolveTaxRule(array $row, Carbon $date): ?TaxRule
    {
        $taxGroupId = $row['tax_group_id'] ?? null;

        if ($taxGroupId === null) {
            return null;
        }

        $rules = $this->taxRules->activeRulesFor((int) $taxGroupId, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->is_withholding)
            ->sortBy(fn (TaxRule $rule): int => $rule->tax_type === 'ppn_output' ? 0 : 1)
            ->values();

        if (isset($row['tax_rule_id'])) {
            $explicit = $rules->firstWhere('id', (int) $row['tax_rule_id']);

            if ($explicit !== null) {
                return $explicit;
            }
        }

        return $rules->first();
    }
}

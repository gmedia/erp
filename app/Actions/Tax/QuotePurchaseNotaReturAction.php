<?php

namespace App\Actions\Tax;

use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Exceptions\ApiErrorException;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\TaxInvoice;
use App\Services\Tax\CoretaxReturPmTemplate;
use App\Services\Tax\PurchaseReturnTaxCalculator;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * DPP dan PPN nota retur pembelian atas satu Faktur Pajak masukan (#2252), beserta seluruh syaratnya.
 *
 * Angkanya memakai kalkulator yang sama dengan ekspor Retur PM dan tidak pernah berasal dari klien.
 */
class QuotePurchaseNotaReturAction
{
    use InteractsWithTaxInvoicePeriod;

    /** Status faktur masukan yang sudah terbit dan masih berlaku. */
    public const ORIGINAL_STATUSES = [
        TaxInvoice::STATUS_READY_TO_EXPORT,
        TaxInvoice::STATUS_EXPORTED,
        TaxInvoice::STATUS_REPORTED,
    ];

    public const ORIGINAL_KINDS = [TaxInvoice::KIND_FAKTUR_PAJAK, TaxInvoice::KIND_FAKTUR_PENGGANTI];

    public function __construct(
        private readonly PurchaseReturnTaxCalculator $calculator,
    ) {}

    /**
     * @param  array<int, list<TaxInvoice>>|null  $activeNotesByBill
     * @param  array<int, array{dpp: string, ppn: string, ppnbm: string}>|null  $activeTotalsByOriginal
     * @return array{dpp: string, ppn: string, vat_by_item: array<int, string>} `vat_by_item` = id baris tagihan => PPN
     *
     * @throws ApiErrorException 422 bila retur atau faktur asal tidak memenuhi syarat
     */
    public function execute(
        TaxInvoice $original,
        SupplierReturn $supplierReturn,
        ?array $activeNotesByBill = null,
        ?array $activeTotalsByOriginal = null,
    ): array {
        if ($supplierReturn->status !== 'confirmed') {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.return_not_confirmed', 'purchase_nota_retur.return_not_confirmed');
        }

        $bill = $this->billOf($original, $supplierReturn);

        if (bccomp((string) $original->ppnbm_idr, '0', 2) !== 0) {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.luxury_tax_unsupported', 'purchase_nota_retur.luxury_tax_unsupported');
        }

        $bill->loadMissing('items');
        $supplierReturn->loadMissing('items.goodsReceiptItem');
        $quantities = $this->calculator->returnedQuantities($bill, $supplierReturn);

        if ($quantities === []) {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.goods_mismatch', 'purchase_nota_retur.goods_mismatch');
        }

        $preloadedNotes = $activeNotesByBill !== null && array_key_exists((int) $bill->getKey(), $activeNotesByBill)
            ? $activeNotesByBill[(int) $bill->getKey()]
            : null;
        $this->assertWithinBilledQuantities($bill, $quantities, $preloadedNotes);

        $billed = $bill->items
            ->filter(fn ($item): bool => $this->calculator->isTaxed($item))
            ->mapWithKeys(fn ($item): array => [$item->id => (string) $item->quantity])
            ->all();
        $rate = (string) $original->tax_exchange_rate;
        $full = $this->totals($bill, $billed, $rate);
        $this->assertOriginalCoversBill($original, $full);

        $returned = $this->totals($bill, $quantities, $rate);
        $used = $activeTotalsByOriginal !== null && array_key_exists((int) $original->getKey(), $activeTotalsByOriginal)
            ? $activeTotalsByOriginal[(int) $original->getKey()]
            : $this->activeNotaReturTotals($original);

        return [
            'dpp' => $this->withinRemaining($returned[$this->dppBasis($original, $full)], (string) $original->dpp_idr, $used['dpp']),
            'ppn' => $this->withinRemaining($returned['vat'], (string) $original->ppn_idr, $used['ppn']),
            'vat_by_item' => $returned['vat_by_item'],
        ];
    }

    /**
     * Tagihan terposting di balik faktur masukan terbit, dari pemasok dan perusahaan yang sama dengan returnya.
     */
    private function billOf(TaxInvoice $original, SupplierReturn $supplierReturn): SupplierBill
    {
        $bill = $original->getRelationValue('source');

        if ($original->direction !== TaxInvoice::DIRECTION_INPUT
            || ! in_array($original->document_kind, self::ORIGINAL_KINDS, true)
            || ! in_array($original->status, self::ORIGINAL_STATUSES, true)
            || ! $bill instanceof SupplierBill
            || ! in_array($bill->status, PostSupplierBillJournalAction::POSTABLE_STATUSES, true)
            || (int) $bill->supplier_id !== (int) $supplierReturn->supplier_id
            || ! $this->isSameCompany($original->company_id, $supplierReturn->company_id)
            || ! $this->isSameCompany($bill->company_id, $supplierReturn->company_id)) {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.original_not_eligible', 'purchase_nota_retur.original_not_eligible');
        }

        return $bill;
    }

    /** Baris lama tanpa `company_id` sudah disaring cakupan perusahaan di controller. */
    private function isSameCompany(int|string|null $first, int|string|null $second): bool
    {
        return $first === null || $second === null || (int) $first === (int) $second;
    }

    /**
     * Jumlah retur seluruh nota aktif atas tagihan ini tidak boleh melebihi jumlah yang ditagih, per baris.
     * Nota atas faktur yang sudah diganti ikut dihitung karena barangnya sama.
     *
     * @param  array<int, string>  $quantities
     * @param  list<TaxInvoice>|null  $activeNotes
     */
    private function assertWithinBilledQuantities(SupplierBill $bill, array $quantities, ?array $activeNotes = null): void
    {
        $notes = $activeNotes ?? TaxInvoice::query()
            ->activePurchaseNotaReturOf($bill)
            ->with(['source' => fn (MorphTo $source) => $source->morphWith([SupplierReturn::class => ['items.goodsReceiptItem']])])
            ->get()
            ->all();

        foreach ($notes as $note) {
            $source = $note->getRelationValue('source');

            foreach ($this->calculator->returnedQuantities($bill, $source instanceof SupplierReturn ? $source : null) as $itemId => $quantity) {
                if (isset($quantities[$itemId])) {
                    $quantities[$itemId] = bcadd($quantities[$itemId], $quantity, 2);
                }
            }
        }

        foreach ($quantities as $itemId => $quantity) {
            if (bccomp($quantity, (string) $bill->items->find($itemId)?->quantity, 2) === 1) {
                throw $this->exceedsOriginal();
            }
        }
    }

    /**
     * PPN faktur asal yang jauh lebih kecil dari PPN tagihannya berarti dasar hitungnya berbeda, misalnya harga
     * tagihan sudah termasuk PPN. Selisih pembulatan di bawah satu rupiah per barang dibiarkan.
     *
     * @param  array{tax_base: string, other_tax_base: string, vat: string, vat_by_item: array<int, string>}  $full
     */
    private function assertOriginalCoversBill(TaxInvoice $original, array $full): void
    {
        $shortfall = bcsub($full['vat'], (string) $original->ppn_idr, 2);

        if (bccomp((string) $original->dpp_idr, '0', 2) <= 0
            || bccomp($full['tax_base'], '0', 2) <= 0
            || bccomp($shortfall, (string) count($full['vat_by_item']), 2) >= 0) {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.original_amount_mismatch', 'purchase_nota_retur.original_amount_mismatch');
        }
    }

    /**
     * DPP faktur asal bisa dicatat sebagai harga jual atau DPP nilai lain; nota returnya memakai dasar yang sama.
     *
     * @param  array{tax_base: string, other_tax_base: string, vat: string, vat_by_item: array<int, string>}  $full
     * @return 'tax_base'|'other_tax_base'
     */
    private function dppBasis(TaxInvoice $original, array $full): string
    {
        $recorded = bcdiv((string) $original->ppn_idr, (string) $original->dpp_idr, 8);
        $distance = fn (string $base): string => ltrim(bcsub($recorded, bcdiv($full['vat'], $base, 8), 8), '-');

        return bccomp($distance($full['other_tax_base']), $distance($full['tax_base']), 8) < 0 ? 'other_tax_base' : 'tax_base';
    }

    /**
     * @param  array<int, string>  $quantities  id baris tagihan => jumlah
     * @return array{tax_base: string, other_tax_base: string, vat: string, vat_by_item: array<int, string>}
     */
    private function totals(SupplierBill $bill, array $quantities, string $exchangeRate): array
    {
        $conversion = CoretaxReturPmTemplate::definition()['mapping_config']['vat_rate_conversion'];
        $totals = ['tax_base' => '0.00', 'other_tax_base' => '0.00', 'vat' => '0.00', 'vat_by_item' => []];

        foreach ($bill->items as $item) {
            if (! isset($quantities[$item->id])) {
                continue;
            }

            $amounts = $this->calculator->amounts($item, $quantities[$item->id], $exchangeRate, $conversion);
            $totals['tax_base'] = bcadd($totals['tax_base'], $amounts['tax_base'], 2);
            $totals['other_tax_base'] = bcadd($totals['other_tax_base'], $amounts['other_tax_base'], 2);
            $totals['vat'] = bcadd($totals['vat'], $amounts['vat'], 2);
            $totals['vat_by_item'][$item->id] = $amounts['vat'];
        }

        return $totals;
    }

    /**
     * Batas kumulatif faktur asal. Kelebihan di bawah satu rupiah hanyalah pembulatan retur bertahap, jadi
     * nilainya disamakan dengan sisa faktur; ekspor Retur PM memakai toleransi yang sama.
     */
    private function withinRemaining(string $amount, string $originalAmount, string $used): string
    {
        $remaining = bcsub($originalAmount, $used, 2);
        $excess = bcsub($amount, $remaining, 2);

        if (bccomp($excess, '0', 2) <= 0) {
            return $amount;
        }

        if (bccomp($excess, '1', 2) >= 0 || bccomp($remaining, '0', 2) <= 0) {
            throw $this->exceedsOriginal();
        }

        return $remaining;
    }

    private function exceedsOriginal(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'purchase_nota_retur.exceeds_original', 'purchase_nota_retur.exceeds_original');
    }
}

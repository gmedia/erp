<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportTemplate;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\TaxInvoice;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Baris ekspor Retur Faktur Pajak Masukan untuk templat resmi DJP Retur PM v1.1 (#1948).
 *
 * Satu baris per nota retur berarah masukan. Faktur asalnya bersumber dari tagihan pemasok, dan jumlah yang
 * diretur dari retur pemasok. DJP meminta semua barang di faktur asal, jadi barang yang tidak diretur tetap
 * ditulis dengan jumlah retur `0`. Data wajib yang kosong menghentikan ekspor dengan pesan yang menyebut
 * nota returnya; nomor faktur, NPWP penjual, dan angka pajak tidak pernah ditebak.
 *
 * Isian per barang memakai dua desimal, sedangkan total dokumen memakai rupiah utuh seperti konverter DJP.
 *
 * @phpstan-type GoodsRow array{type: string, name: string, quantity: string, unit: string, unit_price: string, return_quantity: string, return_discount: string, return_tax_base: string, return_other_tax_base: string, uses_other_tax_base: bool, return_vat: string}
 */
class CoretaxReturPmDataset
{
    /** Nomor faktur Coretax. Faktur e-Faktur Desktop bernomor 16 digit tidak ada di contoh resmi. */
    private const INVOICE_NUMBER = '/\A\d{17}\z/';

    private const MAX_NUMBERS_IN_MESSAGE = 5;

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records  nota retur masukan (TaxInvoice)
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(CoretaxExportTemplate $template, Collection $records): Collection
    {
        /** @var EloquentCollection<int, TaxInvoice> $notes */
        $notes = EloquentCollection::make($records->all());
        $notes->loadMissing(['branch', 'source', 'replacedTaxInvoice.source']);
        $notes->loadMorph('source', [SupplierReturn::class => ['items.goodsReceiptItem']]);
        EloquentCollection::make($notes->pluck('replacedTaxInvoice')->filter()->all())
            ->loadMorph('source', [SupplierBill::class => ['items.product', 'items.goodsReceiptItem.unit']]);

        $config = $template->mapping_config;
        $this->assertComplete($notes, $config);

        return $notes->toBase()->map(fn (TaxInvoice $note): array => $this->row($note, $config))->values();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function row(TaxInvoice $note, array $config): array
    {
        $goods = $this->goods($note, $config);

        return [
            'invoice_number' => $this->invoiceNumber($note),
            'seller_tin' => $this->sellerTin($note),
            // Berbeda dari berkas DJP lain, tanggal di templat ini berformat DD-MM-YYYY.
            'return_date' => $note->tax_date->format('d-m-Y'),
            'total_tax_base' => $this->wholeRupiah($this->total($goods, 'return_tax_base')),
            'total_other_tax_base' => $this->wholeRupiah($this->total($goods, 'return_other_tax_base')),
            'total_vat' => $this->wholeRupiah($this->total($goods, 'return_vat')),
            'goods' => $goods,
        ];
    }

    /**
     * Semua barang ber-PPN di faktur asal. Barang tanpa PPN tidak pernah tercantum di faktur pajak.
     *
     * @param  array<string, mixed>  $config
     * @return list<GoodsRow>
     */
    private function goods(TaxInvoice $note, array $config): array
    {
        $returned = $this->returnedQuantities($note);
        $exchangeRate = (string) $note->replacedTaxInvoice?->tax_exchange_rate;
        $rows = [];

        foreach ($this->bill($note)->items ?? [] as $item) {
            if ($this->isTaxed($item)) {
                $rows[] = $this->goodsRow($item, $returned[$item->id] ?? '0', $exchangeRate, $config);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return GoodsRow
     */
    private function goodsRow(SupplierBillItem $item, string $returned, string $exchangeRate, array $config): array
    {
        $unitPrice = BcMath::round(bcmul((string) $item->unit_price, $exchangeRate, 8), 2);
        $gross = BcMath::round(bcmul($returned, $unitPrice, 4), 2);
        $discount = $this->percentOf($gross, (string) $item->discount_percent);
        $taxBase = bcsub($gross, $discount, 2);

        $conversion = (array) ($config['vat_rate_conversion'] ?? []);
        $usesOtherTaxBase = $conversion !== []
            && bccomp((string) $item->tax_percent, (string) $conversion['from_rate'], 2) === 0;
        $otherTaxBase = $usesOtherTaxBase
            ? bcdiv(bcmul($taxBase, (string) $conversion['dpp_numerator'], 4), (string) $conversion['dpp_denominator'], 8)
            : $taxBase;

        return [
            'type' => $item->product?->isStockable() ? 'A' : 'B',
            'name' => Str::squish($item->description ?: (string) $item->product?->name),
            'quantity' => $this->decimal((string) $item->quantity),
            'unit' => CoretaxUnitCodes::resolve($item->goodsReceiptItem?->unit, $config),
            'unit_price' => $this->decimal($unitPrice),
            'return_quantity' => $this->decimal($returned),
            'return_discount' => $this->decimal($discount),
            'return_tax_base' => $this->decimal($taxBase),
            'return_other_tax_base' => $this->decimal($otherTaxBase),
            'uses_other_tax_base' => $usesOtherTaxBase,
            'return_vat' => $this->decimal($this->percentOf($taxBase, (string) $item->tax_percent)),
        ];
    }

    /**
     * Jumlah yang diretur per baris tagihan pemasok. Kosong bila ada barang yang tidak dapat dipastikan
     * barisnya di faktur asal, atau jumlahnya melebihi faktur itu.
     *
     * @return array<int, string> id baris tagihan => jumlah diretur
     */
    private function returnedQuantities(TaxInvoice $note): array
    {
        $return = $note->getRelationValue('source');

        if (! $return instanceof SupplierReturn || $return->status !== 'confirmed') {
            return [];
        }

        $quantities = [];

        foreach ($return->items as $returnedItem) {
            $matches = $this->bill($note)?->items->filter(
                fn (SupplierBillItem $item): bool => $this->isSameGoods($item, $returnedItem),
            );
            $item = $matches?->first();

            if ($item === null || $matches->count() > 1) {
                return [];
            }

            if (! $this->isTaxed($item)) {
                continue;
            }

            $quantity = bcadd($quantities[$item->id] ?? '0', (string) $returnedItem->quantity_returned, 2);

            if (bccomp($quantity, (string) $item->quantity, 2) === 1) {
                return [];
            }

            $quantities[$item->id] = $quantity;
        }

        return $quantities;
    }

    /**
     * Tagihan menunjuk baris penerimaan barang, atau baris pesanan pembelian bila ditagih langsung dari PO.
     */
    private function isSameGoods(SupplierBillItem $item, SupplierReturnItem $returnedItem): bool
    {
        if ($item->goods_receipt_item_id !== null) {
            return (int) $item->goods_receipt_item_id === (int) $returnedItem->goods_receipt_item_id;
        }

        return $item->purchase_order_item_id !== null
            && (int) $item->purchase_order_item_id === (int) $returnedItem->goodsReceiptItem->purchase_order_item_id;
    }

    /**
     * @param  EloquentCollection<int, TaxInvoice>  $notes
     * @param  array<string, mixed>  $config
     *
     * @throws ApiErrorException 422 bila data wajib templat DJP belum lengkap
     */
    private function assertComplete(EloquentCollection $notes, array $config): void
    {
        $withoutBranchNpwp = $notes->first(fn (TaxInvoice $note): bool => blank($note->branch->npwp_16));

        if ($withoutBranchNpwp !== null) {
            throw $this->incomplete('coretax_export.retur_pm_branch_npwp_missing', ['branch' => $withoutBranchNpwp->branch->name]);
        }

        // Urutannya penting: nilai barang baru dapat dihitung setelah faktur asal dan barangnya dipastikan ada.
        $checks = [
            'coretax_export.retur_pm_invoice_number_invalid' => fn (TaxInvoice $note): bool => preg_match(self::INVOICE_NUMBER, $this->invoiceNumber($note)) !== 1,
            'coretax_export.retur_pm_seller_identity_missing' => fn (TaxInvoice $note): bool => $this->sellerTin($note) === '',
            'coretax_export.retur_pm_date_invalid' => fn (TaxInvoice $note): bool => ! $this->isDateReportable($note),
            'coretax_export.retur_pm_luxury_tax_unsupported' => fn (TaxInvoice $note): bool => $this->hasLuxuryTax($note),
            'coretax_export.retur_pm_goods_missing' => fn (TaxInvoice $note): bool => $this->returnedQuantities($note) === [],
            'coretax_export.retur_pm_amount_mismatch' => fn (TaxInvoice $note): bool => ! $this->matchesNote($note, $this->goods($note, $config)),
        ];

        foreach ($checks as $message => $isIncomplete) {
            $numbers = $notes->toBase()->filter($isIncomplete)->pluck('tax_invoice_number');

            if ($numbers->isNotEmpty()) {
                throw $this->incomplete($message, [
                    'numbers' => $numbers->take(self::MAX_NUMBERS_IN_MESSAGE)->implode(', '),
                    'count' => $numbers->count(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function incomplete(string $translationKey, array $replace): ApiErrorException
    {
        return ApiErrorException::translated(422, 'coretax_export.retur_pm_incomplete', $translationKey, $replace);
    }

    private function bill(TaxInvoice $note): ?SupplierBill
    {
        $bill = $note->replacedTaxInvoice?->getRelationValue('source');

        return $bill instanceof SupplierBill ? $bill : null;
    }

    private function isTaxed(SupplierBillItem $item): bool
    {
        return bccomp((string) $item->tax_percent, '0', 2) === 1;
    }

    /**
     * Nomor faktur pemasok tanpa pemisah titik, strip, atau spasi.
     */
    private function invoiceNumber(TaxInvoice $note): string
    {
        return (string) preg_replace('/[\s.\-]/', '', (string) $note->replacedTaxInvoice?->tax_invoice_number);
    }

    /**
     * Penjual orang pribadi memakai NIK sebagai NPWP 16 digit.
     */
    private function sellerTin(TaxInvoice $note): string
    {
        return (string) ($note->counterparty_npwp_16 ?: $note->counterparty_nik);
    }

    /**
     * Berkas ini tidak memuat masa pajak: Coretax melaporkan retur pada bulan `ReturnDate`, dan retur tidak
     * mungkin lebih awal dari faktur asalnya.
     */
    private function isDateReportable(TaxInvoice $note): bool
    {
        return $note->tax_date->year === $note->tax_period_year
            && $note->tax_date->month === $note->tax_period_month
            && ! $note->tax_date->lt($note->replacedTaxInvoice?->tax_date);
    }

    private function hasLuxuryTax(TaxInvoice $note): bool
    {
        return bccomp((string) $note->ppnbm_idr, '0', 2) !== 0
            || bccomp((string) $note->replacedTaxInvoice?->ppnbm_idr, '0', 2) !== 0;
    }

    /**
     * Pajak yang dilaporkan harus sama dengan nota retur di ERP. DPP nota retur boleh dicatat sebagai harga
     * jual maupun DPP nilai lain. Selisih di bawah satu rupiah dianggap pembulatan.
     *
     * @param  list<GoodsRow>  $goods
     */
    private function matchesNote(TaxInvoice $note, array $goods): bool
    {
        $isClose = fn (string $recorded, string $column): bool => bccomp(
            ltrim(bcsub($recorded, $this->total($goods, $column), 2), '-'),
            '1',
            2,
        ) === -1;

        return $isClose((string) $note->ppn_idr, 'return_vat')
            && ($isClose((string) $note->dpp_idr, 'return_tax_base') || $isClose((string) $note->dpp_idr, 'return_other_tax_base'));
    }

    /**
     * @param  list<GoodsRow>  $goods
     * @param  'return_tax_base'|'return_other_tax_base'|'return_vat'  $column
     */
    private function total(array $goods, string $column): string
    {
        return array_reduce($goods, fn (string $sum, array $row): string => bcadd($sum, $row[$column], 2), '0');
    }

    private function percentOf(string $amount, string $percent): string
    {
        return BcMath::round(bcdiv(bcmul($amount, $percent, 4), '100', 6), 2);
    }

    /**
     * Total dokumen dibulatkan ke rupiah utuh, dan tepat lima puluh sen ke angka genap, seperti keluaran
     * konverter resmi DJP. Contoh resmi hanya memuat angka bulat.
     */
    private function wholeRupiah(string $amount): string
    {
        $rupiah = bcadd($amount, '0', 0);
        $half = bccomp(bcsub($amount, $rupiah, 2), '0.5', 2);

        return $half === 1 || ($half === 0 && bcmod($rupiah, '2') === '1') ? bcadd($rupiah, '1', 0) : $rupiah;
    }

    /**
     * Paling banyak dua desimal, tanpa nol di belakang (mis. `10000`, `504166.67`).
     */
    private function decimal(string $value): string
    {
        return rtrim(rtrim(BcMath::round($value, 2), '0'), '.');
    }
}

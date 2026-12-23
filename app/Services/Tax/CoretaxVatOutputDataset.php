<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportTemplate;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\Unit;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Baris ekspor Faktur Pajak Keluaran untuk templat resmi DJP v1.4 (#1948).
 *
 * Satu baris per faktur dengan daftar `goods` dari rincian pajak dokumen sumber. Identitas wajib yang
 * kosong menghentikan ekspor dengan pesan yang menyebut fakturnya; NPWP dan angka pajak tidak pernah
 * ditebak. Data yang belum disimpan ERP memakai nilai bawaan resmi DJP dari templat (kode barang
 * `000000`, satuan `UM.0033` Lainnya).
 *
 * Seluruh nominal dalam rupiah memakai Kurs Pajak KMK faktur, dihitung dengan BCMath, dan dibulatkan
 * dua desimal sesuai aturan templat DJP.
 *
 * @phpstan-type GoodsLine array{opt: string, name: string, unit: string, price: string, quantity: string, discount: string, tax_base: string, dpp: string, vat: string, rate: string, multiplier: string, stlg_rate: string, stlg: string}
 */
class CoretaxVatOutputDataset
{
    /** Akhiran NITKU kantor pusat: NPWP 16 digit + enam nol. */
    private const HEAD_OFFICE_SUFFIX = '000000';

    /** Pengisi resmi DJP untuk pembeli yang tidak memakai NPWP. */
    private const PLACEHOLDER_TIN = '0000000000000000';

    private const PLACEHOLDER_IDTKU = '000000';

    private const MAX_NUMBERS_IN_MESSAGE = 5;

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records  faktur keluaran (TaxInvoice)
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(CoretaxExportTemplate $template, Collection $records): Collection
    {
        /** @var EloquentCollection<int, TaxInvoice> $invoices */
        $invoices = EloquentCollection::make($records->all());
        $invoices->loadMissing(['branch', 'source']);
        $invoices->loadMorph('source', [
            CustomerInvoice::class => ['customer', 'items.product', 'items.unit'],
            PosOrder::class => ['customer', 'items.product', 'items.unit'],
        ]);

        $this->assertComplete($invoices);

        $taxLines = $this->taxLines($invoices);
        $config = $template->mapping_config;

        return $invoices->toBase()->map(fn (TaxInvoice $invoice): array => $this->row(
            $invoice,
            $taxLines->get($invoice->source_type . ':' . $invoice->source_id, new Collection),
            $config,
        ))->values();
    }

    /**
     * @param  Collection<int, TaxDocumentLine>  $taxLines
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function row(TaxInvoice $invoice, Collection $taxLines, array $config): array
    {
        $goods = $this->goods($invoice, $taxLines, $config);
        $npwp = (string) $invoice->counterparty_npwp_16;
        $hasNpwp = $npwp !== '';

        return [
            'tax_date' => $invoice->tax_date,
            'transaction_code' => $this->transactionCode($invoice, $goods, $config),
            'reference' => $this->reference($invoice),
            'seller_idtku' => $invoice->branch->nitku_22 ?: $invoice->branch->npwp_16 . self::HEAD_OFFICE_SUFFIX,
            'buyer_tin' => $hasNpwp ? $npwp : self::PLACEHOLDER_TIN,
            'buyer_document' => $hasNpwp ? 'TIN' : 'National ID',
            'buyer_document_number' => $hasNpwp ? null : $invoice->counterparty_nik,
            'buyer_name' => Str::squish($invoice->counterparty_name),
            'buyer_address' => Str::squish((string) $invoice->counterparty_address),
            'buyer_email' => $this->source($invoice)?->customer?->email,
            'buyer_idtku' => $hasNpwp
                ? ($invoice->counterparty_nitku_22 ?: $npwp . self::HEAD_OFFICE_SUFFIX)
                : self::PLACEHOLDER_IDTKU,
            'goods' => $goods,
        ];
    }

    /**
     * Rincian per barang bila jumlahnya sama dengan nilai faktur. Selain itu (DPP/PPN ditimpa manual,
     * satu dokumen dipecah menjadi beberapa faktur, atau rincian tidak tertaut ke barang) faktur ditulis
     * satu baris senilai faktur agar pajak yang dilaporkan tidak pernah berbeda dari catatan ERP.
     *
     * @param  Collection<int, TaxDocumentLine>  $taxLines
     * @param  array<string, mixed>  $config
     * @return list<array<string, string>>
     */
    private function goods(TaxInvoice $invoice, Collection $taxLines, array $config): array
    {
        $lines = $this->itemLines($invoice, $taxLines, $config);

        if ($lines === [] || ! $this->matchesInvoice($invoice, $lines)) {
            $lines = [$this->summaryLine($invoice, $taxLines, $config)];
        }

        return array_map(fn (array $line): array => $this->goodService($invoice, $line, $config), $lines);
    }

    /**
     * @param  Collection<int, TaxDocumentLine>  $taxLines
     * @param  array<string, mixed>  $config
     * @return list<GoodsLine>
     */
    private function itemLines(TaxInvoice $invoice, Collection $taxLines, array $config): array
    {
        $items = $this->items($invoice)->keyBy('id');
        $luxuryLines = $taxLines->where('tax_type', 'ppnbm')->keyBy('taxable_item_id');
        $exchangeRate = (string) $invoice->tax_exchange_rate;
        $lines = [];

        foreach ($taxLines->where('tax_type', 'ppn_output') as $taxLine) {
            $item = $items->get($taxLine->taxable_item_id);

            if ($item === null) {
                return [];
            }

            $base = $this->netBase($invoice, $taxLine);
            // Harga pada aturan inklusif memuat PPN, sedangkan DJP meminta harga sebelum PPN.
            $charged = $taxLine->taxRule->is_inclusive ? bcadd($base, (string) $taxLine->tax_amount, 2) : $base;
            $scale = bccomp($charged, '0', 2) === 1
                ? bcmul(bcdiv($base, $charged, 12), $exchangeRate, 12)
                : $exchangeRate;
            $gross = BcMath::round(bcmul((string) $item->quantity, (string) $item->unit_price, 4), 2);
            $discount = bcsub($gross, $charged, 2);
            $luxuryLine = $luxuryLines->get($taxLine->taxable_item_id);

            $lines[] = [
                'opt' => $this->goodsOrService($item->product),
                'name' => $this->itemName($item),
                'unit' => $this->unitCode($item->unit, $config),
                'price' => bcmul((string) $item->unit_price, $scale, 8),
                'quantity' => (string) $item->quantity,
                'discount' => bccomp($discount, '0', 2) === 1 ? bcmul($discount, $scale, 8) : '0',
                'tax_base' => $this->toIdr($base, $exchangeRate),
                'dpp' => $this->toIdr((string) $taxLine->dpp_amount, $exchangeRate),
                'vat' => $this->toIdr((string) $taxLine->tax_amount, $exchangeRate),
                'rate' => (string) $taxLine->rate_percent_snapshot,
                'multiplier' => (string) $taxLine->dpp_multiplier_snapshot,
                'stlg_rate' => (string) ($luxuryLine->rate_percent_snapshot ?? '0'),
                'stlg' => $this->toIdr((string) ($luxuryLine->tax_amount ?? '0'), $exchangeRate),
            ];
        }

        return $lines;
    }

    /**
     * Satu baris senilai faktur. Nama tetap nama barang/jasa sebenarnya dari dokumen sumber, dan tarif
     * dihitung dari PPN dan DPP faktur itu sendiri.
     *
     * @param  Collection<int, TaxDocumentLine>  $taxLines
     * @param  array<string, mixed>  $config
     * @return GoodsLine
     */
    private function summaryLine(TaxInvoice $invoice, Collection $taxLines, array $config): array
    {
        $items = $this->items($invoice);
        $hasGoods = $items->contains(fn (CustomerInvoiceItem|PosOrderItem $item): bool => $this->goodsOrService($item->product) === 'A');
        $names = $items->map(fn (CustomerInvoiceItem|PosOrderItem $item): string => $this->itemName($item))->filter()->unique();

        $dpp = (string) $invoice->dpp_idr;
        $multiplier = $this->sourceMultiplier($invoice, $taxLines);
        // DPP faktur berupa DPP nilai lain bila aturannya ber-pengali; TaxBase meminta harga jual.
        $taxBase = BcMath::round(bcdiv($dpp, $multiplier, 8), 2);

        return [
            'opt' => $hasGoods ? 'A' : 'B',
            'name' => Str::limit($names->implode(', '), 255, ''),
            'unit' => (string) $config['default_unit_code'],
            'price' => $taxBase,
            'quantity' => '1',
            'discount' => '0',
            'tax_base' => $taxBase,
            'dpp' => $dpp,
            'vat' => (string) $invoice->ppn_idr,
            'rate' => $this->percentOf((string) $invoice->ppn_idr, $dpp),
            'multiplier' => $multiplier,
            'stlg_rate' => $this->percentOf((string) $invoice->ppnbm_idr, $taxBase),
            'stlg' => (string) $invoice->ppnbm_idr,
        ];
    }

    /**
     * Selisih di bawah satu rupiah dianggap pembulatan (mis. konversi kurs atau PPN yang dibulatkan manual).
     *
     * @param  list<GoodsLine>  $lines
     */
    private function matchesInvoice(TaxInvoice $invoice, array $lines): bool
    {
        $totals = [
            'dpp' => (string) $invoice->dpp_idr,
            'vat' => (string) $invoice->ppn_idr,
            'stlg' => (string) $invoice->ppnbm_idr,
        ];

        foreach ($totals as $key => $difference) {
            foreach ($lines as $line) {
                $difference = bcsub($difference, $line[$key], 2);
            }

            if (bccomp(ltrim($difference, '-'), '1', 2) >= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  GoodsLine  $line
     * @param  array<string, mixed>  $config
     * @return array<string, string>
     */
    private function goodService(TaxInvoice $invoice, array $line, array $config): array
    {
        [$otherTaxBase, $vatRate] = $this->vatBasis($invoice, $line, (array) ($config['vat_rate_conversion'] ?? []));

        return [
            'opt' => $line['opt'],
            'name' => $line['name'],
            'unit' => $line['unit'],
            'price' => $this->decimal($line['price']),
            'quantity' => $this->decimal($line['quantity']),
            'discount' => $this->decimal($line['discount']),
            'tax_base' => $this->decimal($line['tax_base']),
            'other_tax_base' => $this->decimal($otherTaxBase),
            'vat_rate' => $this->decimal($vatRate),
            'vat' => $this->decimal($line['vat']),
            'stlg_rate' => $this->decimal($line['stlg_rate']),
            'stlg' => $this->decimal($line['stlg']),
        ];
    }

    /**
     * DPP nilai lain dan tarif yang ditulis di faktur, selalu sejalan dengan PPN yang sudah dicatat:
     * - aturan ber-pengali: DPP nilai lain = harga jual x pengali, tarif sesuai aturan;
     * - aturan 11% tanpa pengali: tarif 12% x DPP nilai lain 11/12 (`vat_rate_conversion`);
     * - selain itu DPP nilai lain sama dengan DPP.
     *
     * @param  GoodsLine  $line
     * @param  array<string, mixed>  $conversion
     * @return array{0: string, 1: string} [DPP nilai lain, tarif PPN]
     */
    private function vatBasis(TaxInvoice $invoice, array $line, array $conversion): array
    {
        if (bccomp($line['multiplier'], '1', 8) !== 0) {
            return [bcmul($line['tax_base'], $line['multiplier'], 10), $line['rate']];
        }

        if ($conversion !== []
            && bccomp($line['rate'], (string) $conversion['from_rate'], 4) === 0
            && $invoice->tax_date->toDateString() >= (string) $conversion['effective_from']) {
            $scaled = bcmul($line['tax_base'], (string) $conversion['dpp_numerator'], 4);

            return [bcdiv($scaled, (string) $conversion['dpp_denominator'], 8), (string) $conversion['vat_rate']];
        }

        return [$line['tax_base'], $line['rate']];
    }

    /**
     * Kode yang diisi pengguna dipakai apa adanya; kode lama tiga digit (`010` = kode 01 + status 0)
     * diambil dua digit pertamanya. Bila kosong, kode mengikuti dasar pengenaan pajaknya.
     *
     * @param  list<array<string, string>>  $goods
     * @param  array<string, mixed>  $config
     */
    private function transactionCode(TaxInvoice $invoice, array $goods, array $config): string
    {
        $code = trim((string) $invoice->transaction_code);

        if ($code !== '') {
            return preg_match('/\A\d{3}\z/', $code) === 1 ? substr($code, 0, 2) : $code;
        }

        $usesOtherTaxBase = collect($goods)->contains(
            fn (array $line): bool => $line['other_tax_base'] !== $line['tax_base'],
        );

        return (string) $config['default_transaction_codes'][$usesOtherTaxBase ? 'other_tax_base' : 'full_tax_base'];
    }

    /**
     * Rincian PPN dan PPnBM dokumen sumber, dikelompokkan dengan kunci `source_type:source_id`.
     *
     * @param  EloquentCollection<int, TaxInvoice>  $invoices
     * @return Collection<string, Collection<int, TaxDocumentLine>>
     */
    private function taxLines(EloquentCollection $invoices): Collection
    {
        /** @var Collection<int, TaxDocumentLine> $lines */
        $lines = new Collection;

        foreach ($invoices->toBase()->groupBy('source_type') as $sourceType => $group) {
            $lines = $lines->concat(
                TaxDocumentLine::query()
                    ->with('taxRule')
                    ->where('taxable_type', $sourceType)
                    ->whereIn('taxable_id', $group->pluck('source_id')->unique()->all())
                    ->where('is_withholding', false)
                    ->whereIn('tax_type', ['ppn_output', 'ppnbm'])
                    ->orderBy('id')
                    ->get(),
            );
        }

        return $lines->groupBy(fn (TaxDocumentLine $line): string => $line->taxable_type . ':' . $line->taxable_id);
    }

    /**
     * Harga jual bersih sebelum PPN. Rincian POS menyimpan `line_total` (termasuk PPN) sebagai
     * `base_amount`, sedangkan rincian faktur penjualan sudah menyimpan nilai bersih.
     */
    private function netBase(TaxInvoice $invoice, TaxDocumentLine $taxLine): string
    {
        return $this->source($invoice) instanceof PosOrder
            ? bcsub((string) $taxLine->base_amount, (string) $taxLine->tax_amount, 2)
            : (string) $taxLine->base_amount;
    }

    /**
     * Perbandingan DPP tercatat terhadap harga jual pada dokumen sumber (1 bila tanpa DPP nilai lain).
     *
     * @param  Collection<int, TaxDocumentLine>  $taxLines
     */
    private function sourceMultiplier(TaxInvoice $invoice, Collection $taxLines): string
    {
        $base = '0';
        $dpp = '0';

        foreach ($taxLines->where('tax_type', 'ppn_output') as $taxLine) {
            $base = bcadd($base, $this->netBase($invoice, $taxLine), 2);
            $dpp = bcadd($dpp, (string) $taxLine->dpp_amount, 2);
        }

        return bccomp($base, '0', 2) === 1 && bccomp($dpp, '0', 2) === 1 ? bcdiv($dpp, $base, 8) : '1';
    }

    /**
     * @param  EloquentCollection<int, TaxInvoice>  $invoices
     *
     * @throws ApiErrorException 422 bila NPWP cabang, identitas pembeli, atau rincian barang belum ada
     */
    private function assertComplete(EloquentCollection $invoices): void
    {
        foreach ($invoices as $invoice) {
            if (blank($invoice->branch->npwp_16)) {
                throw $this->incomplete('coretax_export.vat_output_branch_npwp_missing', ['branch' => $invoice->branch->name]);
            }
        }

        $checks = [
            'coretax_export.vat_output_buyer_identity_missing' => fn (TaxInvoice $invoice): bool => blank($invoice->counterparty_npwp_16) && blank($invoice->counterparty_nik),
            'coretax_export.vat_output_goods_missing' => fn (TaxInvoice $invoice): bool => $this->items($invoice)->isEmpty(),
        ];

        foreach ($checks as $message => $isIncomplete) {
            $numbers = $invoices->toBase()->filter($isIncomplete)->pluck('tax_invoice_number');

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
        return ApiErrorException::translated(422, 'coretax_export.vat_output_incomplete', $translationKey, $replace);
    }

    private function source(TaxInvoice $invoice): CustomerInvoice|PosOrder|null
    {
        $source = $invoice->getRelationValue('source');

        return $source instanceof CustomerInvoice || $source instanceof PosOrder ? $source : null;
    }

    /**
     * @return Collection<int, CustomerInvoiceItem|PosOrderItem>
     */
    private function items(TaxInvoice $invoice): Collection
    {
        return new Collection($this->source($invoice)?->items->all() ?? []);
    }

    /**
     * Nomor dokumen penjualan, agar faktur bernomor DJP mudah dicocokkan kembali ke ERP.
     */
    private function reference(TaxInvoice $invoice): string
    {
        $source = $this->source($invoice);
        $number = $source instanceof PosOrder ? $source->order_number : $source?->invoice_number;

        return (string) ($number ?? $invoice->tax_invoice_number);
    }

    private function itemName(CustomerInvoiceItem|PosOrderItem $item): string
    {
        return Str::squish((string) ($item->product->name ?? $item->getAttribute('description')));
    }

    /**
     * A = barang, B = jasa. Baris tanpa produk (mis. jasa atau biaya yang diketik bebas) bukan barang stok.
     */
    private function goodsOrService(?Product $product): string
    {
        return $product?->isStockable() ? 'A' : 'B';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function unitCode(?Unit $unit, array $config): string
    {
        foreach ([$unit?->name, $unit?->symbol] as $label) {
            $code = $config['unit_codes'][mb_strtolower(trim((string) $label))] ?? null;

            if ($code !== null) {
                return (string) $code;
            }
        }

        return (string) $config['default_unit_code'];
    }

    private function toIdr(string $amount, string $exchangeRate): string
    {
        return BcMath::round(bcmul($amount, $exchangeRate, 8), 2);
    }

    private function percentOf(string $amount, string $base): string
    {
        return bccomp($base, '0', 2) === 1 ? BcMath::round(bcdiv(bcmul($amount, '100', 4), $base, 6), 2) : '0';
    }

    /**
     * Paling banyak dua desimal, tanpa nol di belakang (mis. `2900000`, `9166666.67`) seperti contoh DJP.
     */
    private function decimal(string $value): string
    {
        return rtrim(rtrim(BcMath::round($value, 2), '0'), '.');
    }
}

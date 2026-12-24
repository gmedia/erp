<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\DTOs\Pdf\BusinessDocument;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Models\Supplier;
use App\Support\Accounting\BcMath;
use App\Support\LocaleJsonTranslator;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Memetakan empat dokumen bisnis ke satu bentuk siap cetak {@see BusinessDocument} dalam bahasa request aktif.
 *
 * @phpstan-import-type PdfField from BusinessDocument
 * @phpstan-import-type PdfLine from BusinessDocument
 */
final class BusinessDocumentMapper
{
    private const MONEY_SCALE = 2;

    private const PRECISE_SCALE = 8;

    public function __construct(private readonly DocumentValueFormatter $format) {}

    public function map(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document): BusinessDocument
    {
        $document->loadMissing(['items.product', 'items.unit']);

        if ($document instanceof CustomerInvoice) {
            $document->loadMissing('items.salesOrderItem');
        }

        return match (true) {
            $document instanceof SalesQuotation => $this->build(
                document: $document,
                type: 'sales_quotation',
                number: $document->quotation_number,
                dates: [
                    'date' => $document->quotation_date,
                    'valid_until' => $document->valid_until,
                ],
                party: $document->customer,
            ),
            $document instanceof SalesOrder => $this->build(
                document: $document,
                type: 'sales_order',
                number: $document->order_number,
                dates: [
                    'date' => $document->order_date,
                    'expected_delivery' => $document->expected_delivery_date,
                ],
                party: $document->customer,
            ),
            $document instanceof CustomerInvoice => $this->build(
                document: $document,
                type: 'customer_invoice',
                number: $document->invoice_number,
                dates: [
                    'date' => $document->invoice_date,
                    'due_date' => $document->due_date,
                ],
                party: $document->customer,
            ),
            $document instanceof PurchaseOrder => $this->build(
                document: $document,
                type: 'purchase_order',
                number: $document->po_number,
                dates: [
                    'date' => $document->order_date,
                    'expected_delivery' => $document->expected_delivery_date,
                ],
                party: $document->supplier,
                shipTo: $document->shipping_address,
            ),
        };
    }

    /**
     * @param  array<string, CarbonInterface|null>  $dates  kunci label `document_pdf.label.*` => tanggal
     */
    private function build(
        SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document,
        string $type,
        ?string $number,
        array $dates,
        Customer|Supplier|null $party,
        ?string $shipTo = null,
    ): BusinessDocument {
        $number = $this->text($number) ?? '-';
        $status = $this->statusLabel((string) $document->status);
        $currency = (string) $document->currency;

        $details = [
            $this->field('number', $number),
            ...array_map(
                fn (string $label): array => $this->field($label, $this->format->date($dates[$label])),
                array_keys($dates),
            ),
            $this->field('status', $status),
            $this->field('currency', $currency),
        ];

        $taxIncluded = $this->taxIncludedInPrices($document);
        $taxAdded = bcsub((string) $document->tax_amount, $taxIncluded, self::MONEY_SCALE);

        return new BusinessDocument(
            title: $this->label("title.{$type}"),
            number: $number,
            status: $status,
            details: $details,
            partyLabel: $this->label("party.{$type}"),
            partyName: $this->text($party?->name) ?? '-',
            partyAddress: $this->text($party?->address) ?? $this->text($party?->tax_address),
            partyTaxId: $this->text($party?->npwp_16),
            shipTo: $this->text($shipTo),
            lines: array_values($document->items->map(fn ($item): array => $this->line($item))->all()),
            totals: [
                ['label' => $this->label('total.subtotal'), 'value' => $this->format->money($document->subtotal)],
                ['label' => $this->label('total.discount'), 'value' => $this->format->money($document->discount_amount)],
                ['label' => $this->label('total.tax'), 'value' => $this->format->money($taxAdded)],
            ],
            grandTotal: trim($currency . ' ' . $this->format->money($document->grand_total)),
            taxIncluded: bccomp($taxIncluded, '0', self::MONEY_SCALE) > 0 ? $this->format->money($taxIncluded) : null,
            paymentTerms: $this->text($document->payment_terms),
            notes: $this->text($document->notes),
        );
    }

    /**
     * @return PdfLine
     */
    private function line(SalesQuotationItem|SalesOrderItem|CustomerInvoiceItem|PurchaseOrderItem $item): array
    {
        $texts = array_values(array_unique(array_filter([
            $this->text($item->product?->name),
            $item instanceof PurchaseOrderItem ? null : $this->text($item->description),
        ])));
        $notes = $item instanceof PurchaseOrderItem || $item instanceof CustomerInvoiceItem ? $this->text($item->notes) : null;
        $detail = implode("\n", array_filter([...array_slice($texts, 1), $notes]));

        $tax = $this->format->percent($item->tax_percent);

        return [
            'description' => $texts[0] ?? '-',
            'detail' => $detail === '' ? null : $detail,
            'quantity' => $this->format->quantity($item->quantity),
            'unit' => $this->text($item->unit?->symbol) ?? $this->text($item->unit?->name) ?? '-',
            'unit_price' => $this->format->money($item->unit_price),
            'discount' => $this->format->percent($item->discount_percent),
            'tax' => $tax !== '-' && $this->priceIncludesTax($item) ? $tax . ' ' . $this->label('tax_inclusive_mark') : $tax,
            'line_total' => $this->format->money($item->line_total),
        ];
    }

    /**
     * Pajak yang sudah termasuk di harga baris penawaran/pesanan. Subtotal dokumen itu memakai harga kotor, jadi pajak
     * ini tidak boleh ditampilkan sebagai penambah: subtotal - diskon + pajak harus tetap sama dengan total akhir.
     * Subtotal faktur dan pesanan pembelian sudah bersih dari pajak, sehingga tidak perlu dipisah.
     */
    private function taxIncludedInPrices(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document): string
    {
        $included = '0.00';

        if ($document instanceof SalesQuotation || $document instanceof SalesOrder) {
            foreach ($document->items as $item) {
                if ($item->is_tax_inclusive) {
                    $included = bcadd($included, (string) $item->tax_amount, self::MONEY_SCALE);
                }
            }
        }

        return $included;
    }

    /**
     * Baris faktur tidak menyimpan tanda harga termasuk pajak, jadi tandanya dibaca dari baris pesanan asalnya. Draf yang
     * diubah dihitung ulang dengan pajak di luar harga; total barisnya lalu tidak lagi sama dengan harga setelah diskon.
     */
    private function priceIncludesTax(SalesQuotationItem|SalesOrderItem|CustomerInvoiceItem|PurchaseOrderItem $item): bool
    {
        if ($item instanceof SalesQuotationItem || $item instanceof SalesOrderItem) {
            return (bool) $item->is_tax_inclusive;
        }

        return $item instanceof CustomerInvoiceItem
            && (bool) $item->salesOrderItem?->is_tax_inclusive
            && bccomp((string) $item->line_total, $this->netAmount($item), self::MONEY_SCALE) === 0;
    }

    private function netAmount(CustomerInvoiceItem $item): string
    {
        $gross = bcmul((string) $item->quantity, (string) $item->unit_price, self::PRECISE_SCALE);
        $payablePercent = bcsub('100', (string) $item->discount_percent, self::PRECISE_SCALE);

        return BcMath::round(
            bcdiv(bcmul($gross, $payablePercent, self::PRECISE_SCALE), '100', self::PRECISE_SCALE),
            self::MONEY_SCALE,
        );
    }

    /**
     * @return PdfField
     */
    private function field(string $label, string $value): array
    {
        return ['label' => $this->label("label.{$label}"), 'value' => $value];
    }

    private function label(string $key): string
    {
        return LocaleJsonTranslator::get("document_pdf.{$key}");
    }

    private function statusLabel(string $status): string
    {
        $key = "status.{$status}";
        $label = LocaleJsonTranslator::get($key);

        return $label === $key ? Str::headline($status) : $label;
    }

    private function text(?string $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\DTOs\Pdf\TabularDocument;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Services\Pdf\Concerns\BuildsDocumentText;

/**
 * Memetakan surat jalan dan penerimaan piutang ke {@see TabularDocument} dalam bahasa request aktif (#2050).
 *
 * @phpstan-import-type PdfColumn from TabularDocument
 * @phpstan-import-type PdfCell from TabularDocument
 */
final class TabularDocumentMapper
{
    use BuildsDocumentText;

    public function __construct(private readonly DocumentValueFormatter $format) {}

    public function map(DeliveryOrder|ArReceipt $document): TabularDocument
    {
        return $document instanceof DeliveryOrder ? $this->deliveryOrder($document) : $this->arReceipt($document);
    }

    /**
     * Surat jalan ikut barang ke tangan pelanggan dan sopir, jadi hanya kuantitas yang dicetak: biaya satuan dan HPP di
     * baris surat jalan tidak pernah dibaca di sini.
     */
    private function deliveryOrder(DeliveryOrder $delivery): TabularDocument
    {
        $delivery->loadMissing(['customer', 'salesOrder', 'warehouse', 'items.product', 'items.unit']);
        $number = $this->text($delivery->delivery_number) ?? '-';

        $optional = array_filter([
            'sales_order' => $this->text($delivery->salesOrder?->order_number),
            'warehouse' => $this->text($delivery->warehouse->name),
            'driver' => $this->text($delivery->driver_name),
            'vehicle_number' => $this->text($delivery->vehicle_number),
            'tracking_number' => $this->text($delivery->tracking_number),
        ]);

        return new TabularDocument(
            title: $this->label('title.delivery_order'),
            number: $number,
            details: [
                $this->field('number', $number),
                $this->field('date', $this->format->date($delivery->delivery_date)),
                $this->field('status', $this->statusLabel($delivery->status)),
                ...array_map($this->field(...), array_keys($optional), array_values($optional)),
            ],
            partyLabel: $this->label('party.delivery_order'),
            partyName: $this->text($delivery->customer->name) ?? '-',
            partyAddress: $this->text($delivery->customer->address) ?? $this->text($delivery->customer->tax_address),
            partyTaxId: null,
            shipTo: $this->text($delivery->shipping_address),
            columns: [
                $this->column('description', 53),
                $this->column('quantity_ordered', 14, numeric: true),
                $this->column('quantity_delivered', 14, numeric: true),
                $this->column('unit', 14),
            ],
            rows: array_values($delivery->items->map(fn (DeliveryOrderItem $item): array => [
                $this->cell($this->text($item->product?->name) ?? '-', $this->text($item->notes)),
                $this->cell($this->format->quantity($item->quantity_ordered)),
                $this->cell($this->format->quantity($item->quantity_delivered)),
                $this->cell($this->text($item->unit?->symbol) ?? $this->text($item->unit?->name) ?? '-'),
            ])->all()),
            emptyText: $this->label('empty_items'),
            totals: [],
            grandTotal: null,
            notes: $this->text($delivery->notes),
            signatures: [$this->label('label.prepared_by'), $this->label('label.delivered_by'), $this->label('label.received_by')],
            signerIndex: 0,
        );
    }

    /**
     * Rekening kas/bank penerima adalah akun buku besar internal, jadi tidak dicetak; pelanggan cukup melihat metodenya.
     */
    private function arReceipt(ArReceipt $receipt): TabularDocument
    {
        $receipt->loadMissing(['customer', 'allocations.customerInvoice']);
        $number = $this->text($receipt->receipt_number) ?? '-';
        $reference = $this->text($receipt->reference);

        return new TabularDocument(
            title: $this->label('title.ar_receipt'),
            number: $number,
            details: [
                $this->field('number', $number),
                $this->field('date', $this->format->date($receipt->receipt_date)),
                $this->field('payment_method', $this->optionLabel(
                    "form_fields.ar_receipts.method_{$receipt->payment_method}",
                    $receipt->payment_method,
                )),
                ...($reference !== null ? [$this->field('reference', $reference)] : []),
                $this->field('status', $this->statusLabel($receipt->status)),
                $this->field('currency', $receipt->currency),
            ],
            partyLabel: $this->label('party.ar_receipt'),
            partyName: $this->text($receipt->customer->name) ?? '-',
            partyAddress: $this->text($receipt->customer->address) ?? $this->text($receipt->customer->tax_address),
            partyTaxId: $this->text($receipt->customer->npwp_16),
            shipTo: null,
            columns: [
                $this->column('invoice', 27),
                $this->column('invoice_date', 14),
                $this->column('allocated', 20, numeric: true),
                $this->column('discount', 16, numeric: true),
                $this->column('withholding', 18, numeric: true),
            ],
            rows: array_values($receipt->allocations->map(fn (ArReceiptAllocation $allocation): array => [
                $this->cell($this->text($allocation->customerInvoice->invoice_number) ?? '-'),
                $this->cell($this->format->date($allocation->customerInvoice->invoice_date)),
                $this->cell($this->format->money($allocation->allocated_amount)),
                $this->cell($this->format->money($allocation->discount_given)),
                $this->cell($this->format->money($allocation->withholding_amount)),
            ])->all()),
            emptyText: $this->label('empty_allocations'),
            totals: [
                ['label' => $this->label('total.allocated'), 'value' => $this->format->money($receipt->total_allocated)],
                ['label' => $this->label('total.unallocated'), 'value' => $this->format->money($receipt->total_unallocated)],
            ],
            grandTotal: [
                'label' => $this->label('total.received'),
                'value' => trim($receipt->currency . ' ' . $this->format->money($receipt->total_amount)),
            ],
            notes: $this->text($receipt->notes),
            signatures: [$this->label('label.paid_by'), $this->label('label.received_by')],
            signerIndex: 1,
        );
    }

    /**
     * @return PdfColumn
     */
    private function column(string $label, int $width, bool $numeric = false): array
    {
        return ['label' => $this->label("column.{$label}"), 'width' => $width, 'numeric' => $numeric];
    }

    /**
     * @return PdfCell
     */
    private function cell(string $text, ?string $detail = null): array
    {
        return ['text' => $text, 'detail' => $detail];
    }
}

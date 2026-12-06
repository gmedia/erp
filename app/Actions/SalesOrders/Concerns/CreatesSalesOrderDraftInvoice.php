<?php

namespace App\Actions\SalesOrders\Concerns;

use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\SalesOrder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Helper pembuatan faktur draft dari SO, dipakai bersama penagihan milestone dan jasa non-stok.
 *
 * Mengisi nomor `INV-YYYY-NNNNNN`, tahun fiskal yang memuat tanggal faktur (wajib), dan jatuh tempo 30 hari.
 */
trait CreatesSalesOrderDraftInvoice
{
    /**
     * @param  array<string, mixed>  $overrides  Kolom tambahan (mis. FK milestone / sales_order_id, total, catatan).
     *
     * @throws ValidationException 422 bila tidak ada tahun fiskal untuk tanggal faktur
     */
    protected function createSalesOrderDraftInvoice(SalesOrder $order, Carbon $invoiceDate, array $overrides, ?int $createdBy): CustomerInvoice
    {
        $fiscalYear = FiscalYear::query()
            ->whereDate('start_date', '<=', $invoiceDate->toDateString())
            ->whereDate('end_date', '>=', $invoiceDate->toDateString())
            ->first();

        if ($fiscalYear === null) {
            throw ValidationException::withMessages([
                'fiscal_year' => [__('sales_orders.fiscal_year_missing')],
            ]);
        }

        return CustomerInvoice::query()->create([
            'invoice_number' => $this->nextSalesOrderInvoiceNumber($invoiceDate),
            'customer_id' => $order->customer_id,
            'branch_id' => $order->branch_id,
            'department_id' => $order->department_id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $invoiceDate->copy()->addDays(30)->toDateString(),
            'payment_terms' => $order->payment_terms,
            'currency' => 'IDR',
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'status' => 'draft',
            'created_by' => $createdBy,
            ...$overrides,
        ]);
    }

    /**
     * Nomor faktur `INV-YYYY-NNNNNN` berurutan, selaras dengan penomoran faktur standalone.
     */
    protected function nextSalesOrderInvoiceNumber(Carbon $invoiceDate): string
    {
        $yearPrefix = 'INV-' . $invoiceDate->format('Y') . '-';

        $lastSequence = CustomerInvoice::query()
            ->where('invoice_number', 'like', $yearPrefix . '%')
            ->pluck('invoice_number')
            ->map(fn ($value): int => (int) substr((string) $value, strlen($yearPrefix)))
            ->max() ?? 0;

        return $yearPrefix . str_pad((string) ($lastSequence + 1), 6, '0', STR_PAD_LEFT);
    }
}

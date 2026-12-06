<?php

namespace App\Actions\SalesReturns;

use App\Actions\AccountingPosting\PostSalesReturnCogsJournalAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\Tax\CreateNotaReturAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Exceptions\ApiErrorException;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrderItem;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\TaxInvoice;
use App\Services\StockPostingService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Konfirmasi retur penjualan `draft -> confirmed` (T1B-PR8, blueprint §3.3 #4).
 *
 * Satu transaksi, urutan kunci: sales_return -> delivery_order_items (anti over-return) -> stok -> jurnal.
 *
 *   1. Kunci retur dan baris DO asal; ulangi cek batas retur (anti over-return di bawah kunci).
 *   2. Posting stok `sales_return` (masuk) dengan biaya dari HPP DO.
 *   3. Posting jurnal HPP pembalik (Dr Persediaan / Cr HPP, 1999-IBC bila lintas cabang).
 *   4. Buat & tautkan CreditNote `confirmed` (+ baris pajak bila ada tax_group).
 *   5. Bila faktur keluaran asal sudah terbit, buat Nota Retur (NR) yang terikat pada faktur itu.
 */
class ConfirmSalesReturnAction
{
    /** Status faktur pajak keluaran yang sudah aktif dan boleh dijadikan dasar Nota Retur. */
    private const NOTA_RETUR_SOURCE_STATUSES = [
        TaxInvoice::STATUS_READY_TO_EXPORT,
        TaxInvoice::STATUS_EXPORTED,
        TaxInvoice::STATUS_REPORTED,
    ];

    public function __construct(
        private readonly StockPostingService $stockPosting,
        private readonly PostSalesReturnCogsJournalAction $cogsJournal,
        private readonly SalesReturnQuantityGuard $quantityGuard,
        private readonly SyncDocumentTaxLinesAction $syncTaxLines,
        private readonly CreateNotaReturAction $createNotaRetur,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public function execute(SalesReturn $salesReturn, ?int $confirmedBy): SalesReturn
    {
        return TransactionRetrier::run(function () use ($salesReturn, $confirmedBy): SalesReturn {
            /** @var SalesReturn $locked */
            $locked = SalesReturn::query()->whereKey($salesReturn->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== SalesReturn::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'sales_return.not_draft', 'sales_returns.only_draft_confirmable');
            }

            $locked->load('items');
            $this->lockAndRecheckQuantities($locked);

            $locked->forceFill([
                'status' => SalesReturn::STATUS_CONFIRMED,
                'confirmed_by' => $confirmedBy,
                'confirmed_at' => Carbon::now(),
            ])->save();

            $this->stockPosting->postSalesReturn($locked);

            $journal = $this->cogsJournal->execute($locked->refresh());
            $this->recalculateTotals($locked);

            $creditNote = $this->createCreditNote($locked, $confirmedBy);
            $locked->forceFill([
                'credit_note_id' => $creditNote->id,
                'cogs_journal_entry_id' => $journal?->id,
            ])->save();

            $this->linkNotaReturIfIssued($locked, $creditNote);

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * Kunci baris DO asal lalu cek ulang batas retur. Retur ini sendiri dikecualikan dari hitungan.
     */
    private function lockAndRecheckQuantities(SalesReturn $salesReturn): void
    {
        foreach ($salesReturn->items as $item) {
            /** @var SalesReturnItem $item */
            $doItem = DeliveryOrderItem::query()
                ->whereKey($item->delivery_order_item_id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->quantityGuard->assertWithinReturnable($doItem, (string) $item->quantity, excludeReturnId: $salesReturn->id);
        }
    }

    /**
     * Total baris retur: subtotal & pajak dari nilai jual baris; line_total = subtotal + pajak.
     * Retur tanpa harga jual (unit_price 0) tetap bernilai nol di sisi pendapatan.
     */
    private function recalculateTotals(SalesReturn $salesReturn): void
    {
        $subtotal = 0.0;
        $tax = 0.0;

        foreach ($salesReturn->items as $item) {
            /** @var SalesReturnItem $item */
            $lineSubtotal = round((float) $item->quantity * (float) $item->unit_price, 2);
            $item->forceFill([
                'subtotal' => $lineSubtotal,
                'line_total' => $lineSubtotal,
            ])->save();

            $subtotal += $lineSubtotal;
        }

        $salesReturn->forceFill([
            'subtotal' => round($subtotal, 2),
            'tax_amount' => round($tax, 2),
            'grand_total' => round($subtotal + $tax, 2),
        ])->save();
    }

    /**
     * CreditNote `confirmed` untuk retur ini. Nomor dari GenerateDefaultDocumentNumberAction (prefix CN).
     */
    private function createCreditNote(SalesReturn $salesReturn, ?int $confirmedBy): CreditNote
    {
        $creditNote = CreditNote::query()->create([
            'credit_note_number' => $this->numbers->execute('credit_note', 'CN', (int) $salesReturn->branch_id, Carbon::parse($salesReturn->return_date), $salesReturn->company_id),
            'customer_id' => $salesReturn->customer_id,
            'customer_invoice_id' => $salesReturn->customer_invoice_id,
            'sales_return_id' => $salesReturn->id,
            'branch_id' => $salesReturn->branch_id,
            'fiscal_year_id' => $salesReturn->fiscal_year_id,
            'credit_note_date' => $salesReturn->return_date,
            'reason' => 'return',
            'subtotal' => $salesReturn->subtotal,
            'tax_amount' => $salesReturn->tax_amount,
            'grand_total' => $salesReturn->grand_total,
            'status' => 'confirmed',
            'notes' => $salesReturn->notes,
            'created_by' => $confirmedBy,
            'confirmed_by' => $confirmedBy,
            'confirmed_at' => Carbon::now(),
        ]);

        foreach ($salesReturn->items as $item) {
            /** @var SalesReturnItem $item */
            CreditNoteItem::query()->create([
                'credit_note_id' => $creditNote->id,
                'product_id' => $item->product_id,
                'account_id' => $this->revenueAccountIdFor($item),
                'description' => $salesReturn->return_number,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'tax_percent' => 0,
                'line_total' => $item->line_total,
            ]);
        }

        // SyncDocumentTaxLinesAction menulis ulang tax_amount & grand_total CN dari aturan pajak aktif.
        $taxGroupId = $salesReturn->items->first()?->tax_group_id;

        if ($taxGroupId !== null) {
            $this->syncTaxLines->execute($creditNote, (int) $taxGroupId, $salesReturn->return_date->toDateString());
            $salesReturn->forceFill([
                'tax_amount' => $creditNote->refresh()->tax_amount,
                'grand_total' => $creditNote->grand_total,
            ])->save();
        }

        return $creditNote;
    }

    /**
     * Akun pendapatan asal dari baris faktur penjualan yang ditarik kembali (CreditNoteItem.account_id NOT NULL).
     * Tanpa baris faktur asal, dipakai akun pendapatan retur default bila tersedia.
     */
    private function revenueAccountIdFor(SalesReturnItem $item): int
    {
        $accountId = $item->customer_invoice_item_id !== null
            ? CustomerInvoiceItem::query()->whereKey($item->customer_invoice_item_id)->value('account_id')
            : SalesOrderItem::query()->whereKey($item->sales_order_item_id)->value('account_id');

        if ($accountId === null) {
            throw ApiErrorException::translated(422, 'sales_return.revenue_account_missing', 'sales_returns.revenue_account_missing');
        }

        return (int) $accountId;
    }

    /**
     * Nota Retur bila faktur keluaran asal sudah terbit. Tanpa faktur keluaran terbit, dilewati tanpa gagal.
     */
    private function linkNotaReturIfIssued(SalesReturn $salesReturn, CreditNote $creditNote): void
    {
        if ($salesReturn->customer_invoice_id === null) {
            return;
        }

        $originalTax = TaxInvoice::query()
            ->where('source_type', CustomerInvoice::class)
            ->where('source_id', $salesReturn->customer_invoice_id)
            ->where('direction', TaxInvoice::DIRECTION_OUTPUT)
            ->whereIn('status', self::NOTA_RETUR_SOURCE_STATUSES)
            ->orderByDesc('id')
            ->first();

        if ($originalTax === null) {
            return;
        }

        $nota = $this->createNotaRetur->execute($originalTax, $creditNote, [
            'tax_date' => Carbon::parse($salesReturn->return_date)->toDateString(),
            'dpp_idr' => (string) $salesReturn->subtotal,
            'ppn_idr' => (string) $salesReturn->tax_amount,
            'ppnbm_idr' => '0',
            'tax_invoice_number' => $this->numbers->execute('nota_retur', 'NR', (int) $salesReturn->branch_id, Carbon::parse($salesReturn->return_date), $salesReturn->company_id),
        ]);

        $salesReturn->forceFill(['tax_invoice_id' => $nota->id])->save();
    }
}

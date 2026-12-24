<?php

namespace App\Actions\SalesReturns;

use App\Actions\AccountingPosting\PostSalesReturnCogsJournalAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\SalesOrders\RefreshSalesOrderBilledStatusAction;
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
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Services\StockPostingService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * Konfirmasi retur penjualan `draft -> confirmed` (T1B-PR8, blueprint §3.3 #4).
 *
 * Satu transaksi, urutan kunci: sales_order -> sales_return -> delivery_order_items (anti over-return) -> stok -> jurnal.
 *
 *   1. Kunci retur dan baris DO asal; ulangi cek batas retur (anti over-return di bawah kunci).
 *   2. Posting stok `sales_return` (masuk) dengan biaya dari HPP DO.
 *   3. Posting jurnal HPP pembalik (Dr Persediaan / Cr HPP, 1999-IBC bila lintas cabang).
 *   4. Buat & tautkan CreditNote `confirmed` (+ baris pajak bila ada tax_group).
 *   5. Bila faktur keluaran asal sudah terbit, buat Nota Retur (NR) yang terikat pada faktur itu.
 *   6. Hitung ulang status tagih SO, karena barang yang diretur tidak lagi bisa ditagih (#2058).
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
        private readonly RefreshSalesOrderBilledStatusAction $refreshBilledStatus,
    ) {}

    public function execute(SalesReturn $salesReturn, ?int $confirmedBy): SalesReturn
    {
        return $this->refreshBilledStatus->execute($salesReturn->sales_order_id, function () use ($salesReturn, $confirmedBy): SalesReturn {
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
        });
    }

    /**
     * Kunci baris DO asal (urut id ascending agar tidak deadlock), agregasikan qty per baris DO,
     * lalu cek ulang batas retur. Retur ini sendiri dikecualikan dari hitungan.
     *
     * Baris tanpa `delivery_order_item_id` ditolak 422 (bukan 500).
     */
    private function lockAndRecheckQuantities(SalesReturn $salesReturn): void
    {
        $perDoItem = [];

        foreach ($salesReturn->items as $item) {
            /** @var SalesReturnItem $item */
            if ($item->delivery_order_item_id === null) {
                throw ApiErrorException::translated(422, 'sales_return.item_not_in_delivery_order', 'sales_returns.item_not_in_delivery_order');
            }

            $key = (int) $item->delivery_order_item_id;
            $perDoItem[$key] = bcadd($perDoItem[$key] ?? '0', (string) $item->quantity, 2);
        }

        ksort($perDoItem);

        foreach ($perDoItem as $doItemId => $quantity) {
            $doItem = DeliveryOrderItem::query()->whereKey($doItemId)->lockForUpdate()->firstOrFail();

            $this->quantityGuard->assertWithinReturnable($doItem, $quantity, excludeReturnId: $salesReturn->id);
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
     *
     * Urutan penting: pajak CN disinkronkan DULU (tax_document_lines), lalu subtotal bersih, PPN, dan
     * grand total dari baris pajak dibaca kembali dan ditulis ke retur SEBELUM CreateNotaReturAction,
     * sehingga dpp_idr & ppn_idr Nota Retur akurat untuk tax-exclusive maupun tax-inclusive.
     */
    private function createCreditNote(SalesReturn $salesReturn, ?int $confirmedBy): CreditNote
    {
        $creditNote = CreditNote::query()->create([
            'credit_note_number' => $this->numbers->execute(
                documentType: 'credit_note',
                prefix: 'CN',
                branchId: (int) $salesReturn->branch_id,
                date: Carbon::parse($salesReturn->return_date),
                companyId: $salesReturn->company_id,
                existingModel: CreditNote::class,
                numberColumn: 'credit_note_number',
            ),
            'customer_id' => $salesReturn->customer_id,
            'customer_invoice_id' => $salesReturn->customer_invoice_id,
            'sales_return_id' => $salesReturn->id,
            'branch_id' => $salesReturn->branch_id,
            'fiscal_year_id' => $salesReturn->fiscal_year_id,
            'credit_note_date' => $salesReturn->return_date,
            'reason' => 'return',
            'subtotal' => $salesReturn->subtotal,
            'tax_amount' => 0,
            'grand_total' => $salesReturn->subtotal,
            'status' => 'confirmed',
            'notes' => $salesReturn->notes,
            'created_by' => $confirmedBy,
            'confirmed_by' => $confirmedBy,
            'confirmed_at' => Carbon::now(),
        ]);

        // Peta CreditNoteItem.id -> SalesReturnItem.id (TaxDocumentLine.taxable_item_id = id CreditNoteItem).
        $creditNoteItemToReturnItem = [];

        foreach ($salesReturn->items as $item) {
            /** @var SalesReturnItem $item */
            $creditNoteItem = CreditNoteItem::query()->create([
                'credit_note_id' => $creditNote->id,
                'product_id' => $item->product_id,
                'account_id' => $this->revenueAccountIdFor($item),
                'description' => $salesReturn->return_number,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'tax_percent' => $this->taxPercentFor($item),
                'line_total' => $item->subtotal,
            ]);

            $creditNoteItemToReturnItem[(int) $creditNoteItem->id] = (int) $item->id;
        }

        $taxGroupId = $this->taxGroupIdFor($salesReturn);

        if ($taxGroupId !== null) {
            $lines = $this->syncTaxLines->execute($creditNote, $taxGroupId, $salesReturn->return_date->toDateString());
            $this->applyTaxTotals($salesReturn, $creditNote, $lines, $creditNoteItemToReturnItem);
        }

        return $creditNote->refresh();
    }

    /**
     * `tax_percent` aktual baris: dari baris faktur asal bila ada, lalu baris SO. Tidak pernah hardcode 0.
     */
    private function taxPercentFor(SalesReturnItem $item): float
    {
        $percent = $item->customer_invoice_item_id !== null
            ? CustomerInvoiceItem::query()->whereKey($item->customer_invoice_item_id)->value('tax_percent')
            : null;

        $percent ??= $item->sales_order_item_id !== null
            ? SalesOrderItem::query()->whereKey($item->sales_order_item_id)->value('tax_percent')
            : null;

        return (float) ($percent ?? 0);
    }

    /**
     * Tax group retur: baris pertama yang memilikinya (lintas seluruh baris, bukan hanya first()).
     */
    private function taxGroupIdFor(SalesReturn $salesReturn): ?int
    {
        $taxGroupId = $salesReturn->items->first(fn (SalesReturnItem $item): bool => $item->tax_group_id !== null)?->tax_group_id;

        return $taxGroupId !== null ? (int) $taxGroupId : null;
    }

    /**
     * Terapkan hasil pajak CN ke retur & baris: subtotal bersih (base PPN), PPN, dan grand total.
     * Tax-inclusive: `base_amount` PPN = nilai pra-PPN; PPN = `tax_amount` baris. Tax-exclusive: base = nilai baris.
     * Header CreditNote ikut disinkronkan (SyncDocumentTaxLinesAction sudah menulis tax & grand total CN).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $lines
     * @param  array<int, int>  $creditNoteItemToReturnItem  CreditNoteItem.id => SalesReturnItem.id
     */
    private function applyTaxTotals(SalesReturn $salesReturn, CreditNote $creditNote, EloquentCollection $lines, array $creditNoteItemToReturnItem): void
    {
        $netByReturnItem = [];
        $taxByReturnItem = [];

        // Sifat inklusif ada di TaxRule: muat satu kali untuk seluruh baris (hindari N+1).
        $lines->loadMissing('taxRule');

        foreach ($lines->where('is_withholding', false) as $line) {
            /** @var TaxDocumentLine $line */
            $returnItemId = $creditNoteItemToReturnItem[(int) $line->taxable_item_id] ?? null;

            if ($returnItemId === null) {
                continue;
            }

            // Base bersih per item DITETAPKAN SEKALI (bukan dijumlah lintas aturan: PPN+PPnBM akan
            // menggandakan base). Mengikuti SyncDocumentTaxLinesAction: baris inklusif menang bila ada.
            $isInclusive = (bool) $line->taxRule->is_inclusive;

            if ($isInclusive || ! isset($netByReturnItem[$returnItemId])) {
                $netByReturnItem[$returnItemId] = (float) $line->base_amount;
            }

            // Pajak dijumlahkan lintas seluruh aturan non-withholding (PPN + PPnBM, dst.).
            $taxByReturnItem[$returnItemId] = ($taxByReturnItem[$returnItemId] ?? 0.0) + (float) $line->tax_amount;
        }

        $subtotal = 0.0;
        $tax = 0.0;

        foreach ($salesReturn->items as $item) {
            /** @var SalesReturnItem $item */
            $lineNet = $netByReturnItem[$item->id] ?? (float) $item->subtotal;
            $lineTax = $taxByReturnItem[$item->id] ?? 0.0;

            $item->forceFill([
                'subtotal' => round($lineNet, 2),
                'tax_amount' => round($lineTax, 2),
                'line_total' => round($lineNet + $lineTax, 2),
            ])->save();

            $subtotal += $lineNet;
            $tax += $lineTax;
        }

        $salesReturn->forceFill([
            'subtotal' => round($subtotal, 2),
            'tax_amount' => round($tax, 2),
            'grand_total' => round($subtotal + $tax, 2),
        ])->save();

        // Selaraskan header Nota Retur dengan retur: subtotal bersih (pra-PPN) agar
        // credit_notes.subtotal + tax_amount = grand_total dan cocok dengan sales_returns.subtotal.
        $creditNote->forceFill([
            'subtotal' => round($subtotal, 2),
        ])->save();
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

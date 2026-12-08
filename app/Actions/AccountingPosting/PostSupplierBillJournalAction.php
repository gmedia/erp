<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\AccountingPosting\Concerns\PostsTaxDocumentLines;
use App\Actions\Concerns\RoundsLineAmounts;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\TaxDocumentLine;
use App\Support\Accounting\DepartmentPostingRule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostSupplierBillJournalAction
{
    use ConvertsJournalLinesToBaseCurrency, PostsTaxDocumentLines, RoundsLineAmounts;

    public const AP_CONTROL_ACCOUNT_CODE = '21100';

    /** Beban selisih harga bill vs GR (keputusan #357 butir 5). */
    public const PRICE_VARIANCE_ACCOUNT_CODE = '51000';

    /**
     * Tagihan yang sudah dikonfirmasi lalu berubah menjadi overdue/partially_paid/paid
     * tetap harus punya jurnal AP; draft/cancelled/void tidak diposting.
     *
     * @var list<string>
     */
    public const POSTABLE_STATUSES = ['confirmed', 'overdue', 'partially_paid', 'paid'];

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(SupplierBill $supplierBill): ?JournalEntry
    {
        if ($supplierBill->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $supplierBill->journalEntry()->first();

            return $existing;
        }

        if (! in_array($supplierBill->status, self::POSTABLE_STATUSES, true)) {
            return null;
        }

        return DB::transaction(function () use ($supplierBill): JournalEntry {
            $supplierBill->loadMissing('items');

            if ($supplierBill->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Cannot post a supplier bill with no items.',
                ]);
            }

            $entryDate = $supplierBill->bill_date->format('Y-m-d');
            $apAccount = $this->resolveControlAccount->execute(self::AP_CONTROL_ACCOUNT_CODE, $entryDate);
            $memo = "Bill {$supplierBill->bill_number}";

            /** @var EloquentCollection<int, TaxDocumentLine> $taxLines */
            $taxLines = $supplierBill->taxDocumentLines()->get();
            // T2A-PR4 (#1020): dokumen valas dikonversi ke base IDR; IDR -> null (jalur tidak berubah).
            $toBase = $this->baseConverterFor($supplierBill->currency, (string) $supplierBill->exchange_rate, $entryDate);

            // Tanpa baris pajak, baseAmountForItem() = line_total dan PPN kosong: jurnal legacy.
            $debitLines = $this->expenseAndVarianceLines($supplierBill, $taxLines, $entryDate, $memo, $toBase);
            $debitLines = array_merge($debitLines, $this->taxAccountLines(
                $taxLines,
                $this->resolveControlAccount,
                $entryDate,
                'tax_ppn_input_default_account_id',
                $memo,
                asDebit: true,
                onlyCreditable: true,
                toBase: $toBase,
            ));

            // Total kredit AP = jumlah baris debit bersih (debit - credit), tiap baris sudah dibulatkan.
            $apTotal = $this->sumRoundedLineAmounts(array_map(
                static fn (array $line): float => (float) $line['debit'] - (float) $line['credit'],
                $debitLines,
            ));

            return $this->createPostedJournal($this->createJournalEntry, $supplierBill, [
                'entry_date' => $entryDate,
                'reference' => $supplierBill->bill_number,
                'description' => "Supplier Bill {$supplierBill->bill_number}",
                'lines' => array_merge($debitLines, [$this->balanceLine($apAccount->id, $apTotal, false, $memo)]),
            ]);
        });
    }

    /**
     * Baris beban per akun + departemen, baris GR/IR untuk item bill atas GR, dan selisih harga
     * (51000). Beban memakai base_amount + PPN non-creditable (dikapitalisasi ke beban item).
     *
     * Item bill atas GR: akun debit = akun yang benar-benar dikredit jurnal GR asalnya
     * (GR/IR untuk GR baru, 21100 untuk GR lama), supaya utang tidak tercatat ganda.
     * GR/IR dikosongkan sebesar nilai penerimaan untuk qty yang ditagih (harga GR);
     * selisih harga bill vs GR masuk 51000.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     * @return list<array<string, mixed>>
     */
    private function expenseAndVarianceLines(
        SupplierBill $supplierBill,
        EloquentCollection $taxLines,
        string $entryDate,
        string $memo,
        ?callable $toBase,
    ): array {
        $varianceAmount = 0.0;
        $accountTypes = DepartmentPostingRule::accountTypesById($supplierBill->items->pluck('account_id'));
        $groups = [];

        foreach ($supplierBill->items as $item) {
            $baseAmount = $this->baseAmountForItem($taxLines, $item);
            $itemTax = $this->nonCreditableTaxForItem($taxLines, $item);
            // $toBase: konversi base IDR untuk dokumen valas; null = IDR (nilai tidak berubah).
            $itemBase = $toBase !== null ? $toBase($baseAmount) : $baseAmount;
            $itemTaxBase = $toBase !== null ? $toBase($itemTax) : $itemTax;

            $grCreditAccountId = $item->goods_receipt_item_id !== null
                ? $this->grCreditAccountIdFor($item)
                : null;

            if ($grCreditAccountId !== null) {
                $grValue = $this->grValueForBillItem($item, $entryDate);
                // Baris GR/IR bukan akun beban: selalu tanpa departemen.
                $this->addToAccountGroup($groups, $grCreditAccountId, null, $grValue);
                // Selisih dibandingkan pada basis base_amount bersih; PPN non-creditable item GR
                // ikut ke selisih agar tetap dikapitalisasi ke beban.
                $varianceAmount += $itemBase + $itemTaxBase - $grValue;

                continue;
            }

            // Departemen bill hanya diwariskan ke baris beban (#563); akun aset tetap null.
            $accountId = (int) $item->account_id;
            $departmentId = DepartmentPostingRule::resolve(
                $supplierBill->department_id,
                $accountTypes[$accountId] ?? null,
            );

            // T4C-PR3a (#1105): item yang ditandai proyek membawa tag ke baris beban jurnal.
            $this->addToAccountGroup(
                $groups,
                $accountId,
                $departmentId,
                $this->roundLineAmount($itemBase + $itemTaxBase),
                $item->project_id !== null ? (int) $item->project_id : null,
                $item->project_id !== null && $item->project_task_id !== null ? (int) $item->project_task_id : null,
            );
        }

        $lines = $this->groupedAccountLines($groups, asDebit: true, memo: $memo);

        $varianceAmount = $this->roundLineAmount($varianceAmount);

        // Selisih harga: debit (bill lebih tinggi) atau kredit (bill lebih rendah) ke 51000.
        if ($varianceAmount !== 0.0) {
            $varianceAccount = $this->resolveControlAccount->execute(self::PRICE_VARIANCE_ACCOUNT_CODE, $entryDate);
            $lines[] = [
                'account_id' => $varianceAccount->id,
                'debit' => $varianceAmount > 0 ? $varianceAmount : 0,
                'credit' => $varianceAmount < 0 ? -$varianceAmount : 0,
                'memo' => "Selisih harga Bill {$supplierBill->bill_number}",
            ];
        }

        return $lines;
    }

    /**
     * PPN non-creditable satu item (dikapitalisasi ke beban item tersebut).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    private function nonCreditableTaxForItem(EloquentCollection $taxLines, SupplierBillItem $item): float
    {
        $amounts = $taxLines
            ->where('is_withholding', false)
            ->where('is_creditable', false)
            ->filter(fn (TaxDocumentLine $line): bool => $line->taxable_item_type === $item->getMorphClass()
                && (int) $line->taxable_item_id === (int) $item->getKey())
            ->map(fn (TaxDocumentLine $line): float => (float) $line->tax_amount)
            ->all();

        return $this->sumRoundedLineAmounts($amounts);
    }

    /**
     * Nilai penerimaan GR untuk qty bill ini: qty x harga GR. Qty yang sudah ditagih
     * bill lain (yang sudah diposting) untuk item GR yang sama tidak dihitung lagi.
     */
    private function grValueForBillItem(SupplierBillItem $item, string $entryDate): float
    {
        $grItem = GoodsReceiptItem::query()->with('goodsReceipt')->find($item->goods_receipt_item_id);

        if ($grItem === null) {
            return 0.0;
        }

        $alreadyBilled = (float) SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->where('supplier_bill_items.goods_receipt_item_id', $grItem->id)
            ->where('supplier_bill_items.supplier_bill_id', '!=', $item->supplier_bill_id)
            ->whereIn('supplier_bills.status', self::POSTABLE_STATUSES)
            ->sum('supplier_bill_items.quantity');

        $remainingQty = round((float) $grItem->quantity_accepted - $alreadyBilled, 2);
        $qty = (float) $item->quantity;

        if ($qty > $remainingQty) {
            throw ValidationException::withMessages([
                'items' => "Qty bill melebihi sisa qty GR {$grItem->id} (sisa {$remainingQty}).",
            ]);
        }

        $value = round($qty * (float) $grItem->unit_price, 2);
        $goodsReceipt = $grItem->goodsReceipt;

        // Nilai GR valas dikonversi dengan kurs GR-nya sendiri; IDR tidak berubah (baseConverterFor = null).
        $toBase = $this->baseConverterFor($goodsReceipt->currency, (string) $goodsReceipt->exchange_rate, $entryDate);

        return $toBase !== null ? $toBase($value) : $value;
    }

    /**
     * Akun kredit pada jurnal GR terkait yang bukan AP. Null bila bill tanpa GR
     * atau GR belum punya jurnal; bill tanpa GR memakai akun item seperti biasa.
     */
    private function grCreditAccountIdFor(SupplierBillItem $item): ?int
    {
        $grItem = GoodsReceiptItem::query()->find($item->goods_receipt_item_id);

        if ($grItem === null) {
            return null;
        }

        $goodsReceipt = GoodsReceipt::query()->find($grItem->goods_receipt_id);

        if ($goodsReceipt === null || $goodsReceipt->journal_entry_id === null) {
            return null;
        }

        // Jurnal GR hanya punya satu sisi kredit (GR/IR atau AP lama); ambil akun itu apa adanya.
        $creditLine = JournalEntryLine::query()
            ->where('journal_entry_id', $goodsReceipt->journal_entry_id)
            ->where('credit', '>', 0)
            ->first();

        return $creditLine?->account_id;
    }
}

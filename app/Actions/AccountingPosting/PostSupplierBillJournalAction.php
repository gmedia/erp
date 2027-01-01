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
use App\Services\Tax\PurchaseLineTaxCalculator;
use App\Support\Accounting\BcMath;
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

    private const INPUT_VAT_SETTING_KEY = 'tax_ppn_input_default_account_id';

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
        private PurchaseLineTaxCalculator $purchaseLineTax,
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
            $supplierBill->loadMissing('items.taxRule');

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

            // Tanpa baris pajak dan tanpa tax_rule_id, baseAmountForItem() = line_total: jurnal legacy.
            $inlineVatDebits = [];
            $debitLines = $this->expenseAndVarianceLines($supplierBill, $taxLines, $entryDate, $memo, $toBase, $inlineVatDebits);
            $docTaxLines = $this->taxAccountLines(
                $taxLines,
                $this->resolveControlAccount,
                $entryDate,
                self::INPUT_VAT_SETTING_KEY,
                $memo,
                asDebit: true,
                onlyCreditable: true,
                toBase: $toBase,
            );
            $debitLines = array_merge($debitLines, $this->mergeVatDebitLines($docTaxLines, $inlineVatDebits, $memo));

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
     * @param  array<int, float>  $inlineVatDebits
     * @return list<array<string, mixed>>
     */
    private function expenseAndVarianceLines(
        SupplierBill $supplierBill,
        EloquentCollection $taxLines,
        string $entryDate,
        string $memo,
        ?callable $toBase,
        array &$inlineVatDebits,
    ): array {
        $varianceAmount = 0.0;
        $consumedGrQty = [];
        $accountTypes = DepartmentPostingRule::accountTypesById($supplierBill->items->pluck('account_id'));
        $groups = [];

        foreach ($supplierBill->items as $item) {
            [$baseAmount, $itemTax] = $this->resolveItemBaseAndExpenseTax($taxLines, $item, $entryDate, $toBase, $inlineVatDebits);
            // $toBase: konversi base IDR untuk dokumen valas; null = IDR (nilai tidak berubah).
            $itemBase = $toBase !== null ? $toBase($baseAmount) : $baseAmount;
            $itemTaxBase = $toBase !== null ? $toBase($itemTax) : $itemTax;

            $grCreditAccountId = $item->goods_receipt_item_id !== null
                ? $this->grCreditAccountIdFor($item)
                : null;

            if ($grCreditAccountId !== null) {
                $grValue = $this->grValueForBillItem($item, $entryDate, $consumedGrQty);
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
     * Resolusi nilai dasar dan pajak non-creditable per item. Prioritas ke `tax_document_lines`
     * bila sudah tersedia; jika tidak, item dengan `tax_rule_id` memisahkan PPN masukan creditable
     * ke `$inlineVatDebits` dan mengapitalisasi pajak non-creditable/non-VAT ke beban.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     * @param  array<int, float>  $inlineVatDebits
     * @return array{0: float, 1: float}
     */
    private function resolveItemBaseAndExpenseTax(
        EloquentCollection $taxLines,
        SupplierBillItem $item,
        string $entryDate,
        ?callable $toBase,
        array &$inlineVatDebits,
    ): array {
        $hasTaxDocLine = $taxLines->contains(
            static fn (TaxDocumentLine $line): bool => $line->taxable_item_type === $item->getMorphClass()
                && (int) $line->taxable_item_id === (int) $item->getKey(),
        );

        if ($hasTaxDocLine) {
            return [
                $this->baseAmountForItem($taxLines, $item),
                $this->nonCreditableTaxForItem($taxLines, $item),
            ];
        }

        $split = $this->purchaseLineTax->splitBillItem($item);

        if ($split === null) {
            return [$this->baseAmountForItem($taxLines, $item), 0.0];
        }

        $baseAmount = $this->roundLineAmount($split['base_amount']);
        $taxAmount = $this->roundLineAmount($split['tax_amount']);

        if (! $split['is_creditable_input_vat']) {
            return [$baseAmount, $taxAmount];
        }

        if ($taxAmount > 0) {
            $vatAccount = $this->resolveControlAccount->resolveTaxAccount(
                $split['tax_rule']->account_id,
                self::INPUT_VAT_SETTING_KEY,
                $entryDate,
            );
            $vatBase = $toBase !== null ? $this->roundLineAmount($toBase($taxAmount)) : $taxAmount;
            $inlineVatDebits[$vatAccount->id] = ($inlineVatDebits[$vatAccount->id] ?? 0.0) + $vatBase;
        }

        return [$baseAmount, 0.0];
    }

    /**
     * Menggabungkan baris debit PPN masukan dari `tax_document_lines` dan dari snapshot `tax_rule_id`
     * item per akun agar tidak menghasilkan dua baris debit untuk akun PPN yang sama.
     *
     * @param  list<array{account_id: int, debit: float|int, credit: float|int, memo: string}>  $docTaxLines
     * @param  array<int, float>  $inlineVatDebits
     * @return list<array{account_id: int, debit: float|int, credit: float|int, memo: string}>
     */
    private function mergeVatDebitLines(array $docTaxLines, array $inlineVatDebits, string $memo): array
    {
        if ($inlineVatDebits === []) {
            return $docTaxLines;
        }

        $grouped = [];

        foreach ($docTaxLines as $line) {
            $accountId = (int) $line['account_id'];
            $grouped[$accountId] = ($grouped[$accountId] ?? 0.0) + (float) $line['debit'];
        }

        foreach ($inlineVatDebits as $accountId => $amount) {
            $grouped[$accountId] = ($grouped[$accountId] ?? 0.0) + $amount;
        }

        $lines = [];

        foreach ($grouped as $accountId => $amount) {
            $rounded = $this->roundLineAmount($amount);

            if ($rounded <= 0) {
                continue;
            }

            $lines[] = [
                'account_id' => (int) $accountId,
                'debit' => $rounded,
                'credit' => 0,
                'memo' => $memo,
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
     *
     * Bila satu baris bill melebihi sisa satu baris GR (mis. bill mencakup beberapa GR
     * parsial), sisa qty dipenuhi FIFO dari baris GR confirmed lain milik baris PO yang sama
     * agar jurnal GR/IR (21150) tetap bersih, bukan jatuh ke beban/persediaan ganda.
     *
     * @param  array<int, string>  $consumedGrQty
     */
    private function grValueForBillItem(SupplierBillItem $item, string $entryDate, array &$consumedGrQty): float
    {
        $grItem = GoodsReceiptItem::query()->with('goodsReceipt')->find($item->goods_receipt_item_id);

        if ($grItem === null) {
            return 0.0;
        }

        $qty = $this->bcDecimal($item->quantity);
        $linkedRemaining = $this->remainingGrQty($grItem, (int) $item->supplier_bill_id, $consumedGrQty);

        if (bccomp($qty, $linkedRemaining, 4) <= 0) {
            $this->recordConsumedGrQty($consumedGrQty, (int) $grItem->id, $qty);

            return floatval($this->grBaseValue($grItem, $qty, $entryDate));
        }

        $poItemId = $item->purchase_order_item_id !== null
            ? (int) $item->purchase_order_item_id
            : ($grItem->purchase_order_item_id !== null ? (int) $grItem->purchase_order_item_id : null);

        if ($poItemId === null) {
            throw $this->overBilledGrException($grItem->id, $linkedRemaining);
        }

        $remaining = $qty;
        $totalBase = '0.00';
        $candidates = [$grItem];

        foreach ($this->confirmedGrItemsForPoItem($poItemId) as $candidate) {
            if ((int) $candidate->id !== (int) $grItem->id) {
                $candidates[] = $candidate;
            }
        }

        foreach ($candidates as $candidate) {
            if (bccomp($remaining, '0', 4) <= 0) {
                break;
            }

            $available = $this->remainingGrQty($candidate, (int) $item->supplier_bill_id, $consumedGrQty);

            if (bccomp($available, '0', 4) <= 0) {
                continue;
            }

            $take = bccomp($remaining, $available, 4) <= 0 ? $remaining : $available;
            $this->recordConsumedGrQty($consumedGrQty, (int) $candidate->id, $take);
            $remaining = bcsub($remaining, $take, 4);
            $totalBase = bcadd($totalBase, $this->grBaseValue($candidate, $take, $entryDate), 2);
        }

        if (bccomp($remaining, '0', 4) > 0) {
            throw $this->overBilledGrException($grItem->id, $linkedRemaining);
        }

        return floatval($totalBase);
    }

    private function overBilledGrException(int $grItemId, string $remainingQty): ValidationException
    {
        return ValidationException::withMessages([
            'items' => "Qty bill melebihi sisa qty GR {$grItemId} (sisa {$remainingQty}).",
        ]);
    }

    /**
     * @param  array<int, string>  $consumedGrQty
     */
    private function recordConsumedGrQty(array &$consumedGrQty, int $grItemId, string $qty): void
    {
        $consumedGrQty[$grItemId] = bcadd($consumedGrQty[$grItemId] ?? '0.0000', $qty, 4);
    }

    /**
     * Sisa qty GR yang belum ditagih bill lain dan belum dipakai baris bill ini.
     *
     * @param  array<int, string>  $consumedGrQty
     */
    private function remainingGrQty(GoodsReceiptItem $grItem, int $supplierBillId, array $consumedGrQty): string
    {
        $billedRows = SupplierBillItem::query()
            ->join('supplier_bills', 'supplier_bills.id', '=', 'supplier_bill_items.supplier_bill_id')
            ->where('supplier_bill_items.goods_receipt_item_id', $grItem->id)
            ->where('supplier_bill_items.supplier_bill_id', '!=', $supplierBillId)
            ->whereIn('supplier_bills.status', self::POSTABLE_STATUSES)
            ->pluck('supplier_bill_items.quantity');

        $billed = '0.0000';

        foreach ($billedRows as $billedQty) {
            $billed = bcadd($billed, $this->bcDecimal($billedQty), 4);
        }

        $remaining = bcsub(
            bcsub($this->bcDecimal($grItem->quantity_accepted), $billed, 4),
            $consumedGrQty[$grItem->id] ?? '0.0000',
            4,
        );

        return bccomp($remaining, '0', 4) < 0 ? '0.0000' : $remaining;
    }

    /**
     * @return EloquentCollection<int, GoodsReceiptItem>
     */
    private function confirmedGrItemsForPoItem(int $poItemId): EloquentCollection
    {
        return GoodsReceiptItem::query()
            ->with('goodsReceipt')
            ->select('goods_receipt_items.*')
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_items.goods_receipt_id')
            ->where('goods_receipts.status', 'confirmed')
            ->where('goods_receipt_items.purchase_order_item_id', $poItemId)
            ->orderBy('goods_receipts.receipt_date')
            ->orderBy('goods_receipt_items.id')
            ->get();
    }

    private function grBaseValue(GoodsReceiptItem $grItem, string $qty, string $entryDate): string
    {
        $value = BcMath::round(bcmul($qty, $this->bcDecimal($grItem->unit_price), 8), 2);
        $goodsReceipt = $grItem->goodsReceipt;

        // Nilai GR valas dikonversi dengan kurs GR-nya sendiri; IDR tidak berubah (baseConverterFor = null).
        $toBase = $this->baseConverterFor($goodsReceipt->currency, (string) $goodsReceipt->exchange_rate, $entryDate);

        return $toBase !== null ? number_format($toBase($value), 2, '.', '') : $value;
    }

    private function bcDecimal(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }

        return bcadd((string) $value, '0', 4);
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

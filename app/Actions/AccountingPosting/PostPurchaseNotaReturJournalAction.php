<?php

namespace App\Actions\AccountingPosting;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Services\Tax\PurchaseLineTaxCalculator;
use App\Support\Accounting\BcMath;

/**
 * Jurnal pembalik PPN masukan atas nota retur pembelian (#2252).
 *
 * Debit akun yang didebit jurnal retur pemasok (umumnya GR/IR 21150), kredit akun PPN masukan yang didebit jurnal
 * tagihan. Utang 21100 tidak pernah disentuh, karena retur tidak mengubah sisa tagihan (keputusan #357).
 */
class PostPurchaseNotaReturJournalAction
{
    private const INPUT_VAT_SETTING = 'tax_ppn_input_default_account_id';

    public function __construct(
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
    ) {}

    /**
     * Dipanggil sekali di dalam transaksi pembuatan nota. Null bila PPN tagihannya tidak dapat dikreditkan.
     *
     * @param  array<int, string>  $vatByItem  id baris tagihan => PPN yang diretur
     */
    public function execute(TaxInvoice $note, SupplierReturn $supplierReturn, TaxInvoice $original, array $vatByItem): ?JournalEntry
    {
        /** @var SupplierBill $bill */
        $bill = $original->source;
        $entryDate = $note->tax_date->toDateString();
        $credits = $this->creditsByAccount((string) $note->ppn_idr, $bill, $vatByItem, $entryDate);
        $total = $this->sum($credits, 2);

        if (bccomp($total, '0', 2) <= 0) {
            return null;
        }

        $memo = __('purchase_nota_retur.journal_memo', ['number' => $note->tax_invoice_number]);
        $lines = [];

        foreach ($this->allocate($total, $this->returnDebitWeights($supplierReturn, $entryDate)) as $accountId => $amount) {
            $lines[] = ['account_id' => $accountId, 'debit' => $amount, 'credit' => '0', 'memo' => $memo];
        }

        foreach ($credits as $accountId => $amount) {
            $lines[] = ['account_id' => $accountId, 'debit' => '0', 'credit' => $amount, 'memo' => $memo];
        }

        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $note->tax_invoice_number,
            'description' => __('purchase_nota_retur.journal_description', [
                'number' => $note->tax_invoice_number,
                'return' => $supplierReturn->return_number,
            ]),
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => TaxInvoice::class,
            'source_id' => $note->id,
            'branch_id' => $note->branch_id,
            'company_id' => $note->company_id,
            'lines' => array_values(array_filter(
                $lines,
                static fn (array $line): bool => bccomp($line['debit'], '0', 2) !== 0 || bccomp($line['credit'], '0', 2) !== 0,
            )),
        ]);

        $note->forceFill(['journal_entry_id' => $journalEntry->id])->save();

        return $journalEntry;
    }

    /**
     * Balik jurnal nota yang dibatalkan atau dihapus. Pemanggil sudah mengunci nota dan memeriksa statusnya.
     * Dokumen pajak lain dilewati: `journal_entry_id` di sana bisa menunjuk jurnal dokumen sumbernya.
     */
    public function reverse(TaxInvoice $note): void
    {
        if ($note->isPurchaseNotaRetur()) {
            $this->reverseDocumentJournal->execute($note, $note->tax_invoice_number, __('purchase_nota_retur.journal_label'));
        }
    }

    /**
     * PPN nota dibagi menurut rincian pajak tagihannya; bagian yang tidak dapat dikreditkan dibuang.
     * Baris tagihan ber-snapshot `tax_rule_id` tanpa `tax_document_lines` memakai aturan snapshotnya.
     *
     * @param  array<int, string>  $vatByItem
     * @return array<int, string> id akun PPN masukan => nilai kredit
     */
    private function creditsByAccount(string $ppn, SupplierBill $bill, array $vatByItem, string $entryDate): array
    {
        if (bccomp($ppn, '0', 2) <= 0) {
            return [];
        }

        $taxLines = $bill->taxDocumentLines()
            ->where('is_withholding', false)
            ->where('tax_type', PurchaseLineTaxCalculator::INPUT_VAT_TYPE)
            ->get()
            ->groupBy('taxable_item_id');
        $bill->loadMissing('items.taxRule');
        $weights = [0 => '0'];

        foreach ($vatByItem as $itemId => $vat) {
            $itemLines = $taxLines->get($itemId, collect());
            $itemTax = $this->sum($itemLines->pluck('tax_amount')->all(), 2);

            // Tagihan tanpa rincian pajak mencatat PPN sebagai biaya, bukan PPN masukan.
            if (bccomp($itemTax, '0', 2) <= 0) {
                $this->addSnapshotInputVatWeight($weights, $bill, (int) $itemId, $vat);

                continue;
            }

            foreach ($itemLines as $taxLine) {
                $accountId = $taxLine->is_creditable ? $this->billedInputVatAccountId($bill, $taxLine) : 0;
                $share = bcdiv(bcmul($vat, (string) $taxLine->tax_amount, 8), $itemTax, 8);
                $weights[$accountId] = bcadd($weights[$accountId] ?? '0', $share, 8);
            }
        }

        $allocated = $this->allocate($ppn, $weights);
        unset($allocated[0]);
        $credits = [];

        foreach ($allocated as $accountId => $amount) {
            // Nota tahun berikutnya bisa memakai bagan akun lain, jadi akunnya dipetakan ke tanggal nota.
            $account = $this->resolveControlAccount->resolveTaxAccount($accountId, self::INPUT_VAT_SETTING, $entryDate);
            $credits[$account->id] = bcadd($credits[$account->id] ?? '0', $amount, 2);
        }

        return $credits;
    }

    /**
     * Bobot PPN item ber-snapshot aturan tanpa rincian pajak. Aturan yang tidak dapat dikreditkan
     * tetap masuk bobot nol sehingga jurnalnya dilewati seperti tagihan tanpa rincian pajak.
     *
     * @param  array<int, string>  $weights
     */
    private function addSnapshotInputVatWeight(array &$weights, SupplierBill $bill, int $itemId, string $vat): void
    {
        $item = $bill->items->firstWhere('id', $itemId);
        $taxRule = $item instanceof SupplierBillItem ? $item->taxRule : null;

        if (! $item instanceof SupplierBillItem
            || $item->tax_rule_id === null
            || ! $taxRule instanceof TaxRule
            || $taxRule->tax_type !== PurchaseLineTaxCalculator::INPUT_VAT_TYPE
            || $taxRule->is_withholding
            || ! $taxRule->is_creditable) {
            $weights[0] = bcadd($weights[0], $vat, 8);

            return;
        }

        $accountId = $this->billedInputVatAccountIdFor($bill, (int) $taxRule->account_id);
        $weights[$accountId] = bcadd($weights[$accountId] ?? '0', $vat, 8);
    }

    /**
     * Akun PPN masukan yang benar-benar didebit jurnal tagihan.
     */
    private function billedInputVatAccountId(SupplierBill $bill, TaxDocumentLine $taxLine): int
    {
        return $this->billedInputVatAccountIdFor($bill, (int) $taxLine->account_id);
    }

    private function billedInputVatAccountIdFor(SupplierBill $bill, int $accountId): int
    {
        $account = $this->resolveControlAccount->resolveTaxAccount(
            $accountId,
            self::INPUT_VAT_SETTING,
            $bill->bill_date->toDateString(),
        );

        $isDebited = $bill->journal_entry_id !== null && JournalEntryLine::query()
            ->where('journal_entry_id', $bill->journal_entry_id)
            ->where('account_id', $account->id)
            ->where('debit', '>', 0)
            ->exists();

        if (! $isDebited) {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.input_vat_not_posted', 'purchase_nota_retur.input_vat_not_posted', [
                'bill' => $bill->bill_number,
            ]);
        }

        return $account->id;
    }

    /**
     * Akun yang didebit jurnal retur beserta nilainya.
     *
     * Retur atas penerimaan barang lama mendebit utang 21100, dan retur lama bisa tanpa jurnal. Akun debit untuk
     * keduanya belum diputuskan, jadi notanya ditolak daripada menebak akun atau menggeser saldo utang.
     *
     * @return array<int, string> id akun => bobot
     */
    private function returnDebitWeights(SupplierReturn $supplierReturn, string $entryDate): array
    {
        $debitLines = JournalEntryLine::query()
            ->with('account')
            ->where('journal_entry_id', $supplierReturn->journal_entry_id)
            ->where('debit', '>', 0)
            ->get();

        if ($debitLines->isEmpty() || $debitLines->contains(
            fn (JournalEntryLine $line): bool => $line->account->code === PostSupplierBillJournalAction::AP_CONTROL_ACCOUNT_CODE,
        )) {
            throw ApiErrorException::translated(422, 'purchase_nota_retur.return_journal_unsupported', 'purchase_nota_retur.return_journal_unsupported', [
                'number' => $supplierReturn->return_number,
            ]);
        }

        $weights = [];

        foreach ($debitLines as $line) {
            // Nota tahun berikutnya memakai akun berkode sama di bagan akun yang berlaku.
            $accountId = $this->resolveControlAccount->execute($line->account->code, $entryDate)->id;
            $weights[$accountId] = bcadd($weights[$accountId] ?? '0', (string) $line->debit, 2);
        }

        return $weights;
    }

    /**
     * Bagi $total menurut bobot tanpa sisa sen: tiap bagian adalah selisih pembulatan kumulatif.
     *
     * @param  array<int, string>  $weights  jumlahnya selalu lebih dari nol
     * @return array<int, string>
     */
    private function allocate(string $total, array $weights): array
    {
        $sum = $this->sum($weights, 8);
        $cumulative = '0';
        $allocated = '0';
        $shares = [];

        foreach ($weights as $key => $weight) {
            $cumulative = bcadd($cumulative, $weight, 8);
            $upTo = BcMath::round(bcdiv(bcmul($total, $cumulative, 10), $sum, 10), 2);
            $shares[$key] = bcsub($upTo, $allocated, 2);
            $allocated = $upTo;
        }

        return $shares;
    }

    /**
     * @param  array<int, string>  $amounts
     */
    private function sum(array $amounts, int $scale): string
    {
        return array_reduce($amounts, static fn (string $sum, string $amount): string => bcadd($sum, $amount, $scale), '0');
    }
}

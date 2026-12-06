<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\AccountingPosting\Concerns\PostsTaxDocumentLines;
use App\Actions\Concerns\RoundsLineAmounts;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\TaxDocumentLine;
use App\Support\Accounting\DepartmentPostingRule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostCreditNoteJournalAction
{
    use ConvertsJournalLinesToBaseCurrency, PostsTaxDocumentLines, RoundsLineAmounts;

    public const AR_CONTROL_ACCOUNT_CODE = '11200';

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
    ) {}

    /**
     * Posts the journal for an applied credit note:
     * Dr sales returns/allowance accounts (per item), Cr Accounts Receivable 11200.
     * Mirrors the AR invoice convention, where AR is debited for the invoiced line totals.
     */
    public function execute(CreditNote $creditNote): ?JournalEntry
    {
        if ($creditNote->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $creditNote->journalEntry()->first();

            return $existing;
        }

        return DB::transaction(function () use ($creditNote): JournalEntry {
            $creditNote->loadMissing('items');

            if ($creditNote->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Cannot post a credit note with no items.',
                ]);
            }

            $entryDate = $creditNote->credit_note_date->format('Y-m-d');
            $arAccount = $this->resolveControlAccount->execute(self::AR_CONTROL_ACCOUNT_CODE, $entryDate);
            $memo = "Credit Note {$creditNote->credit_note_number}";

            /** @var EloquentCollection<int, TaxDocumentLine> $taxLines */
            $taxLines = $creditNote->taxDocumentLines()->get();
            // T2A-PR4 (#1020): mata uang credit note mewarisi invoice asal (tanpa migrasi baru); IDR -> null.
            $invoice = $creditNote->customerInvoice;
            $toBase = $this->baseConverterFor(
                $invoice !== null ? $invoice->currency : Currency::BASE_IDR,
                (string) $creditNote->exchange_rate,
                $entryDate,
            );

            // Tanpa baris pajak, baseAmountForItem() = line_total dan PPN kosong: jurnal legacy.
            $lines = $this->returnLines($creditNote, $taxLines, $memo, $toBase);
            $lines = array_merge($lines, $this->taxAccountLines(
                $taxLines,
                $this->resolveControlAccount,
                $entryDate,
                'tax_ppn_output_default_account_id',
                $memo,
                asDebit: true,
                toBase: $toBase,
            ));

            $arTotal = $this->sumRoundedLineAmounts(array_column($lines, 'debit'));

            return $this->createPostedJournal($this->createJournalEntry, $creditNote, [
                'entry_date' => $entryDate,
                'reference' => $creditNote->credit_note_number,
                'description' => $memo,
                'lines' => array_merge(
                    $lines,
                    [$this->balanceLine($arAccount->id, $arTotal, false, $memo)],
                ),
            ]);
        });
    }

    /**
     * Baris retur per akun + departemen. Departemen: milik credit note; bila kosong, warisi dari
     * invoice terkait. Nilai memakai base_amount bila ada baris pajak (bukan dpp_amount,
     * bukan line_total bruto), selain itu line_total.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     * @return list<array<string, mixed>>
     */
    private function returnLines(CreditNote $creditNote, EloquentCollection $taxLines, string $memo, ?callable $toBase): array
    {
        $departmentId = $creditNote->department_id
            ?? $creditNote->customerInvoice?->department_id;

        $accountTypes = DepartmentPostingRule::accountTypesById($creditNote->items->pluck('account_id'));
        $groups = [];

        foreach ($creditNote->items as $item) {
            $accountId = (int) $item->account_id;
            $lineDepartmentId = DepartmentPostingRule::resolve(
                $departmentId,
                $accountTypes[$accountId] ?? null,
            );

            $baseAmount = $this->baseAmountForItem($taxLines, $item);
            // $toBase: konversi base IDR untuk dokumen valas; null = IDR (nilai tidak berubah).
            $this->addToAccountGroup(
                $groups,
                $accountId,
                $lineDepartmentId,
                $toBase !== null ? $toBase($baseAmount) : $baseAmount,
            );
        }

        return $this->groupedAccountLines($groups, asDebit: true, memo: $memo);
    }
}

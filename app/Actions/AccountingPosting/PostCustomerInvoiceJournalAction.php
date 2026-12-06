<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\AccountingPosting\Concerns\PostsTaxDocumentLines;
use App\Actions\Concerns\RoundsLineAmounts;
use App\Services\Currency\DocumentFxCalculator;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\TaxDocumentLine;
use App\Support\Accounting\DepartmentPostingRule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostCustomerInvoiceJournalAction
{
    use ConvertsJournalLinesToBaseCurrency, PostsTaxDocumentLines, RoundsLineAmounts;

    public const AR_CONTROL_ACCOUNT_CODE = '11200';

    /** @var list<string> */
    public const POSTABLE_STATUSES = ['sent', 'partially_paid', 'paid', 'overdue'];

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(CustomerInvoice $invoice): ?JournalEntry
    {
        if ($invoice->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $invoice->journalEntry()->first();

            return $existing;
        }

        // Dokumen yang sudah dikirim lalu berubah menjadi partially_paid/paid/overdue
        // tetap harus punya jurnal AR; draft/cancelled/void tidak diposting.
        if (! in_array($invoice->status, self::POSTABLE_STATUSES, true)) {
            return null;
        }

        return DB::transaction(function () use ($invoice): JournalEntry {
            $invoice->loadMissing('items');

            if ($invoice->items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => 'Cannot post a customer invoice with no items.',
                ]);
            }

            $entryDate = $invoice->invoice_date->format('Y-m-d');
            $arAccount = $this->resolveControlAccount->execute(self::AR_CONTROL_ACCOUNT_CODE, $entryDate);
            $memo = "Invoice {$invoice->invoice_number}";

            /** @var EloquentCollection<int, TaxDocumentLine> $taxLines */
            $taxLines = $invoice->taxDocumentLines()->get();

            // Tanpa baris pajak, baseAmountForItem() = line_total dan PPN kosong: jurnal legacy.
            $creditLines = $this->revenueLines($invoice, $taxLines, $memo);
            $creditLines = array_merge($creditLines, $this->taxAccountLines(
                $taxLines,
                $this->resolveControlAccount,
                $entryDate,
                'tax_ppn_output_default_account_id',
                $memo,
                asDebit: false,
                toBase: $this->baseConverterFor($invoice->currency, (string) $invoice->exchange_rate, $entryDate),
            ));

            $arTotal = $this->sumRoundedLineAmounts(array_column($creditLines, 'credit'));

            // Departemen dokumen diwariskan ke baris pendapatan saja (#563); AR tetap null.
            return $this->createPostedJournal($this->createJournalEntry, $invoice, [
                'entry_date' => $entryDate,
                'reference' => $invoice->invoice_number,
                'description' => "Customer Invoice {$invoice->invoice_number}",
                'lines' => array_merge(
                    [$this->balanceLine($arAccount->id, $arTotal, true, $memo)],
                    $creditLines,
                ),
            ]);
        });
    }

    /**
     * Baris pendapatan per akun + departemen. Nilai memakai base_amount bila ada baris pajak
     * (bukan dpp_amount, bukan line_total bruto), selain itu line_total.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     * @return list<array<string, mixed>>
     */
    private function revenueLines(CustomerInvoice $invoice, EloquentCollection $taxLines, string $memo): array
    {
        $accountTypes = DepartmentPostingRule::accountTypesById($invoice->items->pluck('account_id'));
        $groups = [];
        $toBase = $this->baseConverterFor(
            $invoice->currency,
            (string) $invoice->exchange_rate,
            $invoice->invoice_date->format('Y-m-d'),
        );

        foreach ($invoice->items as $item) {
            $accountId = (int) $item->account_id;
            $departmentId = DepartmentPostingRule::resolve(
                $invoice->department_id,
                $accountTypes[$accountId] ?? null,
            );

            $amount = $this->baseAmountForItem($taxLines, $item);

            $this->addToAccountGroup(
                $groups,
                $accountId,
                $departmentId,
                $toBase !== null ? $toBase($amount) : $amount,
            );
        }

        return $this->groupedAccountLines($groups, asDebit: false, memo: $memo);
    }
}

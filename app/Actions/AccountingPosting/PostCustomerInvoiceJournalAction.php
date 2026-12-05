<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\PostsTaxDocumentLines;
use App\Actions\Concerns\RoundsLineAmounts;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Models\TaxDocumentLine;
use App\Support\Accounting\DepartmentPostingRule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostCustomerInvoiceJournalAction
{
    use PostsTaxDocumentLines, RoundsLineAmounts;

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

            /** @var EloquentCollection<int, TaxDocumentLine> $taxLines */
            $taxLines = $invoice->taxDocumentLines()->get();

            if ($taxLines->isNotEmpty()) {
                return $this->postWithTaxLines($invoice, $arAccount, $entryDate, $taxLines);
            }

            $creditLines = [];
            $revenueGrouped = [];

            // Departemen dokumen diwariskan ke baris pendapatan saja (#563); AR tetap null.
            $accountTypes = DepartmentPostingRule::accountTypesById($invoice->items->pluck('account_id'));

            foreach ($invoice->items as $item) {
                $accountId = (int) $item->account_id;
                $departmentId = DepartmentPostingRule::resolve(
                    $invoice->department_id,
                    $accountTypes[$accountId] ?? null,
                );
                $key = $accountId . '|' . ($departmentId ?? '');
                $revenueGrouped[$key] = ($revenueGrouped[$key] ?? [
                    'account_id' => $accountId,
                    'department_id' => $departmentId,
                    'amount' => 0.0,
                ]);
                $revenueGrouped[$key]['amount'] += $this->roundLineAmount($item->line_total);
            }

            foreach ($revenueGrouped as $group) {
                if ($group['amount'] <= 0) {
                    continue;
                }

                $creditLines[] = [
                    'account_id' => $group['account_id'],
                    'department_id' => $group['department_id'],
                    'debit' => 0,
                    'credit' => $this->roundLineAmount($group['amount']),
                    'memo' => "Invoice {$invoice->invoice_number}",
                ];
            }

            $creditTotal = $this->sumRoundedLineAmounts(array_column($creditLines, 'credit'));

            $debitLine = [
                'account_id' => $arAccount->id,
                'debit' => $creditTotal,
                'credit' => 0,
                'memo' => "Invoice {$invoice->invoice_number}",
            ];

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $entryDate,
                'reference' => $invoice->invoice_number,
                'description' => "Customer Invoice {$invoice->invoice_number}",
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => CustomerInvoice::class,
                'source_id' => $invoice->id,
                'branch_id' => $invoice->branch_id,
                'lines' => array_merge([$debitLine], $creditLines),
            ]);

            $invoice->forceFill([
                'journal_entry_id' => $journalEntry->id,
            ])->save();

            return $journalEntry;
        });
    }

    /**
     * Mode Tax Engine (#967): pendapatan memakai base_amount komersial (bukan dpp_amount
     * dan bukan line_total bruto); PPN keluaran per akun tax_line; AR = base + PPN non-withholding.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    private function postWithTaxLines(CustomerInvoice $invoice, Account $arAccount, string $entryDate, EloquentCollection $taxLines): JournalEntry
    {
        $accountTypes = DepartmentPostingRule::accountTypesById($invoice->items->pluck('account_id'));
        $revenueGrouped = [];

        foreach ($invoice->items as $item) {
            $baseAmount = $this->baseAmountForItem($taxLines, $item);
            $accountId = (int) $item->account_id;
            $departmentId = DepartmentPostingRule::resolve(
                $invoice->department_id,
                $accountTypes[$accountId] ?? null,
            );
            $key = $accountId . '|' . ($departmentId ?? '');
            $revenueGrouped[$key] = ($revenueGrouped[$key] ?? [
                'account_id' => $accountId,
                'department_id' => $departmentId,
                'amount' => 0.0,
            ]);
            $revenueGrouped[$key]['amount'] += $baseAmount;
        }

        $creditLines = [];
        foreach ($revenueGrouped as $group) {
            if ($group['amount'] <= 0) {
                continue;
            }

            $creditLines[] = [
                'account_id' => $group['account_id'],
                'department_id' => $group['department_id'],
                'debit' => 0,
                'credit' => $this->roundLineAmount($group['amount']),
                'memo' => "Invoice {$invoice->invoice_number}",
            ];
        }

        $outputTaxLines = $this->taxAccountLines(
            $taxLines,
            $this->resolveControlAccount,
            $entryDate,
            'tax_ppn_output_default_account_id',
            "Invoice {$invoice->invoice_number}",
            asDebit: false,
        );
        $creditLines = array_merge($creditLines, $outputTaxLines);

        $debitTotal = $this->sumRoundedLineAmounts(array_column($creditLines, 'credit'));

        $debitLine = [
            'account_id' => $arAccount->id,
            'debit' => $debitTotal,
            'credit' => 0,
            'memo' => "Invoice {$invoice->invoice_number}",
        ];

        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $invoice->invoice_number,
            'description' => "Customer Invoice {$invoice->invoice_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->id,
            'branch_id' => $invoice->branch_id,
            'lines' => array_merge([$debitLine], $creditLines),
        ]);

        $invoice->forceFill([
            'journal_entry_id' => $journalEntry->id,
        ])->save();

        return $journalEntry;
    }
}

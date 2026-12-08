<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\JournalEntry;
use App\Models\TaxDocumentLine;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Helper bersama mode Tax Engine (#967) untuk Invoice, Bill, dan Credit Note.
 *
 * Aturan: nilai GL pendapatan/beban/retur memakai base_amount komersial (bukan dpp_amount
 * dan bukan line_total bruto); PPN dibaca dari tax_line.tax_amount, akunnya diresolusi lewat
 * ResolveControlAccountAction::resolveTaxAccount (tanpa account_mappings langsung).
 *
 * Helper grup/baris/simpan juga dipakai mode legacy; urutan dan pembulatan dipertahankan
 * agar jurnal yang dihasilkan identik dengan implementasi sebelumnya.
 */
trait PostsTaxDocumentLines
{
    /**
     * base_amount komersial satu item. Semua baris pajak non-withholding item yang sama
     * membawa base yang sama; baris withholding (mis. PPh) diambil hanya sebagai fallback.
     * Item tanpa baris pajak item-level (bebas pajak, non-BKP/non-JKP, atau pajak hanya di
     * level dokumen) memakai line_total agar pendapatan/beban tidak hilang menjadi nol.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    protected function baseAmountForItem(EloquentCollection $taxLines, Model $item): float
    {
        $itemLines = $taxLines->filter(
            fn (TaxDocumentLine $taxLine): bool => $taxLine->taxable_item_type === $item->getMorphClass()
                && (int) $taxLine->taxable_item_id === (int) $item->getKey(),
        );

        $line = $itemLines->firstWhere('is_withholding', false) ?? $itemLines->first();

        if ($line === null) {
            return $this->roundLineAmount((string) ($item->getAttribute('line_total') ?? '0'));
        }

        return $this->roundLineAmount($line->base_amount);
    }

    /**
     * Baris PPN non-withholding yang masuk jurnal, dijumlahkan per akun pajak yang terselesaikan.
     * $asDebit true untuk sisi debit (PPN masukan / retur keluaran), false untuk kredit.
     * Bila $onlyCreditable = true, baris non-creditable dilewati (dikapitalisasi ke beban).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     * @return list<array{account_id: int, debit: float|int, credit: float|int, memo: string}>
     */
    protected function taxAccountLines(
        EloquentCollection $taxLines,
        ResolveControlAccountAction $resolveControlAccount,
        string $entryDate,
        string $settingKey,
        string $memo,
        bool $asDebit,
        bool $onlyCreditable = false,
        ?callable $toBase = null,
    ): array {
        $grouped = [];

        foreach ($taxLines->where('is_withholding', false) as $taxLine) {
            if ($onlyCreditable && ! $taxLine->is_creditable) {
                continue;
            }

            $account = $resolveControlAccount->resolveTaxAccount($taxLine->account_id, $settingKey, $entryDate);
            // $toBase: konversi base IDR untuk dokumen valas; null = jalur IDR (tidak berubah).
            $taxAmount = $toBase !== null ? $toBase($taxLine->tax_amount) : $taxLine->tax_amount;
            $grouped[$account->id] = ($grouped[$account->id] ?? 0.0) + $this->roundLineAmount($taxAmount);
        }

        $lines = [];
        foreach ($grouped as $accountId => $amount) {
            $amount = $this->roundLineAmount($amount);

            if ($amount <= 0) {
                continue;
            }

            $lines[] = [
                'account_id' => (int) $accountId,
                'debit' => $asDebit ? $amount : 0,
                'credit' => $asDebit ? 0 : $amount,
                'memo' => $memo,
            ];
        }

        return $lines;
    }

    /**
     * Menjumlahkan nilai ke grup per pasangan akun + departemen. Kunci grup sama dengan
     * jurnal legacy; baris GR/IR memakai $departmentId null.
     *
     * T4C-PR3a (#1105): tag proyek/tugas ikut kunci grup agar biaya proyek tidak tercampur; tanpa tag
     * kunci grup dan baris jurnal identik dengan sebelumnya.
     *
     * @param  array<string, array{account_id: int, department_id: int|null, amount: float, project_id?: int|null, project_task_id?: int|null}>  $groups
     */
    protected function addToAccountGroup(array &$groups, int $accountId, ?int $departmentId, float $amount, ?int $projectId = null, ?int $projectTaskId = null): void
    {
        $key = $accountId . '|' . ($departmentId ?? '');
        if ($projectId !== null) {
            $key .= '|p' . $projectId . '|t' . ($projectTaskId ?? '');
        }
        $groups[$key] ??= [
            'account_id' => $accountId,
            'department_id' => $departmentId,
            'amount' => 0.0,
            'project_id' => $projectId,
            'project_task_id' => $projectTaskId,
        ];
        $groups[$key]['amount'] += $amount;
    }

    /**
     * Mengubah grup menjadi baris jurnal. Grup non-positif dilewati; $asDebit true untuk sisi debit.
     *
     * @param  array<string, array{account_id: int, department_id: int|null, amount: float, project_id?: int|null, project_task_id?: int|null}>  $groups
     * @return list<array<string, mixed>>
     */
    protected function groupedAccountLines(array $groups, bool $asDebit, string $memo): array
    {
        $lines = [];

        foreach ($groups as $group) {
            if ($group['amount'] <= 0) {
                continue;
            }

            $amount = $this->roundLineAmount($group['amount']);

            $line = [
                'account_id' => $group['account_id'],
                'department_id' => $group['department_id'],
                'debit' => $asDebit ? $amount : 0,
                'credit' => $asDebit ? 0 : $amount,
                'memo' => $memo,
            ];

            if (($group['project_id'] ?? null) !== null) {
                $line['project_id'] = $group['project_id'];
                $line['project_task_id'] = $group['project_task_id'] ?? null;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Baris penyeimbang tunggal (AR, AP, atau akun retur) tanpa departemen.
     *
     * @return array{account_id: int, debit: float|int, credit: float|int, memo: string}
     */
    protected function balanceLine(int $accountId, float $amount, bool $asDebit, string $memo): array
    {
        return [
            'account_id' => $accountId,
            'debit' => $asDebit ? $amount : 0,
            'credit' => $asDebit ? 0 : $amount,
            'memo' => $memo,
        ];
    }

    /**
     * Menyimpan jurnal sistem berstatus posted lalu menautkannya ke dokumen sumber.
     *
     * @param  array{entry_date: string, reference: string, description: string, lines: list<array<string, mixed>>}  $attributes
     */
    protected function createPostedJournal(CreateJournalEntryAction $createJournalEntry, Model $document, array $attributes): JournalEntry
    {
        $journalEntry = $createJournalEntry->execute(array_merge($attributes, [
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => $document::class,
            'source_id' => $document->getKey(),
            'branch_id' => $document->getAttribute('branch_id'),
            'company_id' => $document->getAttribute('company_id'),
        ]));

        $document->forceFill([
            'journal_entry_id' => $journalEntry->id,
        ])->save();

        return $journalEntry;
    }
}

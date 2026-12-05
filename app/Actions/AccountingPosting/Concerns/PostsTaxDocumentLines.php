<?php

namespace App\Actions\AccountingPosting\Concerns;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Models\TaxDocumentLine;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;

/**
 * Helper bersama mode Tax Engine (#967) untuk Invoice, Bill, dan Credit Note.
 *
 * Aturan: nilai GL pendapatan/beban/retur memakai base_amount komersial (bukan dpp_amount
 * dan bukan line_total bruto); PPN dibaca dari tax_line.tax_amount, akunnya diresolusi lewat
 * ResolveControlAccountAction::resolveTaxAccount (tanpa account_mappings langsung).
 */
trait PostsTaxDocumentLines
{
    /**
     * base_amount komersial satu item. Semua baris pajak item yang sama membawa base yang
     * sama, jadi cukup mengambil satu baris; item tanpa baris pajak memakai nol.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    protected function baseAmountForItem(EloquentCollection $taxLines, Model $item): float
    {
        $line = $taxLines->first(
            fn (TaxDocumentLine $taxLine): bool => $taxLine->taxable_item_type === $item->getMorphClass()
                && (int) $taxLine->taxable_item_id === (int) $item->getKey(),
        );

        return $line === null ? 0.0 : $this->roundLineAmount($line->base_amount);
    }

    /**
     * Baris PPN non-withholding yang masuk jurnal, dijumlahkan per akun pajak yang terselesaikan.
     * $asDebit true untuk sisi debit (PPN masukan / retur keluaran), false untuk kredit.
     * Bila $onlyCreditable = true, baris non-creditable dilewati (dikapitalisasi ke beban).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     * @return list<array{account_id: int, debit: float, credit: float, memo: string}>
     */
    protected function taxAccountLines(
        EloquentCollection $taxLines,
        ResolveControlAccountAction $resolveControlAccount,
        string $entryDate,
        string $settingKey,
        string $memo,
        bool $asDebit,
        bool $onlyCreditable = false,
    ): array {
        $grouped = [];

        foreach ($taxLines->where('is_withholding', false) as $taxLine) {
            if ($onlyCreditable && ! $taxLine->is_creditable) {
                continue;
            }

            $account = $resolveControlAccount->resolveTaxAccount($taxLine->account_id, $settingKey, $entryDate);
            $grouped[$account->id] = ($grouped[$account->id] ?? 0.0) + $this->roundLineAmount($taxLine->tax_amount);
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
     * Total PPN non-withholding (opsional hanya creditable), dibulatkan per baris.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    protected function nonWithholdingTaxTotal(EloquentCollection $taxLines, bool $onlyCreditable = false): float
    {
        $amounts = [];

        foreach ($taxLines->where('is_withholding', false) as $taxLine) {
            if ($onlyCreditable && ! $taxLine->is_creditable) {
                continue;
            }

            $amounts[] = (float) $taxLine->tax_amount;
        }

        return $this->sumRoundedLineAmounts($amounts);
    }
}

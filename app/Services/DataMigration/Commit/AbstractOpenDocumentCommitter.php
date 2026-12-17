<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Branch;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use Illuminate\Support\Collection;

/**
 * Dasar committer dokumen terbuka (AR/AP) — T7A-PR4, #1600.
 *
 * Satu baris menghasilkan satu dokumen saldo awal (`is_opening_balance = true`, tanpa baris pajak) beserta
 * satu jurnal `opening` ber-`branch_id` eksplisit, dikaitkan ke dokumen lewat `journal_entry_id`.
 * Baris dengan sisa tagihan nol (sudah lunas di sistem lama) tidak membuat dokumen.
 */
abstract class AbstractOpenDocumentCommitter extends AbstractCutoverCommitter
{
    public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
    {
        foreach ($rows as $row) {
            $payload = $this->rowPayload($row);
            $branch = $this->branchFor($payload, $context, $row);
            $figures = $this->openDocumentFigures($payload, $row);

            if (bccomp($figures['amount'], '0.00', 2) > 0 && bccomp($figures['base'], '0.00', 2) > 0) {
                $this->commitDocument($batch, $row, $payload, $branch, $figures, $context);
            }
        }

        $this->markCommitted($rows);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{amount: string, rate: string, base: string, currency: string}  $figures
     */
    abstract protected function commitDocument(
        MigrationBatch $batch,
        MigrationStagingRow $row,
        array $payload,
        Branch $branch,
        array $figures,
        CutoverCommitContext $context,
    ): void;

    /**
     * Kolom nominal & kurs dokumen terbuka yang sama untuk faktur AR dan tagihan AP: tanpa pajak/diskon,
     * nilai dasar = nominal x kurs historis, dan sisa tagihan = nominal.
     *
     * @param  array{amount: string, rate: string, base: string, currency: string}  $figures
     * @return array<string, string>
     */
    protected function monetaryColumns(array $figures): array
    {
        return [
            'currency' => $figures['currency'],
            'subtotal' => $figures['amount'],
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => $figures['amount'],
            'exchange_rate' => $figures['rate'],
            'base_subtotal' => $figures['base'],
            'base_tax_amount' => '0.00',
            'base_grand_total' => $figures['base'],
            'withholding_tax_amount' => '0.00',
            'amount_due' => $figures['amount'],
        ];
    }

    /**
     * Referensi jurnal dokumen terbuka: `CUTOVER-OB-{ulid batch}-{id baris staging}`.
     */
    protected function documentReference(MigrationBatch $batch, MigrationStagingRow $row): string
    {
        return OpeningJournalPoster::batchReference($batch) . '-' . $row->id;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function documentNotes(MigrationBatch $batch, array $payload): string
    {
        return trim(implode(' | ', array_filter([
            $this->stringValue($payload['description'] ?? null),
            __('data_migration.commit.opening_document_note', [
                'reference' => OpeningJournalPoster::batchReference($batch),
            ]),
        ])));
    }
}

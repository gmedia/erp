<?php

namespace App\Services\DataMigration\Commit;

use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\MigrationPresetRegistry;
use Illuminate\Support\Collection;

/**
 * Saldo awal buku besar (`gl_opening_balances`) — T7A-PR4, #1600.
 *
 * Baris neraca saldo diposting sebagai jurnal `opening` per cabang (seimbang per cabang) dengan
 * `reference = CUTOVER-OB-{ulid batch}`. Baris yang menyentuh akun kontrol (AR 11200, AP 21100,
 * persediaan 11300, aset tetap 12100/12200) dialihkan ke 39900; saldo kontrol baru lahir dari dokumen
 * subledger (AR/AP/persediaan/aset), sehingga 39900 per cabang kembali nol setelah seluruh batch commit.
 */
final class GlOpeningBalanceCommitter extends AbstractCutoverCommitter
{
    public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
    {
        /** @var array<int, list<array{account_id: int, debit: string, credit: string, memo: string}>> $linesByBranch */
        $linesByBranch = [];

        foreach ($rows as $row) {
            $payload = $this->rowPayload($row);
            $line = $this->lineFor($row, $payload, $context);
            $branchId = (int) $this->branchFor($payload, $context, $row)->id;

            if ($line !== null) {
                $linesByBranch[$branchId][] = $line;
            }
        }

        ksort($linesByBranch, SORT_NUMERIC);

        foreach ($linesByBranch as $branchId => $lines) {
            $this->journals->post(
                $batch,
                $context,
                (int) $branchId,
                OpeningJournalPoster::batchReference($batch),
                __('data_migration.commit.journal_description', [
                    'type' => MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
                ]),
                $lines,
                recordMetadata: ['entity_type' => MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES],
            );
        }

        $this->markCommitted($rows);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{account_id: int, debit: string, credit: string, memo: string}|null
     */
    private function lineFor(MigrationStagingRow $row, array $payload, CutoverCommitContext $context): ?array
    {
        $accountCode = $this->requiredString($payload, 'account_code', $row);
        $account = $this->accounts->accountByCode($accountCode, $context->coaVersionId());

        if ($account === null) {
            throw $this->invalidRow($row, 'dry_run.unknown_account', ['code' => $accountCode]);
        }

        [$debitOk, $debit] = $this->decimalOrZero($payload['debit'] ?? null);
        [$creditOk, $credit] = $this->decimalOrZero($payload['credit'] ?? null);

        if (! $debitOk || ! $creditOk) {
            throw $this->invalidRow($row, 'dry_run.invalid_amount');
        }

        if (bccomp($debit, '0.00', 2) === 0 && bccomp($credit, '0.00', 2) === 0) {
            return null;
        }

        $target = $context->roleOfAccount((int) $account->id) !== null ? $context->clearing() : $account;

        return [
            'account_id' => (int) $target->id,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => __('data_migration.dry_run.gl_line_memo', ['account' => $accountCode]),
        ];
    }
}

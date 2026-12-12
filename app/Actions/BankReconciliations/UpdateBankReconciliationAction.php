<?php

namespace App\Actions\BankReconciliations;

use App\Exceptions\ApiErrorException;
use App\Http\Requests\BankReconciliations\UpdateBankReconciliationRequest;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use Illuminate\Support\Facades\DB;

class UpdateBankReconciliationAction
{
    public function execute(
        UpdateBankReconciliationRequest $request,
        BankReconciliation $bankReconciliation,
    ): BankReconciliation {
        $data = $request->validated();
        $items = $data['items'] ?? null;
        unset($data['items']);

        return DB::transaction(function () use ($data, $items, $bankReconciliation): BankReconciliation {
            $locked = BankReconciliation::query()
                ->whereKey($bankReconciliation->id)
                ->lockForUpdate()
                ->firstOrFail();

            $newAccountId = isset($data['account_id']) ? (int) $data['account_id'] : null;

            // Setelah statement diimpor, ganti rekening bank akan memisahkan baris statement
            // (bank_account_id tetap) dari rekonsiliasi: tolak 422, bukan data tak konsisten.
            if (
                $newAccountId !== null
                && $newAccountId !== (int) $locked->account_id
                && BankStatementImport::query()->where('bank_reconciliation_id', $locked->id)->exists()
            ) {
                throw ApiErrorException::translated(
                    422,
                    'bank_reconciliation.account_locked',
                    'bank_reconciliation.account_locked',
                );
            }

            $locked->update($data);

            if (is_array($items)) {
                $locked->items()->delete();

                foreach ($items as $item) {
                    $locked->items()->create($item);
                }
            }

            // Difference selalu dihitung server dari item, bukan dari nilai klien.
            $locked->recalculateBalances();

            return $locked->refresh();
        });
    }
}

<?php

namespace App\Actions\BankReconciliations;

use App\Exceptions\ApiErrorException;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use Illuminate\Support\Facades\DB;

class DestroyBankReconciliationAction
{
    public function execute(BankReconciliation $bankReconciliation): void
    {
        DB::transaction(function () use ($bankReconciliation): void {
            // Lock baris agar impor bersamaan (yang juga mengunci rekonsiliasi) menunggu,
            // lalu tolak 422 in-use sebelum FK restrict menghasilkan 500.
            BankReconciliation::query()->whereKey($bankReconciliation->id)->lockForUpdate()->firstOrFail();

            if (BankStatementImport::query()->where('bank_reconciliation_id', $bankReconciliation->id)->exists()) {
                throw ApiErrorException::translated(
                    422,
                    'bank_reconciliation.has_statement_imports',
                    'bank_reconciliation.has_statement_imports',
                );
            }

            $bankReconciliation->items()->delete();
            $bankReconciliation->delete();
        });
    }
}

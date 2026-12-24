<?php

namespace App\Http\Controllers\Banking;

use App\Actions\BankReconciliations\ManageBankStatementLineMatchAction;
use App\Http\Controllers\Concerns\ResolvesReconciliationScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\BankReconciliations\ConfirmBankStatementLineMatchRequest;
use App\Models\BankReconciliation;
use App\Models\BankStatementLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Konfirmasi dan pelepasan match baris statement bank (T5B-PR9, #1301).
 *
 * Endpoint:
 * - POST /api/bank-reconciliations/{bank_reconciliation}/statement-lines/{line}/confirm-match
 * - POST /api/bank-reconciliations/{bank_reconciliation}/statement-lines/{line}/unmatch
 *
 * `{line}` memakai route key ULID. Record perusahaan/cabang lain ditolak sebelum aksi.
 */
class BankStatementLineMatchController extends Controller
{
    use ResolvesReconciliationScope;

    public function confirm(
        ConfirmBankStatementLineMatchRequest $request,
        BankReconciliation $bankReconciliation,
        BankStatementLine $line,
        ManageBankStatementLineMatchAction $action,
    ): JsonResponse {
        $this->assertReconciliationVisible($request, $bankReconciliation);

        $line = $action->confirm(
            $bankReconciliation,
            $line,
            $request->validated('journal_entry_line_id'),
            $this->resolveBranchScope(null),
        );

        return response()->json(['data' => $this->transform($line)]);
    }

    public function unmatch(
        Request $request,
        BankReconciliation $bankReconciliation,
        BankStatementLine $line,
        ManageBankStatementLineMatchAction $action,
    ): JsonResponse {
        $this->assertReconciliationVisible($request, $bankReconciliation);

        $line = $action->unmatch($bankReconciliation, $line);

        return response()->json(['data' => $this->transform($line)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(BankStatementLine $line): array
    {
        return [
            'id' => $line->id,
            'ulid' => $line->ulid,
            'match_status' => $line->match_status,
            'matched_journal_entry_line_id' => $line->matched_journal_entry_line_id,
        ];
    }
}

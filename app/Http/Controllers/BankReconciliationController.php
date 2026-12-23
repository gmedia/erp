<?php

namespace App\Http\Controllers;

use App\Actions\BankReconciliations\AddBankReconciliationItemAction;
use App\Actions\BankReconciliations\AssignBankReconciliationItemAccountAction;
use App\Actions\BankReconciliations\AutoMatchBankReconciliationAction;
use App\Actions\BankReconciliations\AutoMatchBankStatementLinesAction;
use App\Actions\BankReconciliations\CompleteBankReconciliationAction;
use App\Actions\BankReconciliations\DestroyBankReconciliationAction;
use App\Actions\BankReconciliations\ExportBankReconciliationsAction;
use App\Actions\BankReconciliations\GetUnmatchedJournalLinesAction;
use App\Actions\BankReconciliations\ImportBankStatementAction;
use App\Actions\BankReconciliations\IndexBankReconciliationsAction;
use App\Actions\BankReconciliations\MatchBankReconciliationItemAction;
use App\Actions\BankReconciliations\PreviewBankStatementAction;
use App\Actions\BankReconciliations\RemoveBankReconciliationItemAction;
use App\Actions\BankReconciliations\StoreBankReconciliationAction;
use App\Actions\BankReconciliations\UnmatchBankReconciliationItemAction;
use App\Actions\BankReconciliations\UpdateBankReconciliationAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesReconciliationScope;
use App\Http\Requests\BankReconciliations\AddBankReconciliationItemRequest;
use App\Http\Requests\BankReconciliations\AssignBankReconciliationItemAccountRequest;
use App\Http\Requests\BankReconciliations\ExportBankReconciliationRequest;
use App\Http\Requests\BankReconciliations\ImportBankStatementPreviewRequest;
use App\Http\Requests\BankReconciliations\ImportBankStatementRequest;
use App\Http\Requests\BankReconciliations\IndexBankReconciliationRequest;
use App\Http\Requests\BankReconciliations\MatchBankReconciliationItemRequest;
use App\Http\Requests\BankReconciliations\StoreBankReconciliationRequest;
use App\Http\Requests\BankReconciliations\UpdateBankReconciliationRequest;
use App\Http\Resources\BankReconciliations\BankReconciliationCollection;
use App\Http\Resources\BankReconciliations\BankReconciliationResource;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationItem;
use App\Models\JournalEntryLine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class BankReconciliationController extends Controller
{
    use LoadsResourceRelations;
    use ResolvesReconciliationScope;

    public function index(IndexBankReconciliationRequest $request, IndexBankReconciliationsAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        return (new BankReconciliationCollection($action->execute($request, $this->activeCompanyId($request))))->response();
    }

    public function store(StoreBankReconciliationRequest $request, StoreBankReconciliationAction $action): JsonResponse
    {
        $bankReconciliation = $action->execute($request, $this->resolveBranchScope(null));

        /** @var BankReconciliation $loaded */
        $loaded = $this->loadResourceRelations($bankReconciliation);

        return (new BankReconciliationResource($loaded))->response()->setStatusCode(201);
    }

    public function show(BankReconciliation $bankReconciliation): JsonResponse
    {
        /** @var BankReconciliation $loaded */
        $loaded = $this->loadResourceRelations($bankReconciliation);

        return (new BankReconciliationResource($loaded))->response();
    }

    public function update(
        UpdateBankReconciliationRequest $request,
        BankReconciliation $bankReconciliation,
        UpdateBankReconciliationAction $action,
    ): JsonResponse {
        $bankReconciliation = $action->execute($request, $bankReconciliation);

        /** @var BankReconciliation $loaded */
        $loaded = $this->loadResourceRelations($bankReconciliation);

        return (new BankReconciliationResource($loaded))->response();
    }

    public function destroy(
        BankReconciliation $bankReconciliation,
        DestroyBankReconciliationAction $action,
    ): JsonResponse {
        $action->execute($bankReconciliation);

        return response()->json(null, 204);
    }

    public function export(
        ExportBankReconciliationRequest $request,
        ExportBankReconciliationsAction $action,
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    public function complete(
        BankReconciliation $bankReconciliation,
        CompleteBankReconciliationAction $action,
    ): JsonResponse {
        return (new BankReconciliationResource($action->execute($bankReconciliation)))->response();
    }

    public function addItem(
        AddBankReconciliationItemRequest $request,
        BankReconciliation $bankReconciliation,
        AddBankReconciliationItemAction $action,
    ): JsonResponse {
        $item = $action->execute($request, $bankReconciliation);

        return response()->json([
            'data' => $item,
            'reconciliation' => $bankReconciliation->only(['id', 'reconciled_balance', 'difference', 'status']),
        ], 201);
    }

    public function removeItem(
        BankReconciliation $bankReconciliation,
        int $item,
        RemoveBankReconciliationItemAction $action,
    ): JsonResponse {
        $action->execute($bankReconciliation, $item);

        return response()->json(null, 204);
    }

    /**
     * Pratinjau header mutasi bank. Token `upload_id` dibaca tanpa dikonsumsi agar
     * tetap bisa dipakai untuk impor berikutnya.
     */
    public function importPreview(
        ImportBankStatementPreviewRequest $request,
        ConsumeImportSpreadsheetAction $consume,
    ): JsonResponse {
        $result = $consume->readFromRequest(
            $request,
            fn (UploadedFile $file): array => (new PreviewBankStatementAction)->execute($file),
        );

        return response()->json($result);
    }

    public function importStatement(
        ImportBankStatementRequest $request,
        BankReconciliation $bankReconciliation,
        ConsumeImportSpreadsheetAction $consume,
    ): JsonResponse {
        $summary = $consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => (new ImportBankStatementAction)->execute(
                $bankReconciliation,
                $file,
                $request->validated('mapping'),
            ),
        );

        return response()->json($summary);
    }

    public function autoMatch(
        BankReconciliation $bankReconciliation,
        AutoMatchBankReconciliationAction $reconciliationItems,
        AutoMatchBankStatementLinesAction $statementLines,
    ): JsonResponse {
        if (in_array($bankReconciliation->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => __('bank_reconciliation.already_final', ['status' => $bankReconciliation->status]),
            ]);
        }

        $branchId = $this->resolveBranchScope(null);
        $itemsResult = $reconciliationItems->execute($bankReconciliation, $branchId);
        $statementResult = $statementLines->execute($bankReconciliation, $branchId);

        return response()->json([
            'matched' => $itemsResult['matched'] + $statementResult['matched'],
            'unmatched' => $itemsResult['unmatched'] + $statementResult['unmatched'],
            'proposed' => $statementResult['proposed'],
            'rules_applied' => $statementResult['rules_applied'],
            'used_fallback' => $statementResult['used_fallback'],
            'reconciliation_items' => $itemsResult,
            'statement_lines' => $statementResult,
        ]);
    }

    public function matchItem(
        MatchBankReconciliationItemRequest $request,
        BankReconciliation $bankReconciliation,
        int $item,
        MatchBankReconciliationItemAction $action,
    ): JsonResponse {
        /** @var BankReconciliationItem $bankItem */
        $bankItem = $bankReconciliation->items()->findOrFail($item);
        $result = $action->execute($bankItem, $request->validated('journal_entry_line_id'));

        return response()->json(['data' => $result]);
    }

    public function unmatchItem(
        BankReconciliation $bankReconciliation,
        int $item,
        UnmatchBankReconciliationItemAction $action,
    ): JsonResponse {
        /** @var BankReconciliationItem $bankItem */
        $bankItem = $bankReconciliation->items()->findOrFail($item);
        $result = $action->execute($bankItem);

        return response()->json(['data' => $result]);
    }

    public function unmatchedJournalLines(Request $request, BankReconciliation $bankReconciliation): JsonResponse
    {
        $search = $request->query('search');
        $lines = (new GetUnmatchedJournalLinesAction)->execute($bankReconciliation, $search, $this->resolveBranchScope(null));

        return response()->json(['data' => $lines]);
    }

    public function assignItemAccount(
        AssignBankReconciliationItemAccountRequest $request,
        BankReconciliation $bankReconciliation,
        int $item,
        AssignBankReconciliationItemAccountAction $action,
    ): JsonResponse {
        $bankItem = $action->execute($request, $bankReconciliation, $item);

        return response()->json(['data' => $bankItem]);
    }

    /**
     * @return array<int, string>
     */
    protected function resourceRelations(): array
    {
        return [
            'account',
            'fiscalYear',
            'items.account',
            'items.journalEntryLine.journalEntry',
            'completedBy',
            'creator',
        ];
    }

    protected function payloadReferences(): array
    {
        return [
            'journal_entry_line_id' => JournalEntryLine::class,
            'items.*.journal_entry_line_id' => JournalEntryLine::class,
        ];
    }
}

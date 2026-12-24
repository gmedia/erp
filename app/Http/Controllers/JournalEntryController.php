<?php

namespace App\Http\Controllers;

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\JournalEntries\ExportJournalEntriesAction;
use App\Actions\JournalEntries\IndexJournalEntriesAction;
use App\Actions\JournalEntries\ReverseJournalEntryAction;
use App\Actions\JournalEntries\UpdateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\JournalEntries\IndexJournalEntryRequest;
use App\Http\Requests\JournalEntries\ReverseJournalEntryRequest;
use App\Http\Requests\JournalEntries\StoreJournalEntryRequest;
use App\Http\Requests\JournalEntries\UpdateJournalEntryRequest;
use App\Http\Resources\JournalEntries\JournalEntryCollection;
use App\Http\Resources\JournalEntries\JournalEntryResource;
use App\Models\JournalEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class JournalEntryController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(IndexJournalEntryRequest $request, IndexJournalEntriesAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        $journalEntries = $action->execute($request, $this->activeCompanyId($request));

        return (new JournalEntryCollection($journalEntries))->response();
    }

    public function store(StoreJournalEntryRequest $request, CreateJournalEntryAction $action): JsonResponse
    {
        $data = $request->validated();

        // Gate branch attribution: a branch-scoped employee may only post into
        // their own branch. Users with `view_all_branches` keep the requested
        // branch (null = company-wide). Legacy admins (no employee branch) are
        // unscoped. This prevents a cross-branch financial-integrity hole.
        $data['branch_id'] = $this->resolveBranchScope(
            isset($data['branch_id']) ? (int) $data['branch_id'] : null,
        );

        $data['company_id'] = $this->activeCompanyId($request);
        // Tag proyek wajib satu cabang dengan operator yang dibatasi cabang (null = view_all_branches/tanpa cabang).
        $journalEntry = $action->execute($data, projectBranchId: $this->resolveBranchScope(null));

        return (new JournalEntryResource($journalEntry))
            ->response()
            ->setStatusCode(201);
    }

    public function show(JournalEntry $journalEntry): JsonResponse
    {
        $this->abortUnlessBranchInScope($journalEntry->branch_id);

        return (new JournalEntryResource($this->loadDetail($journalEntry)))->response();
    }

    public function update(
        UpdateJournalEntryRequest $request,
        JournalEntry $journalEntry,
        UpdateJournalEntryAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($journalEntry->branch_id);

        $journalEntry = $action->execute($journalEntry, $request->validated(), $this->resolveBranchScope(null));

        return (new JournalEntryResource($journalEntry))->response();
    }

    public function destroy(JournalEntry $journalEntry): JsonResponse
    {
        $this->abortUnlessBranchInScope($journalEntry->branch_id);

        DB::transaction(function () use ($journalEntry): void {
            $locked = JournalEntry::query()
                ->whereKey($journalEntry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'posted') {
                throw ApiErrorException::translated(
                    403,
                    'journal_entry.posted_cannot_be_deleted',
                    'journal_entry_api.posted_cannot_be_deleted',
                );
            }

            $locked->lines()->delete();
            $locked->delete();
        });

        return response()->json(null, 204);
    }

    public function reverse(
        ReverseJournalEntryRequest $request,
        JournalEntry $journalEntry,
        ReverseJournalEntryAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($journalEntry->branch_id);

        $reversal = $action->execute(
            $journalEntry,
            $request->validated('reversal_date'),
            $request->validated('reason'),
        );

        return (new JournalEntryResource($this->loadDetail($reversal)))
            ->response()
            ->setStatusCode(201);
    }

    public function export(IndexJournalEntryRequest $request, ExportJournalEntriesAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    private function loadDetail(JournalEntry $journalEntry): JournalEntry
    {
        $journalEntry->load([
            'lines.account',
            'lines.department',
            'fiscalYear',
            'branch',
            'createdBy',
            'postedBy',
            'reversal',
        ]);

        // Dokumen sumber lain tidak ikut dimuat; hanya jurnal asal dari jurnal pembalik.
        return $journalEntry->isReversal() ? $journalEntry->load('source') : $journalEntry;
    }
}

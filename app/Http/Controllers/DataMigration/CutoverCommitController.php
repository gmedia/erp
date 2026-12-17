<?php

namespace App\Http\Controllers\DataMigration;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\DataMigration\CommitCutoverRequest;
use App\Http\Requests\DataMigration\RollbackCutoverRequest;
use App\Http\Resources\DataMigration\MigrationBatchResource;
use App\Models\JournalEntry;
use App\Models\MigrationBatch;
use App\Services\DataMigration\CutoverCommitService;
use App\Services\DataMigration\CutoverRollbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * API commit & rollback cutover (T7A-PR4, #1600). URL publik batch memakai ULID; semua operasi dibatasi
 * perusahaan aktif. Logika berada di {@see CutoverCommitService} dan {@see CutoverRollbackService}.
 */
class CutoverCommitController extends Controller
{
    use ResolvesCompanyScope;

    public function commit(CommitCutoverRequest $request, CutoverCommitService $service): JsonResponse
    {
        $validated = $request->validated();
        $batchUlids = isset($validated['batch_ulids']) && is_array($validated['batch_ulids'])
            ? array_values(array_map(static fn (mixed $ulid): string => (string) $ulid, $validated['batch_ulids']))
            : null;
        $cutoverDate = isset($validated['cutover_date']) && is_string($validated['cutover_date'])
            ? $validated['cutover_date']
            : null;

        $result = $service->commitGroup(
            $this->activeCompanyId($request),
            $request->user()?->id,
            $batchUlids,
            $cutoverDate,
        );

        return $this->commitResponse($result);
    }

    public function commitBatch(
        Request $request,
        MigrationBatch $migrationBatch,
        CutoverCommitService $service,
    ): JsonResponse {
        $result = $service->commitMasterBatch($this->activeCompanyId($request), $request->user()?->id, $migrationBatch);

        return $this->commitResponse($result);
    }

    public function rollbackBatch(
        Request $request,
        MigrationBatch $migrationBatch,
        CutoverRollbackService $service,
    ): JsonResponse {
        $result = $service->rollback($this->activeCompanyId($request), $request->user()?->id, [$migrationBatch]);

        return $this->rollbackResponse($result);
    }

    public function rollbackGroup(RollbackCutoverRequest $request, CutoverRollbackService $service): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $batches = $this->resolveBatches($companyId, array_values(array_map(
            static fn (mixed $ulid): string => (string) $ulid,
            (array) $request->validated('batch_ulids'),
        )));

        $result = $service->rollback($companyId, $request->user()?->id, $batches);

        return $this->rollbackResponse($result);
    }

    /**
     * @param  array{
     *     group_ulid: string,
     *     job_batch_id: string|null,
     *     cutover_date: string,
     *     completed: bool,
     *     batches: list<MigrationBatch>,
     *     clearing_39900_summary: list<array<string, mixed>>,
     * }  $result
     */
    private function commitResponse(array $result): JsonResponse
    {
        return response()->json([
            'data' => [
                'group_ulid' => $result['group_ulid'],
                'job_batch_id' => $result['job_batch_id'],
                'cutover_date' => $result['cutover_date'],
                'status' => $result['completed'] ? MigrationBatch::STATUS_COMMITTED : MigrationBatch::STATUS_COMMITTING,
                'completed' => $result['completed'],
                'batches' => MigrationBatchResource::collection(collect($result['batches']))->resolve(),
                'clearing_39900_summary' => $result['clearing_39900_summary'],
            ],
        ], $result['completed'] ? 200 : 202);
    }

    /**
     * @param  array{
     *     batches: list<MigrationBatch>,
     *     reversal_journal_ids: list<int>,
     *     clearing_39900_net_by_branch: array<int, string>,
     * }  $result
     */
    private function rollbackResponse(array $result): JsonResponse
    {
        $journals = JournalEntry::query()
            ->whereIn('id', $result['reversal_journal_ids'])
            ->orderBy('id')
            ->get(['id', 'ulid', 'entry_number', 'reference', 'entry_date']);

        return response()->json([
            'data' => [
                'status' => MigrationBatch::STATUS_ROLLED_BACK,
                'batches' => MigrationBatchResource::collection(collect($result['batches']))->resolve(),
                'reversal_journals' => $journals->map(static fn (JournalEntry $journal): array => [
                    'id' => $journal->id,
                    'ulid' => $journal->ulid,
                    'entry_number' => $journal->entry_number,
                    'reference' => $journal->reference,
                    'entry_date' => $journal->entry_date->toDateString(),
                ])->values()->all(),
                'clearing_39900_net_by_branch' => $result['clearing_39900_net_by_branch'],
            ],
        ]);
    }

    /**
     * @param  list<string>  $ulids
     * @return list<MigrationBatch>
     */
    private function resolveBatches(int $companyId, array $ulids): array
    {
        $found = MigrationBatch::query()->whereIn('ulid', $ulids)->get()->keyBy('ulid');
        $missing = array_values(array_filter($ulids, static fn (string $ulid): bool => ! $found->has($ulid)));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'batch_ulids' => [__('data_migration.dry_run.batch_not_found', ['ulids' => implode(', ', $missing)])],
            ]);
        }

        $batches = [];

        foreach ($ulids as $ulid) {
            /** @var MigrationBatch $batch */
            $batch = $found->get($ulid);

            if ((int) $batch->company_id !== $companyId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }

            $batches[] = $batch;
        }

        return $batches;
    }
}

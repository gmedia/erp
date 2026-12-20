<?php

namespace App\Http\Controllers\DataMigration;

use App\Actions\DataMigration\CreateMigrationBatchAction;
use App\Actions\DataMigration\StageMigrationBatchAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\DataMigration\DryRunMigrationBatchRequest;
use App\Http\Requests\DataMigration\ReconcileCutoverDryRunRequest;
use App\Http\Requests\DataMigration\StageMigrationBatchRequest;
use App\Http\Requests\DataMigration\StoreMigrationBatchRequest;
use App\Http\Resources\DataMigration\MigrationBatchResource;
use App\Http\Resources\DataMigration\MigrationStagingRowResource;
use App\Models\Branch;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\Warehouse;
use App\Services\DataMigration\CutoverDryRunReconciliationService;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\DataMigration\MigrationTemplateExporter;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * API guided cutover migrasi data (T7A-PR2, #1588).
 *
 * URL publik batch memakai ULID (`{migrationBatch}` -> route key `ulid`).
 * Semua query dibatasi perusahaan aktif; record perusahaan lain ditolak
 * `403 company.scope_forbidden` oleh middleware {@see ResolvesCompanyScope}.
 */
class MigrationBatchController extends Controller
{
    use ResolvesCompanyScope;

    /**
     * @var list<string>
     */
    private const BATCH_RELATIONS = ['company:id,name', 'creator:id,name'];

    public function presets(MigrationPresetRegistry $registry): JsonResponse
    {
        return response()->json(['data' => $registry->catalog()]);
    }

    public function references(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $allowedBranchIds = app(BranchScopeResolver::class)->allowedBranchIds($request->user(), $companyId);
        $branches = [];
        $warehouses = [];

        if ($allowedBranchIds !== []) {
            $branches = $this->referenceBranches($companyId, $allowedBranchIds);
            $warehouses = $this->referenceWarehouses($companyId, $allowedBranchIds);
        }

        return response()->json([
            'data' => [
                'branches' => $branches,
                'warehouses' => $warehouses,
            ],
        ]);
    }

    public function downloadTemplateBundle(
        Request $request,
        string $sourceSystem,
        MigrationTemplateExporter $exporter,
    ): BinaryFileResponse {
        $format = $request->query->has('format')
            ? $request->query->get('format')
            : MigrationTemplateExporter::FORMAT_CSV;
        $sample = $request->query->has('sample')
            ? $request->query->get('sample')
            : false;
        $validated = Validator::make([
            'source_system' => $sourceSystem,
            'format' => $format,
            'sample' => $sample,
        ], [
            'source_system' => ['required', 'string', Rule::in(MigrationPresetRegistry::SOURCE_SYSTEMS)],
            'format' => ['required', 'string', Rule::in(MigrationTemplateExporter::FORMATS)],
            'sample' => ['boolean'],
        ])->validate();

        $format = is_string($validated['format'])
            ? $validated['format']
            : MigrationTemplateExporter::FORMAT_CSV;
        $sample = (bool) filter_var($validated['sample'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $filename = $exporter->bundleFilename($sourceSystem, $format);
        $zipPath = $exporter->exportBundle($sourceSystem, $format, $sample);

        return response()->download($zipPath, $filename, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    public function downloadTemplate(
        Request $request,
        string $sourceSystem,
        string $entityType,
        MigrationTemplateExporter $exporter,
    ): Response {
        $format = $request->query->has('format')
            ? $request->query->get('format')
            : MigrationTemplateExporter::FORMAT_CSV;
        $sample = $request->query->has('sample')
            ? $request->query->get('sample')
            : false;
        $validated = Validator::make([
            'source_system' => $sourceSystem,
            'entity_type' => $entityType,
            'format' => $format,
            'sample' => $sample,
        ], [
            'source_system' => ['required', 'string', Rule::in(MigrationPresetRegistry::SOURCE_SYSTEMS)],
            'entity_type' => ['required', 'string', Rule::in(MigrationPresetRegistry::ENTITY_TYPES)],
            'format' => ['required', 'string', Rule::in(MigrationTemplateExporter::FORMATS)],
            'sample' => ['boolean'],
        ])->validate();

        $format = is_string($validated['format'])
            ? $validated['format']
            : MigrationTemplateExporter::FORMAT_CSV;
        $sample = (bool) filter_var($validated['sample'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $export = $exporter->export($sourceSystem, $entityType, $format, $sample);

        return response($export['body'], 200, [
            'Content-Type' => $export['content_type'],
            'Content-Disposition' => 'attachment; filename="' . $export['filename'] . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = $this->stringParam($request, 'q');

        if ($search === '') {
            $search = $this->stringParam($request, 'search');
        }

        $term = '%' . addcslashes($search, '%_\\') . '%';

        $batches = MigrationBatch::query()
            ->with(self::BATCH_RELATIONS)
            ->withCount('stagingRows')
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when(
                $this->stringParam($request, 'status') !== '',
                fn (Builder $query) => $query->where('status', $this->stringParam($request, 'status')),
            )
            ->when(
                $this->stringParam($request, 'source_system') !== '',
                fn (Builder $query) => $query->where('source_system', $this->stringParam($request, 'source_system')),
            )
            ->when(
                $this->stringParam($request, 'entity_type') !== '',
                fn (Builder $query) => $query->where('entity_type', $this->stringParam($request, 'entity_type')),
            )
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', $term))
            ->orderByDesc('id')
            ->paginate($perPage);

        return MigrationBatchResource::collection($batches)->response();
    }

    public function store(StoreMigrationBatchRequest $request, CreateMigrationBatchAction $action): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $batch = $action->execute($companyId, $request->user()?->id, $request->validated());

        return $this->present($batch, 201);
    }

    public function show(MigrationBatch $migrationBatch): JsonResponse
    {
        return $this->present($migrationBatch);
    }

    public function stage(
        StageMigrationBatchRequest $request,
        MigrationBatch $migrationBatch,
        StageMigrationBatchAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $mapping = array_key_exists('column_mapping', $validated)
            ? (is_array($validated['column_mapping']) ? $validated['column_mapping'] : [])
            : null;
        $entityType = isset($validated['entity_type']) && is_string($validated['entity_type'])
            ? $validated['entity_type']
            : null;
        $sourceSystem = isset($validated['source_system']) && is_string($validated['source_system'])
            ? $validated['source_system']
            : null;

        $batch = $action->execute($migrationBatch, $mapping, $entityType, $sourceSystem);

        return $this->present($batch);
    }

    public function dryRun(
        DryRunMigrationBatchRequest $request,
        MigrationBatch $migrationBatch,
        CutoverDryRunReconciliationService $service,
    ): JsonResponse {
        $cutoverDate = $request->validated('cutover_date');
        $report = $service->dryRunBatch(
            $migrationBatch,
            is_string($cutoverDate) && $cutoverDate !== '' ? $cutoverDate : null,
        );

        return response()->json(['data' => $report]);
    }

    public function reconcileDryRun(
        ReconcileCutoverDryRunRequest $request,
        CutoverDryRunReconciliationService $service,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);
        $validated = $request->validated();
        $batchUlids = null;

        if (isset($validated['batch_ulids']) && is_array($validated['batch_ulids'])) {
            $batchUlids = array_values(array_map(
                static fn (mixed $ulid): string => (string) $ulid,
                $validated['batch_ulids'],
            ));
        }

        $cutoverDate = isset($validated['cutover_date']) && is_string($validated['cutover_date'])
            ? $validated['cutover_date']
            : null;

        $report = $service->reconcile($companyId, $batchUlids, $cutoverDate);

        return response()->json(['data' => $report]);
    }

    public function rows(Request $request, MigrationBatch $migrationBatch): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $status = $this->stringParam($request, 'status');

        if ($status === '') {
            $status = $this->stringParam($request, 'validation_status');
        }

        $rows = MigrationStagingRow::query()
            ->where('migration_batch_id', $migrationBatch->id)
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when(
                in_array($status, MigrationStagingRow::STATUSES, true),
                fn (Builder $query) => $query->where('status', $status),
            )
            ->orderBy('row_number')
            ->orderBy('id')
            ->paginate($perPage);

        return MigrationStagingRowResource::collection($rows)->response();
    }

    private function present(MigrationBatch $batch, int $status = 200): JsonResponse
    {
        $batch->load(self::BATCH_RELATIONS)->loadCount('stagingRows');

        return (new MigrationBatchResource($batch))->response()->setStatusCode($status);
    }

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @param  list<int>  $allowedBranchIds
     * @return list<array{id: int, ulid: string, name: string}>
     */
    private function referenceBranches(int $companyId, array $allowedBranchIds): array
    {
        $query = Branch::query()
            ->whereIn('id', $allowedBranchIds)
            ->orderBy('id');
        CompanyQueryScope::apply($query, $companyId);

        return $query->get(['id', 'ulid', 'name'])
            ->map(static fn (Branch $branch): array => [
                'id' => (int) $branch->id,
                'ulid' => (string) $branch->ulid,
                'name' => (string) $branch->name,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $allowedBranchIds
     * @return list<array{
     *     id: int,
     *     ulid: string,
     *     code: string|null,
     *     name: string,
     *     branch_id: int|null
     * }>
     */
    private function referenceWarehouses(int $companyId, array $allowedBranchIds): array
    {
        $query = Warehouse::query()
            ->whereIn('branch_id', $allowedBranchIds)
            ->orderBy('id');
        CompanyQueryScope::apply($query, $companyId);

        return $query->get(['id', 'ulid', 'code', 'name', 'branch_id'])
            ->map(static fn (Warehouse $warehouse): array => [
                'id' => (int) $warehouse->id,
                'ulid' => (string) $warehouse->ulid,
                'code' => $warehouse->code !== null ? (string) $warehouse->code : null,
                'name' => (string) $warehouse->name,
                'branch_id' => $warehouse->branch_id !== null ? (int) $warehouse->branch_id : null,
            ])
            ->values()
            ->all();
    }
}

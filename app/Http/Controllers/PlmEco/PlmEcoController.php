<?php

namespace App\Http\Controllers\PlmEco;

use App\Actions\PlmEco\ApplyEngineeringChangeOrderAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\EngineeringChangeOrder;
use App\Models\EngineeringChangeOrderImpact;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * REST API PLM / Engineering Change Orders (T9B-PR5, #1677). Route key `ulid` (Rule 10).
 *
 * Terlingkup ke perusahaan aktif + cabang operator; record perusahaan/cabang lain ditolak
 * oleh middleware {@see ResolvesCompanyScope} / {@see ResolvesBranchScope}. Transisi versi
 * BOM atomik saat `apply` didelegasikan ke {@see ApplyEngineeringChangeOrderAction}.
 */
class PlmEcoController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    /**
     * @var list<string>
     */
    private const SORTABLE = ['eco_number', 'title', 'status', 'effective_date', 'created_at'];

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->resolveActiveCompany($request);
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? (string) $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $perPage = max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));
        $requestedBranchId = is_numeric($request->query('branch_id')) ? (int) $request->query('branch_id') : null;
        $branchId = $this->resolveBranch($requestedBranchId, $companyId);

        $query = EngineeringChangeOrder::query()
            ->where('company_id', $companyId)
            ->with($this->defaultRelations());

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $search = $request->query('search');
        if (is_string($search) && $search !== '') {
            $term = '%' . addcslashes($search, '%_\\') . '%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('eco_number', 'like', $term)->orWhere('title', 'like', $term);
            });
        }

        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $changeReason = $request->query('change_reason');
        if (is_string($changeReason) && $changeReason !== '') {
            $query->where('change_reason', $changeReason);
        }

        $bomHeaderId = $request->query('bom_header_id');
        if (is_numeric($bomHeaderId)) {
            $query->where('bom_header_id', (int) $bomHeaderId);
        }

        $ecos = $query
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($ecos->items())
                ->map(fn (EngineeringChangeOrder $eco): array => $this->present($eco))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $ecos->currentPage(),
                'last_page' => $ecos->lastPage(),
                'per_page' => $ecos->perPage(),
                'total' => $ecos->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = $this->resolveActiveCompany($request);

        $validated = $request->validate([
            'eco_number' => [
                'required',
                'string',
                'max:60',
                Rule::unique('engineering_change_orders', 'eco_number')->where('company_id', $companyId),
            ],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'bom_header_id' => ['required', 'integer', 'exists:bom_headers,id'],
            'source_bom_version_id' => ['nullable', 'integer', 'exists:bom_versions,id'],
            'target_bom_version_id' => ['required', 'integer', 'exists:bom_versions,id'],
            'title' => ['required', 'string', 'max:180'],
            'change_reason' => ['required', 'string', Rule::in(EngineeringChangeOrder::CHANGE_REASONS)],
            'impact_summary' => ['nullable', 'string'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'in_flight_wo_policy' => ['nullable', 'string', Rule::in(EngineeringChangeOrder::IN_FLIGHT_WO_POLICIES)],
        ]);

        $header = $this->resolveBomHeader($companyId, (int) $validated['bom_header_id']);
        $sourceVersionId = isset($validated['source_bom_version_id']) ? (int) $validated['source_bom_version_id'] : null;
        $targetVersionId = (int) $validated['target_bom_version_id'];
        $this->assertVersionsBelongToHeader($header, $sourceVersionId, $targetVersionId);
        $this->abortUnlessBranchInScope($header->branch_id !== null ? (int) $header->branch_id : null);

        $requestedBranchId = array_key_exists('branch_id', $validated)
            ? ($validated['branch_id'] !== null ? (int) $validated['branch_id'] : null)
            : ($header->branch_id !== null ? (int) $header->branch_id : null);
        $branchId = $this->resolveBranch($requestedBranchId, $companyId);

        $eco = EngineeringChangeOrder::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'eco_number' => (string) $validated['eco_number'],
            'bom_header_id' => $header->id,
            'source_bom_version_id' => $sourceVersionId,
            'target_bom_version_id' => $targetVersionId,
            'title' => (string) $validated['title'],
            'change_reason' => (string) $validated['change_reason'],
            'impact_summary' => isset($validated['impact_summary']) ? (string) $validated['impact_summary'] : null,
            'effective_date' => (string) $validated['effective_date'],
            'in_flight_wo_policy' => isset($validated['in_flight_wo_policy'])
                ? (string) $validated['in_flight_wo_policy']
                : EngineeringChangeOrder::POLICY_KEEP_SNAPSHOT,
            'status' => EngineeringChangeOrder::STATUS_DRAFT,
            'requested_by' => Auth::id(),
        ]);

        return $this->respond($eco->refresh()->load($this->defaultRelations()), 201);
    }

    public function show(Request $request, EngineeringChangeOrder $engineeringChangeOrder): JsonResponse
    {
        $this->ensureEcoInScope($request, $engineeringChangeOrder);

        return $this->respond($engineeringChangeOrder->load($this->showRelations()), 200, true);
    }

    public function update(Request $request, EngineeringChangeOrder $engineeringChangeOrder): JsonResponse
    {
        $companyId = $this->resolveActiveCompany($request);
        $this->ensureEcoInScope($request, $engineeringChangeOrder);
        $this->ensureDraft($engineeringChangeOrder);

        $validated = $request->validate([
            'eco_number' => [
                'sometimes',
                'required',
                'string',
                'max:60',
                Rule::unique('engineering_change_orders', 'eco_number')
                    ->where('company_id', $companyId)
                    ->ignore($engineeringChangeOrder->id),
            ],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'bom_header_id' => ['sometimes', 'required', 'integer', 'exists:bom_headers,id'],
            'source_bom_version_id' => ['sometimes', 'nullable', 'integer', 'exists:bom_versions,id'],
            'target_bom_version_id' => ['sometimes', 'required', 'integer', 'exists:bom_versions,id'],
            'title' => ['sometimes', 'required', 'string', 'max:180'],
            'change_reason' => ['sometimes', 'required', 'string', Rule::in(EngineeringChangeOrder::CHANGE_REASONS)],
            'impact_summary' => ['sometimes', 'nullable', 'string'],
            'effective_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'in_flight_wo_policy' => ['sometimes', 'required', 'string', Rule::in(EngineeringChangeOrder::IN_FLIGHT_WO_POLICIES)],
        ]);

        $headerId = isset($validated['bom_header_id'])
            ? (int) $validated['bom_header_id']
            : (int) $engineeringChangeOrder->bom_header_id;
        $header = $this->resolveBomHeader($companyId, $headerId);

        $sourceVersionId = array_key_exists('source_bom_version_id', $validated)
            ? ($validated['source_bom_version_id'] !== null ? (int) $validated['source_bom_version_id'] : null)
            : ($engineeringChangeOrder->source_bom_version_id !== null ? (int) $engineeringChangeOrder->source_bom_version_id : null);
        $targetVersionId = isset($validated['target_bom_version_id'])
            ? (int) $validated['target_bom_version_id']
            : (int) $engineeringChangeOrder->target_bom_version_id;
        $this->assertVersionsBelongToHeader($header, $sourceVersionId, $targetVersionId);
        $this->abortUnlessBranchInScope($header->branch_id !== null ? (int) $header->branch_id : null);

        $attributes = $validated;

        if (array_key_exists('branch_id', $attributes)) {
            $requestedBranchId = $attributes['branch_id'] !== null ? (int) $attributes['branch_id'] : null;
            $attributes['branch_id'] = $this->resolveBranch($requestedBranchId, $companyId);
        }

        if (array_key_exists('eco_number', $attributes)) {
            $attributes['eco_number'] = (string) $attributes['eco_number'];
        }

        if (array_key_exists('bom_header_id', $attributes)) {
            $attributes['bom_header_id'] = (int) $attributes['bom_header_id'];
        }

        if (array_key_exists('source_bom_version_id', $attributes)) {
            $attributes['source_bom_version_id'] = $attributes['source_bom_version_id'] !== null
                ? (int) $attributes['source_bom_version_id']
                : null;
        }

        if (array_key_exists('target_bom_version_id', $attributes)) {
            $attributes['target_bom_version_id'] = (int) $attributes['target_bom_version_id'];
        }

        if (array_key_exists('title', $attributes)) {
            $attributes['title'] = (string) $attributes['title'];
        }

        if (array_key_exists('change_reason', $attributes)) {
            $attributes['change_reason'] = (string) $attributes['change_reason'];
        }

        if (array_key_exists('impact_summary', $attributes)) {
            $attributes['impact_summary'] = $attributes['impact_summary'] !== null
                ? (string) $attributes['impact_summary']
                : null;
        }

        if (array_key_exists('effective_date', $attributes)) {
            $attributes['effective_date'] = (string) $attributes['effective_date'];
        }

        if (array_key_exists('in_flight_wo_policy', $attributes)) {
            $attributes['in_flight_wo_policy'] = (string) $attributes['in_flight_wo_policy'];
        }

        $userId = Auth::id() !== null ? (int) Auth::id() : null;

        if ($userId !== null) {
            $attributes['requested_by'] = $userId;
        }

        return DB::transaction(function () use ($engineeringChangeOrder, $attributes): JsonResponse {
            /** @var EngineeringChangeOrder $locked */
            $locked = EngineeringChangeOrder::query()->whereKey($engineeringChangeOrder->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);
            $locked->update($attributes);

            return $this->respond($locked->refresh()->load($this->defaultRelations()));
        });
    }

    public function destroy(Request $request, EngineeringChangeOrder $engineeringChangeOrder): JsonResponse
    {
        $this->ensureEcoInScope($request, $engineeringChangeOrder);

        return DB::transaction(function () use ($engineeringChangeOrder): JsonResponse {
            /** @var EngineeringChangeOrder $locked */
            $locked = EngineeringChangeOrder::query()->whereKey($engineeringChangeOrder->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);

            return $this->destroyModel($locked);
        });
    }

    public function submit(Request $request, EngineeringChangeOrder $engineeringChangeOrder): JsonResponse
    {
        $this->ensureEcoInScope($request, $engineeringChangeOrder);

        return DB::transaction(function () use ($engineeringChangeOrder): JsonResponse {
            /** @var EngineeringChangeOrder $locked */
            $locked = EngineeringChangeOrder::query()->whereKey($engineeringChangeOrder->id)->lockForUpdate()->firstOrFail();
            $this->ensureDraft($locked);

            $userId = Auth::id() !== null ? (int) Auth::id() : null;
            $attributes = ['status' => EngineeringChangeOrder::STATUS_SUBMITTED];

            if ($userId !== null) {
                $attributes['requested_by'] = $userId;
            }

            $locked->update($attributes);

            return $this->respond($locked->refresh()->load($this->defaultRelations()));
        });
    }

    public function approve(Request $request, EngineeringChangeOrder $engineeringChangeOrder): JsonResponse
    {
        $this->ensureEcoInScope($request, $engineeringChangeOrder);

        return DB::transaction(function () use ($engineeringChangeOrder): JsonResponse {
            /** @var EngineeringChangeOrder $locked */
            $locked = EngineeringChangeOrder::query()->whereKey($engineeringChangeOrder->id)->lockForUpdate()->firstOrFail();
            $this->ensureSubmitted($locked);

            $userId = Auth::id() !== null ? (int) Auth::id() : null;

            if ($userId !== null && $locked->requested_by !== null && (int) $locked->requested_by === $userId) {
                throw ApiErrorException::translated(403, 'approval.self_approval_forbidden', 'approval.self_approval_forbidden');
            }

            $locked->update([
                'status' => EngineeringChangeOrder::STATUS_APPROVED,
                'approved_by' => $userId,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            return $this->respond($locked->refresh()->load($this->defaultRelations()));
        });
    }

    public function reject(Request $request, EngineeringChangeOrder $engineeringChangeOrder): JsonResponse
    {
        $this->ensureEcoInScope($request, $engineeringChangeOrder);

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        return DB::transaction(function () use ($engineeringChangeOrder, $validated): JsonResponse {
            /** @var EngineeringChangeOrder $locked */
            $locked = EngineeringChangeOrder::query()->whereKey($engineeringChangeOrder->id)->lockForUpdate()->firstOrFail();
            $this->ensureSubmitted($locked);
            $locked->update([
                'status' => EngineeringChangeOrder::STATUS_REJECTED,
                'approved_by' => null,
                'approved_at' => null,
                'rejection_reason' => isset($validated['rejection_reason']) ? (string) $validated['rejection_reason'] : null,
            ]);

            return $this->respond($locked->refresh()->load($this->defaultRelations()));
        });
    }

    public function apply(
        Request $request,
        EngineeringChangeOrder $engineeringChangeOrder,
        ApplyEngineeringChangeOrderAction $action,
    ): JsonResponse {
        $this->ensureEcoInScope($request, $engineeringChangeOrder);

        $applied = $action->execute($engineeringChangeOrder);

        return $this->respond($applied->load($this->showRelations()), 200, true);
    }

    /**
     * @return array<int, string>
     */
    private function defaultRelations(): array
    {
        return [
            'bomHeader:id,ulid,company_id,branch_id,finished_product_id,code,name',
            'sourceVersion:id,ulid,bom_header_id,version_number,status,effective_from,effective_to',
            'targetVersion:id,ulid,bom_header_id,version_number,status,effective_from,effective_to',
            'requester:id,name',
            'approver:id,name',
        ];
    }

    /**
     * @return array<int, string>
     */
    private function showRelations(): array
    {
        return [
            ...$this->defaultRelations(),
            'impacts.productionOrder:id,ulid,order_number,status,product_id,branch_id',
        ];
    }

    private function resolveActiveCompany(Request $request): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($companyId === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $companyId;
    }

    private function resolveBranch(?int $requestedBranchId, int $companyId): ?int
    {
        return app(BranchScopeResolver::class)->resolve(Auth::user(), $requestedBranchId, companyId: $companyId);
    }

    private function resolveBomHeader(int $companyId, int $bomHeaderId): BomHeader
    {
        $header = BomHeader::query()->whereKey($bomHeaderId)->first();
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();

        if (
            $header === null
            || ($header->company_id !== null && (int) $header->company_id !== $companyId)
            || ($header->company_id === null && $companyId !== $defaultCompanyId)
        ) {
            throw ValidationException::withMessages([
                'bom_header_id' => __('plm_eco.invalid_reference', ['attribute' => 'bom_header_id']),
            ]);
        }

        return $header;
    }

    private function assertVersionsBelongToHeader(BomHeader $header, ?int $sourceVersionId, int $targetVersionId): void
    {
        if (
            $sourceVersionId !== null
            && ! BomVersion::query()->where('bom_header_id', $header->id)->whereKey($sourceVersionId)->exists()
        ) {
            throw ValidationException::withMessages([
                'source_bom_version_id' => __('plm_eco.invalid_reference', ['attribute' => 'source_bom_version_id']),
            ]);
        }

        if (! BomVersion::query()->where('bom_header_id', $header->id)->whereKey($targetVersionId)->exists()) {
            throw ValidationException::withMessages([
                'target_bom_version_id' => __('plm_eco.invalid_reference', ['attribute' => 'target_bom_version_id']),
            ]);
        }
    }

    private function ensureEcoInScope(Request $request, EngineeringChangeOrder $eco): void
    {
        $this->abortUnlessCompanyInScope($request, (int) $eco->company_id);
        $this->abortUnlessBranchInScope($eco->branch_id !== null ? (int) $eco->branch_id : null);
    }

    private function ensureDraft(EngineeringChangeOrder $eco): void
    {
        if ($eco->status !== EngineeringChangeOrder::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'plm_eco.not_draft', 'plm_eco.not_draft');
        }
    }

    private function ensureSubmitted(EngineeringChangeOrder $eco): void
    {
        if ($eco->status !== EngineeringChangeOrder::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'status' => __('plm_eco.invalid_status'),
            ]);
        }
    }

    private function respond(EngineeringChangeOrder $eco, int $status = 200, bool $withDiff = false): JsonResponse
    {
        return response()->json(['data' => $this->present($eco, $withDiff)], $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(EngineeringChangeOrder $eco, bool $withDiff = false): array
    {
        $eco->loadMissing($this->defaultRelations());

        $impacts = [];

        if ($eco->relationLoaded('impacts')) {
            $allowedBranchId = $this->resolveBranchScope(null);
            $impacts = $eco->impacts
                ->filter(function (EngineeringChangeOrderImpact $impact) use ($allowedBranchId): bool {
                    $order = $impact->productionOrder;

                    return $order !== null
                        && ($allowedBranchId === null || (int) $order->branch_id === $allowedBranchId);
                })
                ->map(fn (EngineeringChangeOrderImpact $impact): array => [
                    'id' => $impact->id,
                    'ulid' => $impact->ulid,
                    'production_order_id' => $impact->production_order_id,
                    'disposition' => $impact->disposition,
                    'notes' => $impact->notes,
                    'production_order' => [
                        'id' => $impact->productionOrder->id,
                        'ulid' => $impact->productionOrder->ulid,
                        'order_number' => $impact->productionOrder->order_number,
                        'status' => $impact->productionOrder->status,
                        'product_id' => $impact->productionOrder->product_id,
                    ],
                ])
                ->values()
                ->all();
        }

        $payload = [
            'id' => $eco->id,
            'ulid' => $eco->ulid,
            'company_id' => $eco->company_id,
            'branch_id' => $eco->branch_id,
            'eco_number' => $eco->eco_number,
            'bom_header_id' => $eco->bom_header_id,
            'bom_header' => [
                'id' => $eco->bomHeader->id,
                'ulid' => $eco->bomHeader->ulid,
                'company_id' => $eco->bomHeader->company_id,
                'branch_id' => $eco->bomHeader->branch_id,
                'finished_product_id' => $eco->bomHeader->finished_product_id,
                'code' => $eco->bomHeader->code,
                'name' => $eco->bomHeader->name,
            ],
            'source_bom_version_id' => $eco->source_bom_version_id,
            'target_bom_version_id' => $eco->target_bom_version_id,
            'source_version' => $this->versionPayload($eco->sourceVersion),
            'target_version' => $this->versionPayload($eco->targetVersion),
            'title' => $eco->title,
            'change_reason' => $eco->change_reason,
            'impact_summary' => $eco->impact_summary,
            'effective_date' => $eco->effective_date->toDateString(),
            'in_flight_wo_policy' => $eco->in_flight_wo_policy,
            'status' => $eco->status,
            'requested_by' => $eco->requested_by,
            'approved_by' => $eco->approved_by,
            'applied_by' => $eco->applied_by,
            'approved_at' => $eco->approved_at?->toIso8601String(),
            'applied_at' => $eco->applied_at?->toIso8601String(),
            'rejection_reason' => $eco->rejection_reason,
            'created_at' => $eco->created_at?->toIso8601String(),
            'updated_at' => $eco->updated_at?->toIso8601String(),
            'impacts' => $impacts,
        ];

        if ($withDiff) {
            $diff = $this->bomDiff($eco->sourceVersion, $eco->targetVersion);
            $payload['diff'] = $diff;
            $payload['bom_diff'] = $diff;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function versionPayload(?BomVersion $version): ?array
    {
        if ($version === null) {
            return null;
        }

        return [
            'id' => $version->id,
            'ulid' => $version->ulid,
            'bom_header_id' => $version->bom_header_id,
            'version_number' => $version->version_number,
            'status' => $version->status,
            'effective_from' => $version->effective_from?->toDateString(),
            'effective_to' => $version->effective_to?->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function bomDiff(?BomVersion $source, ?BomVersion $target): array
    {
        $sourceLines = $source !== null
            ? BillOfMaterial::query()->where('bom_version_id', $source->id)->orderBy('sequence')->orderBy('id')->get()
            : collect();
        $targetLines = $target !== null
            ? BillOfMaterial::query()->where('bom_version_id', $target->id)->orderBy('sequence')->orderBy('id')->get()
            : collect();

        $sourceByMaterial = $sourceLines->keyBy('raw_material_id');
        $targetByMaterial = $targetLines->keyBy('raw_material_id');

        $added = [];
        $removed = [];
        $changed = [];
        $unchanged = [];

        foreach ($targetByMaterial as $materialId => $targetLine) {
            if (! $sourceByMaterial->has($materialId)) {
                $added[] = $this->linePayload($targetLine);

                continue;
            }

            $sourceLine = $sourceByMaterial->get($materialId);

            if ($this->lineChanged($sourceLine, $targetLine)) {
                $changed[] = [
                    'raw_material_id' => (int) $materialId,
                    'from' => $this->linePayload($sourceLine),
                    'to' => $this->linePayload($targetLine),
                ];

                continue;
            }

            $unchanged[] = $this->linePayload($targetLine);
        }

        foreach ($sourceByMaterial as $materialId => $sourceLine) {
            if (! $targetByMaterial->has($materialId)) {
                $removed[] = $this->linePayload($sourceLine);
            }
        }

        return [
            'source_bom_version_id' => $source?->id,
            'target_bom_version_id' => $target?->id,
            'added' => $added,
            'removed' => $removed,
            'changed' => $changed,
            'unchanged' => $unchanged,
        ];
    }

    private function lineChanged(BillOfMaterial $source, BillOfMaterial $target): bool
    {
        return (string) $source->quantity !== (string) $target->quantity
            || (string) $source->waste_percentage !== (string) $target->waste_percentage
            || (int) $source->unit_id !== (int) $target->unit_id
            || (int) $source->sequence !== (int) $target->sequence
            || (string) ($source->notes ?? '') !== (string) ($target->notes ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function linePayload(BillOfMaterial $line): array
    {
        return [
            'id' => $line->id,
            'raw_material_id' => (int) $line->raw_material_id,
            'quantity' => (string) $line->quantity,
            'waste_percentage' => (string) $line->waste_percentage,
            'unit_id' => (int) $line->unit_id,
            'sequence' => (int) $line->sequence,
            'notes' => $line->notes,
        ];
    }
}

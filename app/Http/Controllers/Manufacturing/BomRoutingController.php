<?php

namespace App\Http\Controllers\Manufacturing;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Manufacturing\SaveBomRoutingRequest;
use App\Http\Resources\Manufacturing\BomRoutingResource;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\WorkCenter;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Routing BOM (Track 6B, T6B-PR1, #1332). Rute memakai ULID; data dibatasi perusahaan aktif.
 *
 * Operasi routing disinkronkan secara atomik di dalam transaksi dengan row lock deterministik
 * (work center berdasarkan id menaik) untuk mencegah deadlock dan duplikasi `sequence`.
 */
class BomRoutingController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'bill_of_material_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'is_active' => ['bail', 'nullable', 'in:0,1,true,false'],
            'is_default' => ['bail', 'nullable', 'in:0,1,true,false'],
            'per_page' => ['bail', 'nullable', 'integer'],
        ]);

        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $activeCompanyId = $this->activeCompanyId($request);
        $scopedBranchId = $this->resolveBranchScope(null);
        $search = $request->input('search');

        $routings = BomRouting::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $activeCompanyId))
            ->with(BomRouting::RESOURCE_RELATIONS)
            // Isolasi cabang lewat header BOM (routing -> baris -> versi -> header); `branch_id` null = BOM bersama.
            ->when($scopedBranchId !== null, fn ($query) => $query->whereHas(
                'billOfMaterial.version.header',
                fn ($header) => $header->where(fn ($inner) => $inner->where('branch_id', $scopedBranchId)->orWhereNull('branch_id')),
            ))
            ->when($request->filled('bill_of_material_id'), fn ($query) => $query->where('bill_of_material_id', (int) $request->input('bill_of_material_id')))
            ->when($request->filled('is_active'), fn ($query) => $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN)))
            ->when($request->filled('is_default'), fn ($query) => $query->where('is_default', filter_var($request->input('is_default'), FILTER_VALIDATE_BOOLEAN)))
            ->when(is_string($search) && $search !== '', function ($query) use ($search) {
                $like = '%' . addcslashes($search, '%_\\') . '%';

                $query->where(fn ($inner) => $inner->where('code', 'like', $like)->orWhere('name', 'like', $like));
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return BomRoutingResource::collection($routings)->response();
    }

    public function show(Request $request, BomRouting $bomRouting): JsonResponse
    {
        $this->ensureInScope($request, $bomRouting);

        return $this->present($bomRouting);
    }

    public function store(Request $request): JsonResponse
    {
        $activeCompanyId = $this->activeCompanyId($request);
        $scopedBranchId = $this->resolveBranchScope(null);
        $data = SaveBomRoutingRequest::validate($request, null, $activeCompanyId, $scopedBranchId);

        $routing = DB::transaction(function () use ($data, $activeCompanyId): BomRouting {
            $this->lockWorkCenters($data['operations']);

            $routing = BomRouting::query()->create([
                'company_id' => $activeCompanyId,
                'bill_of_material_id' => (int) $data['bill_of_material_id'],
                'code' => $data['code'],
                'name' => $data['name'],
                'is_default' => (bool) ($data['is_default'] ?? false),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'notes' => $data['notes'] ?? null,
            ]);

            $this->syncOperations($routing, $data['operations']);

            return $routing;
        });

        return $this->present($routing, 201);
    }

    public function update(Request $request, BomRouting $bomRouting): JsonResponse
    {
        $this->ensureInScope($request, $bomRouting);

        $companyId = (int) $bomRouting->company_id;
        $scopedBranchId = $this->resolveBranchScope(null);
        $data = SaveBomRoutingRequest::validate($request, $bomRouting, $companyId, $scopedBranchId);

        DB::transaction(function () use ($bomRouting, $data): void {
            /** @var BomRouting $locked */
            $locked = BomRouting::query()->lockForUpdate()->findOrFail($bomRouting->id);

            if (array_key_exists('operations', $data)) {
                $this->lockWorkCenters($data['operations']);
            }

            $locked->update(array_diff_key($data, ['operations' => true]));

            if (array_key_exists('operations', $data)) {
                $locked->operations()->delete();
                $this->syncOperations($locked, $data['operations']);
            }

            $bomRouting->setRawAttributes($locked->getAttributes(), true);
        });

        return $this->present($bomRouting);
    }

    public function destroy(Request $request, BomRouting $bomRouting): JsonResponse
    {
        $this->ensureInScope($request, $bomRouting);

        return $this->destroyModel($bomRouting);
    }

    /**
     * Sembunyikan keberadaan record perusahaan lain (404) alih-alih 403 (anti-oracle lintas perusahaan).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Kunci work center yang direferensikan dengan urutan id menaik (deterministik, cegah deadlock).
     *
     * @param  array<int, array<string, mixed>>  $operations
     */
    private function lockWorkCenters(array $operations): void
    {
        $ids = array_values(array_unique(array_map(
            fn (array $operation): int => (int) $operation['work_center_id'],
            $operations,
        )));

        WorkCenter::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     */
    private function syncOperations(BomRouting $routing, array $operations): void
    {
        foreach ($operations as $operation) {
            BomRoutingOperation::query()->create([
                'bom_routing_id' => $routing->id,
                'sequence' => (int) $operation['sequence'],
                'work_center_id' => (int) $operation['work_center_id'],
                'operation_name' => $operation['operation_name'],
                'setup_minutes' => $operation['setup_minutes'] ?? '0',
                'run_minutes_per_unit' => $operation['run_minutes_per_unit'] ?? '0',
                'notes' => $operation['notes'] ?? null,
            ]);
        }
    }

    /**
     * Cakupan perusahaan + cabang header BOM. Ketidakcocokan menjadi 404 seragam (anti-oracle).
     * `branch_id` header null = BOM bersama, tetap terbaca cabang mana pun.
     */
    private function ensureInScope(Request $request, BomRouting $routing): void
    {
        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);
        $recordCompanyId = (int) $routing->company_id;

        if ($activeCompanyId !== null && $recordCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId === null) {
            return;
        }

        $headerBranchId = $routing->billOfMaterial->version->header->branch_id;

        if ($headerBranchId !== null && (int) $headerBranchId !== $scopedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function present(BomRouting $routing, int $status = 200): JsonResponse
    {
        $routing->refresh()->load(BomRouting::RESOURCE_RELATIONS);

        return (new BomRoutingResource($routing))->response()->setStatusCode($status);
    }
}

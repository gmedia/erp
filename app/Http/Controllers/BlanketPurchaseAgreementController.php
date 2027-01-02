<?php

namespace App\Http\Controllers;

use App\Actions\BlanketAgreements\ActivateBlanketAgreementAction;
use App\Actions\BlanketAgreements\CloseBlanketAgreementAction;
use App\Actions\BlanketAgreements\CreateBlanketPurchaseAgreementAction;
use App\Actions\BlanketAgreements\DeleteBlanketAgreementAction;
use App\Actions\BlanketAgreements\IndexBlanketAgreementsAction;
use App\Actions\BlanketAgreements\ReleaseBlanketAgreementAction;
use App\Actions\BlanketAgreements\UpdateBlanketPurchaseAgreementAction;
use App\Http\Controllers\Concerns\AssertsBranchReferenceScope;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\BlanketAgreements\CloseBlanketAgreementRequest;
use App\Http\Requests\BlanketAgreements\IndexBlanketAgreementRequest;
use App\Http\Requests\BlanketAgreements\ReleaseBlanketAgreementRequest;
use App\Http\Requests\BlanketAgreements\StoreBlanketAgreementRequest;
use App\Http\Requests\BlanketAgreements\UpdateBlanketAgreementRequest;
use App\Http\Resources\BlanketAgreements\BlanketPurchaseAgreementReleaseResource;
use App\Http\Resources\BlanketAgreements\BlanketPurchaseAgreementResource;
use App\Models\BlanketPurchaseAgreement;
use App\Models\Product;
use App\Models\Supplier;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API Blanket Purchase Agreements / Blanket PO & Supplier Contracts (#2304).
 *
 * Record perusahaan lain ditolak 403 `company.scope_forbidden` sebelum validasi; record
 * cabang lain 404. URL publik memakai ULID (Rule 10).
 */
class BlanketPurchaseAgreementController extends Controller
{
    use AssertsBranchReferenceScope;
    use EnforcesBranchRecordScope;
    use LoadsResourceRelations;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    public function index(IndexBlanketAgreementRequest $request, IndexBlanketAgreementsAction $action): JsonResponse
    {
        $agreements = $action->execute(
            $request,
            $this->activeCompanyId($request),
            $this->resolveBranchFromRequest($request),
        );

        return BlanketPurchaseAgreementResource::collection($agreements)->response();
    }

    public function store(
        StoreBlanketAgreementRequest $request,
        CreateBlanketPurchaseAgreementAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);

        $agreement = $action->execute($validated, $this->activeCompanyId($request), $request->user()?->id);

        return (new BlanketPurchaseAgreementResource($this->loadResourceRelations($agreement)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(BlanketPurchaseAgreement $blanketAgreement): JsonResponse
    {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);

        return (new BlanketPurchaseAgreementResource($this->loadResourceRelations($blanketAgreement)))->response();
    }

    public function update(
        UpdateBlanketAgreementRequest $request,
        BlanketPurchaseAgreement $blanketAgreement,
        UpdateBlanketPurchaseAgreementAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $agreement = $action->execute($blanketAgreement, $validated, $request->user()?->id);

        return (new BlanketPurchaseAgreementResource($this->loadResourceRelations($agreement)))->response();
    }

    public function destroy(
        BlanketPurchaseAgreement $blanketAgreement,
        DeleteBlanketAgreementAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);
        $action->execute($blanketAgreement);

        return response()->json(null, 204);
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensurePayloadInBranchScope($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    public function activate(
        BlanketPurchaseAgreement $blanketAgreement,
        ActivateBlanketAgreementAction $action,
        Request $request,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);

        $agreement = $action->execute($blanketAgreement, $request->user()?->id);

        return (new BlanketPurchaseAgreementResource($this->loadResourceRelations($agreement)))->response();
    }

    public function release(
        ReleaseBlanketAgreementRequest $request,
        BlanketPurchaseAgreement $blanketAgreement,
        ReleaseBlanketAgreementAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);

        $validated = $request->validated();
        $this->ensureWarehouseInAllowedBranch($validated['warehouse_id'] ?? null, $this->resolveBranchScope(null));

        $release = $action->execute(
            $blanketAgreement,
            $validated,
            $this->activeCompanyId($request),
            $request->user()?->id,
        );
        $release->loadMissing('releaser');
        $agreement = $this->loadResourceRelations($blanketAgreement->refresh());

        return (new BlanketPurchaseAgreementReleaseResource($release))
            ->additional([
                'agreement' => (new BlanketPurchaseAgreementResource($agreement))->resolve($request),
            ])
            ->response()
            ->setStatusCode(201);
    }

    public function close(
        CloseBlanketAgreementRequest $request,
        BlanketPurchaseAgreement $blanketAgreement,
        CloseBlanketAgreementAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);

        $agreement = $action->execute(
            $blanketAgreement,
            (string) $request->validated('reason'),
            $request->user()?->id,
        );

        return (new BlanketPurchaseAgreementResource($this->loadResourceRelations($agreement)))->response();
    }

    public function releases(Request $request, BlanketPurchaseAgreement $blanketAgreement): JsonResponse
    {
        $this->abortUnlessBranchInScope($blanketAgreement->branch_id);

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $releases = $blanketAgreement->releases()
            ->with(['purchaseOrder', 'releaser'])
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return BlanketPurchaseAgreementReleaseResource::collection($releases)->response();
    }

    protected function resourceRelations(): array
    {
        return ['supplier', 'branch', 'creator', 'updater', 'items.product', 'items.unit'];
    }

    protected function payloadReferences(): array
    {
        return [
            'supplier_id' => Supplier::class,
            'items.*.product_id' => Product::class,
        ];
    }

    private function ensurePayloadInBranchScope(Request $request): void
    {
        $branchId = $this->resolveBranchScope(null);

        if ($branchId === null) {
            return;
        }

        $payload = $request->all();

        $this->assertReferenceInBranchScope($payload['supplier_id'] ?? null, Supplier::class, $branchId);

        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (is_array($item)) {
                $this->assertReferenceInBranchScope($item['product_id'] ?? null, Product::class, $branchId);
            }
        }
    }
}

<?php

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Marketplace\StoreMarketplaceProductMappingRequest;
use App\Http\Requests\Marketplace\UpdateMarketplaceProductMappingRequest;
use App\Http\Resources\Marketplace\MarketplaceProductMappingResource;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pemetaan produk marketplace (T6C-MKT-PR3, #1462). URL publik memakai ULID
 * `{connection}` dan `{mapping}`; pemetaan wajib milik koneksi pada URL.
 */
class MarketplaceProductMappingController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * @var list<string>
     */
    private const RELATIONS = ['product:id,ulid,name,code'];

    public function index(Request $request, MarketplaceConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $search = $request->input('q');

        if (! is_string($search) || trim($search) === '') {
            $search = $request->input('search');
        }

        $search = is_string($search) ? trim($search) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $isActive = $request->input('is_active');
        $productId = $request->input('product_id');

        $mappings = MarketplaceProductMapping::query()
            ->where('marketplace_connection_id', $connection->getKey())
            ->with(self::RELATIONS)
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $sub) use ($term): void {
                $sub->where('external_product_id', 'like', $term)
                    ->orWhere('external_sku', 'like', $term)
                    ->orWhereHas('product', fn (Builder $productQuery) => $productQuery
                        ->where('name', 'like', $term)
                        ->orWhere('code', 'like', $term));
            }))
            ->when(is_numeric($productId), fn (Builder $query) => $query->where('product_id', (int) $productId))
            ->when($isActive !== null && $isActive !== '', function (Builder $query) use ($isActive): void {
                if ($isActive === true || $isActive === 1 || $isActive === '1' || $isActive === 'true') {
                    $query->where('is_active', true);
                } elseif ($isActive === false || $isActive === 0 || $isActive === '0' || $isActive === 'false') {
                    $query->where('is_active', false);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->orderByDesc('id')
            ->paginate($perPage);

        return MarketplaceProductMappingResource::collection($mappings)->response();
    }

    public function store(StoreMarketplaceProductMappingRequest $request, MarketplaceConnection $connection): JsonResponse
    {
        $validated = $request->validated();

        $mapping = $connection->productMappings()->create([
            'product_id' => (int) $validated['product_id'],
            'external_product_id' => (string) $validated['external_product_id'],
            'external_sku' => is_string($validated['external_sku'] ?? null) ? $validated['external_sku'] : null,
            'safety_buffer_qty' => $validated['safety_buffer_qty'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return $this->present($mapping, 201);
    }

    public function update(
        UpdateMarketplaceProductMappingRequest $request,
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
    ): JsonResponse {
        $this->assertMappingBelongsToConnection($connection, $mapping);
        $validated = $request->validated();

        if (array_key_exists('product_id', $validated)) {
            $validated['product_id'] = (int) $validated['product_id'];
        }

        if (array_key_exists('safety_buffer_qty', $validated) && $validated['safety_buffer_qty'] !== null) {
            $validated['safety_buffer_qty'] = (string) $validated['safety_buffer_qty'];
        }

        $mapping->update($validated);

        return $this->present($mapping);
    }

    public function destroy(MarketplaceConnection $connection, MarketplaceProductMapping $mapping): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));
        $this->assertMappingBelongsToConnection($connection, $mapping);

        return $this->destroyModel($mapping);
    }

    private function assertMappingBelongsToConnection(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
    ): void {
        if ((int) $mapping->marketplace_connection_id !== (int) $connection->getKey()) {
            throw new NotFoundHttpException;
        }
    }

    private function present(MarketplaceProductMapping $mapping, int $status = 200): JsonResponse
    {
        $mapping->load(self::RELATIONS);

        return (new MarketplaceProductMappingResource($mapping))->response()->setStatusCode($status);
    }
}

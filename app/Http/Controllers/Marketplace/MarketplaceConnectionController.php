<?php

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Marketplace\SaveMarketplaceConnectionRequest;
use App\Http\Resources\Marketplace\MarketplaceConnectionResource;
use App\Models\MarketplaceConnection;
use App\Services\Marketplace\MarketplaceAdapterManager;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Manajemen koneksi marketplace (T6C-MKT-PR3, #1462). URL publik memakai `ulid`.
 *
 * Kredensial dan `webhook_secret` bersifat write-only: diterima saat create/update,
 * kosong berarti tidak berubah, dan tidak pernah dikembalikan resource.
 */
class MarketplaceConnectionController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * @var list<string>
     */
    private const RELATIONS = ['company:id,name', 'branch:id,name'];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);

        $search = $this->stringParam($request, 'q');

        if ($search === '') {
            $search = $this->stringParam($request, 'search');
        }

        $term = '%' . addcslashes($search, '%_\\') . '%';
        $provider = $this->stringParam($request, 'provider');
        $isActive = $request->input('is_active');

        $connections = MarketplaceConnection::query()
            ->with(self::RELATIONS)
            ->withCount(['productMappings', 'syncLogs'])
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $scopedBranchId))
            ->when($provider !== '', fn (Builder $query) => $query->where('provider', $provider))
            ->when($isActive !== null && $isActive !== '', function (Builder $query) use ($isActive): void {
                if ($isActive === true || $isActive === 1 || $isActive === '1' || $isActive === 'true') {
                    $query->where('is_active', true);
                } elseif ($isActive === false || $isActive === 0 || $isActive === '0' || $isActive === 'false') {
                    $query->where('is_active', false);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', $term))
            ->orderByDesc('id')
            ->paginate($perPage);

        return MarketplaceConnectionResource::collection($connections)->response();
    }

    public function show(MarketplaceConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        return $this->present($connection);
    }

    public function store(SaveMarketplaceConnectionRequest $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $validated = $request->validated();
        $requestedBranchId = $validated['branch_id'] ?? null;
        $branchId = $this->resolveBranchScope(
            is_int($requestedBranchId) && $requestedBranchId > 0 ? $requestedBranchId : null,
        );

        if ($branchId !== null) {
            $this->abortUnlessBranchInActiveCompany($request, $branchId);
        }

        $connection = MarketplaceConnection::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'provider' => (string) $validated['provider'],
            'name' => (string) $validated['name'],
            'credentials' => $this->cleanCredentials($validated['credentials'] ?? null),
            'webhook_secret' => $this->cleanSecret($validated['webhook_secret'] ?? null),
            'config' => is_array($validated['config'] ?? null) ? $validated['config'] : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return $this->present($connection, 201);
    }

    public function update(SaveMarketplaceConnectionRequest $request, MarketplaceConnection $connection): JsonResponse
    {
        $validated = $request->validated();

        if (array_key_exists('branch_id', $validated)) {
            if ($this->resolveBranchScope(null) !== null) {
                unset($validated['branch_id']);
            } elseif ($validated['branch_id'] !== null) {
                $validated['branch_id'] = $this->resolveBranchScope((int) $validated['branch_id']);
            }
        }

        if (array_key_exists('credentials', $validated)) {
            $incoming = $this->cleanCredentials($validated['credentials']);

            if ($incoming !== null) {
                $existing = is_array($connection->credentials) ? $connection->credentials : [];
                $validated['credentials'] = array_replace($existing, $incoming);
            } else {
                unset($validated['credentials']);
            }
        }

        if (array_key_exists('webhook_secret', $validated)) {
            $secret = $this->cleanSecret($validated['webhook_secret']);

            if ($secret !== null) {
                $validated['webhook_secret'] = $secret;
            } else {
                unset($validated['webhook_secret']);
            }
        }

        if (array_key_exists('config', $validated) && ! is_array($validated['config'])) {
            $validated['config'] = null;
        }

        $connection->update($validated);

        return $this->present($connection);
    }

    public function destroy(MarketplaceConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        return $this->destroyModel($connection);
    }

    public function testConnection(MarketplaceConnection $connection, MarketplaceAdapterManager $manager): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        $connected = false;

        if ($connection->is_active) {
            try {
                $connected = $manager->forConnection($connection)->testConnection($connection);
            } catch (Throwable) {
                $connected = false;
            }
        }

        return response()->json(['data' => ['connected' => $connected]]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cleanCredentials(mixed $credentials): ?array
    {
        if (! is_array($credentials)) {
            return null;
        }

        $cleaned = [];

        foreach ($credentials as $key => $value) {
            if (is_string($value)) {
                $trimmed = trim($value);

                if ($trimmed === '') {
                    continue;
                }

                $cleaned[$key] = $trimmed;

                continue;
            }

            if ($value === null) {
                continue;
            }

            $cleaned[$key] = $value;
        }

        return $cleaned === [] ? null : $cleaned;
    }

    private function cleanSecret(mixed $secret): ?string
    {
        if (! is_string($secret)) {
            return null;
        }

        $trimmed = trim($secret);

        return $trimmed === '' ? null : $trimmed;
    }

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function present(MarketplaceConnection $connection, int $status = 200): JsonResponse
    {
        $connection->load(self::RELATIONS)->loadCount(['productMappings', 'syncLogs']);

        return (new MarketplaceConnectionResource($connection))->response()->setStatusCode($status);
    }
}

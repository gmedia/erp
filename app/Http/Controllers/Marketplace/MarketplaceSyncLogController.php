<?php

namespace App\Http\Controllers\Marketplace;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\Marketplace\MarketplaceSyncLogResource;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceSyncLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Log sinkronisasi marketplace (T6C-MKT-PR3, #1462).
 *
 * Filter: `direction`, `status`, `entity_type`, `date_from`, `date_to`; paginasi standar.
 */
class MarketplaceSyncLogController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request, MarketplaceConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $direction = $request->input('direction');
        $status = $request->input('status');
        $entityType = $request->input('entity_type');
        $dateFrom = $this->dateFilter($request, 'date_from');
        $dateTo = $this->dateFilter($request, 'date_to');

        $logs = MarketplaceSyncLog::query()
            ->where('marketplace_connection_id', $connection->getKey())
            ->when(
                is_string($direction) && in_array($direction, MarketplaceSyncLog::DIRECTIONS, true),
                fn (Builder $query) => $query->where('direction', $direction),
            )
            ->when(
                is_string($status) && in_array($status, MarketplaceSyncLog::STATUSES, true),
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when(
                is_string($entityType) && trim($entityType) !== '',
                fn (Builder $query) => $query->where('entity_type', trim($entityType)),
            )
            ->when($dateFrom !== null, fn (Builder $query) => $query->whereDate('created_at', '>=', $dateFrom))
            ->when($dateTo !== null, fn (Builder $query) => $query->whereDate('created_at', '<=', $dateTo))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return MarketplaceSyncLogResource::collection($logs)->response();
    }

    private function dateFilter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 ? $value : null;
    }
}

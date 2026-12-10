<?php

namespace App\Http\Controllers\Pos\V1;

use App\Actions\Pos\SyncOfflinePosOrderAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\V1\Concerns\ResolvesPosResources;
use App\Http\Requests\Pos\V1\SyncPosOrdersRequest;
use App\Http\Resources\Pos\V1\PosOrderResource;
use App\Models\PosOrder;
use Illuminate\Http\JsonResponse;

/**
 * Sinkronisasi pesanan offline POS native (T6C-POS-PR8, #1259): batch transaksi lunas dan batch
 * open bill dari antrean Drift. Konteks perusahaan/cabang/gudang selalu dari terminal pada token;
 * respons 200 OK berisi ringkasan per pesanan (`synced`, `already_synced`, `late_period_review`,
 * `open_bill_synced`) agar klien dapat membersihkan antrean lokal tanpa kehilangan omzet.
 */
class PosOrderSyncController extends Controller
{
    use ResolvesPosResources;

    public function sync(SyncPosOrdersRequest $request, SyncOfflinePosOrderAction $action): JsonResponse
    {
        /** @var list<array<string, mixed>> $orders */
        $orders = $request->validated('orders');

        return $this->syncResponse(
            $action->execute($this->posTerminal($request), $orders, $request->user(), 'checkout'),
        );
    }

    public function syncOpenBills(SyncPosOrdersRequest $request, SyncOfflinePosOrderAction $action): JsonResponse
    {
        /** @var list<array<string, mixed>> $orders */
        $orders = $request->validated('orders');

        $normalized = array_map(
            static fn (array $order): array => array_merge($order, ['mode' => 'open_bill', 'payments' => []]),
            $orders,
        );

        return $this->syncResponse(
            $action->execute($this->posTerminal($request), $normalized, $request->user(), 'open_bill'),
        );
    }

    /**
     * @param  list<array{sync_outcome: string, order: PosOrder}>  $results
     */
    private function syncResponse(array $results): JsonResponse
    {
        return response()->json([
            'data' => array_map(static fn (array $result): array => [
                'sync_outcome' => $result['sync_outcome'],
                'order' => (new PosOrderResource($result['order']))->resolve(),
            ], $results),
        ]);
    }
}

<?php

namespace App\Http\Controllers\Wms;

use App\Actions\Wms\ExecuteWmsOfflineScanAction;
use App\Exceptions\ApiErrorException;
use App\Exceptions\WmsOfflineStockConflictException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Wms\WmsOfflineBatchScanRequest;
use App\Http\Requests\Wms\WmsOfflineScanRequest;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoint sinkronisasi pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * - `POST /api/wms/offline-scans`: satu operasi idempoten; 201 saat diterapkan, 200 saat
 *   replay, 409 `wms.offline_stock_conflict` saat stok fisik kurang.
 * - `POST /api/wms/offline-scans/batch`: memproses operasi independen per item dan
 *   mengembalikan ringkasan status per item (200/201/409/422) tanpa membatalkan item lain.
 */
class WmsOfflineScanController extends Controller
{
    use ResolvesCompanyScope;

    public function store(WmsOfflineScanRequest $request, ExecuteWmsOfflineScanAction $action): JsonResponse
    {
        $user = $this->currentUser();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->allowedBranchId($user, $companyId);
        $result = $action->execute($request->validated(), $user, $companyId, $allowedBranchId);

        return $this->respond($result);
    }

    public function batch(WmsOfflineBatchScanRequest $request, ExecuteWmsOfflineScanAction $action): JsonResponse
    {
        $user = $this->currentUser();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->allowedBranchId($user, $companyId);

        /** @var list<mixed> $operations */
        $operations = $request->validated('operations');
        $results = [];
        $summary = [
            'total' => count($operations),
            'applied' => 0,
            'replayed' => 0,
            'conflict' => 0,
            'failed' => 0,
        ];

        foreach ($operations as $operation) {
            if (! is_array($operation)) {
                $results[] = [
                    'client_operation_id' => null,
                    'status' => 422,
                    'outcome' => 'invalid',
                    'error_code' => 'validation.failed',
                    'message' => __('validation.array', ['attribute' => 'operation']),
                    'errors' => ['operation' => [__('validation.array', ['attribute' => 'operation'])]],
                    'idempotent_replay' => false,
                ];
                $summary['failed']++;

                continue;
            }

            $clientOperationId = is_scalar($operation['client_operation_id'] ?? null)
                ? (string) $operation['client_operation_id']
                : null;

            try {
                /** @var array<string, mixed> $validated */
                $validated = Validator::make(
                    $operation,
                    WmsOfflineScanRequest::operationRules(),
                )->validate();
            } catch (ValidationException $exception) {
                $results[] = [
                    'client_operation_id' => $clientOperationId,
                    'status' => 422,
                    'outcome' => 'invalid',
                    'error_code' => 'validation.failed',
                    'message' => $exception->getMessage(),
                    'errors' => $exception->errors(),
                    'idempotent_replay' => false,
                ];
                $summary['failed']++;

                continue;
            }

            try {
                $result = $action->execute($validated, $user, $companyId, $allowedBranchId);
            } catch (ValidationException $exception) {
                $results[] = [
                    'client_operation_id' => $clientOperationId,
                    'status' => 422,
                    'outcome' => 'invalid',
                    'error_code' => 'validation.failed',
                    'message' => $exception->getMessage(),
                    'errors' => $exception->errors(),
                    'idempotent_replay' => false,
                ];
                $summary['failed']++;

                continue;
            } catch (ApiErrorException $exception) {
                $results[] = [
                    'client_operation_id' => $clientOperationId,
                    'status' => $exception->getStatusCode(),
                    'outcome' => 'failed',
                    'error_code' => $exception->errorCode,
                    'code' => $exception->errorCode,
                    'message' => $exception->getMessage(),
                    'idempotent_replay' => false,
                ];
                $summary['failed']++;

                continue;
            } catch (NotFoundHttpException $exception) {
                $results[] = [
                    'client_operation_id' => $clientOperationId,
                    'status' => 404,
                    'outcome' => 'failed',
                    'error_code' => 'not_found',
                    'code' => 'not_found',
                    'message' => $exception->getMessage() !== '' ? $exception->getMessage() : __('Not found.'),
                    'idempotent_replay' => false,
                ];
                $summary['failed']++;

                continue;
            }

            if ($result['status'] === 'conflict') {
                $results[] = [
                    'client_operation_id' => $clientOperationId,
                    'status' => 409,
                    'outcome' => 'conflict',
                    'error_code' => $result['error_code'] ?? WmsOfflineStockConflictException::ERROR_CODE,
                    'code' => $result['error_code'] ?? WmsOfflineStockConflictException::ERROR_CODE,
                    'message' => $result['message'] ?? '',
                    'details' => $result['details'] ?? [],
                    'conflict' => $result['details'] ?? [],
                    'idempotent_replay' => (bool) $result['idempotent_replay'],
                ];
                $summary['conflict']++;

                continue;
            }

            $outcome = $result['idempotent_replay'] ? 'replayed' : 'applied';
            $results[] = [
                'client_operation_id' => $clientOperationId,
                'status' => (int) $result['http_status'],
                'outcome' => $outcome,
                'data' => $result['payload'] ?? [],
                'idempotent_replay' => (bool) $result['idempotent_replay'],
            ];
            $summary[$outcome]++;
        }

        return response()->json([
            'data' => $results,
            'results' => $results,
            'summary' => $summary,
        ]);
    }

    /**
     * @param  array{
     *     status: string,
     *     http_status: int,
     *     idempotent_replay: bool,
     *     payload?: array<string, mixed>,
     *     message?: string,
     *     error_code?: string,
     *     details?: array<string, mixed>
     * }  $result
     */
    private function respond(array $result): JsonResponse
    {
        if ($result['status'] === 'conflict') {
            throw new WmsOfflineStockConflictException(
                (string) ($result['message'] ?? __('wms_offline.offline_stock_conflict')),
                $result['details'] ?? [],
                (bool) $result['idempotent_replay'],
            );
        }

        return response()->json([
            'data' => $result['payload'] ?? [],
            'idempotent_replay' => (bool) $result['idempotent_replay'],
        ], (int) $result['http_status']);
    }

    /**
     * Payload scope ditangani Action dengan 422 terlokalisasi (`wms.offline_scan_scope_mismatch`)
     * agar gudang perusahaan lain dan gudang tidak ada menghasilkan respons seragam.
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // Intentionally empty. Payload scope is enforced by ExecuteWmsOfflineScanAction.
    }

    private function currentUser(): User
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return $user;
    }

    private function allowedBranchId(User $user, int $companyId): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            $user,
            null,
            companyId: $companyId,
        );
    }
}

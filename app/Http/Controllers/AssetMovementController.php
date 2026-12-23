<?php

namespace App\Http\Controllers;

use App\Actions\AccountingPosting\PostAssetDisposalJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\AssetMovements\ExportAssetMovementsAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Domain\AssetMovements\AssetMovementFilterService;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\AssetMovements\ExportAssetMovementRequest;
use App\Http\Requests\AssetMovements\StoreAssetMovementRequest;
use App\Http\Requests\AssetMovements\UpdateAssetMovementRequest;
use App\Http\Resources\AssetMovements\AssetMovementResource;
use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\AssetMovement;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Support\ExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssetMovementController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(
        private PostAssetDisposalJournalAction $postAssetDisposalJournal,
        private ReverseDocumentJournalAction $reverseDisposalJournal,
        private PromoteChunkedUploadAction $promote,
    ) {}

    public function index(Request $request, AssetMovementFilterService $filterService): AnonymousResourceCollection
    {
        $query = AssetMovement::with([
            'asset',
            'fromBranch',
            'toBranch',
            'fromLocation',
            'toLocation',
            'fromDepartment',
            'toDepartment',
            'fromEmployee',
            'toEmployee',
            'createdBy',
        ])
            ->forCompany($this->activeCompanyId($request))
            ->involvingBranch($this->resolveBranchFromRequest($request));

        if ($request->filled('search')) {
            $filterService->applySearch($query, $request->search, ['reference', 'notes', 'asset_name', 'asset_code']);
        } else {
            $filterService->applyAdvancedFilters($query, $request->all());
        }

        $filterService->applySorting(
            $query,
            $request->sort_by ?? 'moved_at',
            $request->sort_direction ?? 'desc',
            ['id', 'movement_type', 'moved_at', 'created_at']
        );

        $movements = $query->paginate($request->integer('per_page', 15));

        return AssetMovementResource::collection($movements);
    }

    public function store(StoreAssetMovementRequest $request): JsonResponse
    {
        // Token dokumen dipromosikan DI DALAM transaksi ini. Jika transaksi gagal,
        // PromoteChunkedUploadAction mengembalikan berkas ke temp dan token tetap
        // bisa dipakai ulang (#834, pola #826).
        return DB::transaction(function () use ($request) {
            $asset = Asset::whereKey($request->asset_id)->lockForUpdate()->firstOrFail();
            // Cabang asal mutasi adalah cabang aset; tujuannya boleh cabang lain.
            $this->abortUnlessBranchInScope($asset->branch_id);

            $this->assertMovementAllowed($asset, (string) $request->movement_type);

            $validated = $request->validated();
            $document = $this->promoteDocument($validated);
            unset($validated['document_upload_id']);

            $movement = AssetMovement::create([
                ...$validated,
                'from_branch_id' => $asset->branch_id,
                'from_location_id' => $asset->asset_location_id,
                'from_department_id' => $asset->department_id,
                'from_employee_id' => $asset->employee_id,
                'created_by' => Auth::id(),
                'document_path' => $document['path'] ?? null,
                'document_name' => $document['name'] ?? null,
                'status_before_disposal' => $request->movement_type === 'dispose' ? $asset->status : null,
            ]);

            // Update asset current state
            $asset->update([
                'branch_id' => $request->to_branch_id ?? $asset->branch_id,
                'asset_location_id' => $request->to_location_id ?? $asset->asset_location_id,
                'department_id' => $request->to_department_id ?? $asset->department_id,
                'employee_id' => $request->to_employee_id ?? $asset->employee_id,
                'status' => $request->movement_type === 'dispose' ? 'disposed' : $asset->status,
            ]);

            // Pelepasan tanpa hasil penjualan dijurnal pada tanggal pelepasan (#442).
            if ($request->movement_type === 'dispose') {
                $asset->refresh();
                $this->postAssetDisposalJournal->execute(
                    $asset,
                    Carbon::parse($movement->moved_at)->toDateString(),
                    $movement->sale_amount !== null ? (float) $movement->sale_amount : null,
                    $movement->sale_account_id,
                );
            }

            return response()->json([
                'message' => __('asset_api.movement_recorded'),
                'data' => new AssetMovementResource($movement->load([
                    'fromBranch', 'toBranch', 'fromLocation', 'toLocation',
                    'fromDepartment', 'toDepartment', 'fromEmployee', 'toEmployee', 'createdBy',
                ])),
            ], 201);
        });
    }

    public function show(AssetMovement $asset_movement): JsonResponse
    {
        $this->abortUnlessMovementInBranchScope($asset_movement);

        return response()->json([
            'data' => new AssetMovementResource($asset_movement->load([
                'asset', 'fromBranch', 'toBranch', 'fromLocation', 'toLocation',
                'fromDepartment', 'toDepartment', 'fromEmployee', 'toEmployee', 'createdBy',
            ])),
        ]);
    }

    public function update(UpdateAssetMovementRequest $request, AssetMovement $asset_movement): JsonResponse
    {
        $this->abortUnlessMovementInBranchScope($asset_movement);

        $validated = $request->validated();

        // Aset dan tipe mutasi dikunci setelah dibuat: mengubahnya membuat status aset stale.
        $assetChanges = array_key_exists('asset_id', $validated)
            && (int) $validated['asset_id'] !== $asset_movement->asset_id;
        $typeChanges = array_key_exists('movement_type', $validated)
            && $validated['movement_type'] !== $asset_movement->movement_type;

        if ($typeChanges) {
            throw ValidationException::withMessages([
                'movement_type' => __('asset_movements.movement_type_locked'),
            ]);
        }

        if ($assetChanges) {
            throw ValidationException::withMessages([
                'asset_id' => __('asset_movements.asset_locked'),
            ]);
        }

        $oldDocumentPath = $asset_movement->document_path;

        // Promosi token dan penyimpanan berada dalam satu transaksi (#834). Berkas lama
        // dihapus hanya setelah transaksi commit, sehingga rollback tidak menghilangkannya.
        DB::transaction(function () use ($asset_movement, &$validated): void {
            $document = $this->promoteDocument($validated);
            unset($validated['document_upload_id']);

            if ($document) {
                $validated['document_path'] = $document['path'];
                $validated['document_name'] = $document['name'];
            }

            $asset_movement->update($validated);
        });

        // Hapus berkas lama hanya setelah perubahan tersimpan (sudah commit).
        if (isset($validated['document_path']) && $oldDocumentPath) {
            $this->deleteDocument($oldDocumentPath);
        }

        return response()->json([
            'message' => __('asset_api.movement_updated'),
            'data' => new AssetMovementResource($asset_movement->load([
                'asset', 'fromBranch', 'toBranch', 'fromLocation', 'toLocation',
                'fromDepartment', 'toDepartment', 'fromEmployee', 'toEmployee', 'createdBy',
            ])),
        ]);
    }

    public function destroy(AssetMovement $asset_movement): JsonResponse
    {
        $this->abortUnlessMovementInBranchScope($asset_movement);

        return DB::transaction(function () use ($asset_movement) {
            $asset = $asset_movement->asset;

            // Riwayat aset terhapus dikunci: membatalkannya mengubah aset (dan membalik jurnal pelepasan)
            // yang sudah tidak ada di daftar aset.
            if ($asset->trashed()) {
                throw ApiErrorException::translated(422, 'asset_movements.asset_deleted', 'asset_movements.asset_deleted');
            }

            // Find the latest movement for this asset
            $latestMovement = AssetMovement::where('asset_id', $asset->id)
                ->latest('moved_at')
                ->latest('id')
                ->first();

            // If we are deleting the latest movement, we should revert the asset state
            if ($latestMovement && $latestMovement->id === $asset_movement->id) {
                // Find the previous movement
                $previousMovement = AssetMovement::where('asset_id', $asset->id)
                    ->where('id', '!=', $asset_movement->id)
                    ->latest('moved_at')
                    ->latest('id')
                    ->first();

                if ($previousMovement) {
                    $asset->update([
                        'branch_id' => $previousMovement->to_branch_id,
                        'asset_location_id' => $previousMovement->to_location_id,
                        'department_id' => $previousMovement->to_department_id,
                        'employee_id' => $previousMovement->to_employee_id,
                    ]);
                } else {
                    // If no previous movement, revert to "initial" state if possible
                    // However, we don't have a record of the state before the first movement in the movements table
                    // unless we assume the 'from' fields of the first movement represent it.
                    $asset->update([
                        'branch_id' => $asset_movement->from_branch_id,
                        'asset_location_id' => $asset_movement->from_location_id,
                        'department_id' => $asset_movement->from_department_id,
                        'employee_id' => $asset_movement->from_employee_id,
                    ]);
                }
            }

            $isDisposal = $asset_movement->movement_type === 'dispose';
            $disposalJournalId = $isDisposal
                ? JournalEntry::where('reference', 'DISP-' . $asset->asset_code)
                    ->where('journal_type', 'system')
                    ->value('id')
                : null;

            $asset_movement->delete();

            // Membatalkan pelepasan (#442): jurnal DISP- dibalik, status/nilai aset dikembalikan.
            if ($isDisposal) {
                $stillDisposed = AssetMovement::where('asset_id', $asset->id)
                    ->where('movement_type', 'dispose')
                    ->exists();

                if (! $stillDisposed && $asset->status === 'disposed') {
                    if ($disposalJournalId !== null) {
                        $this->reverseDisposalJournal->execute(
                            $asset,
                            'REV-DISP-' . $asset->asset_code,
                            'Pelepasan aset',
                            now()->toDateString(),
                            null,
                            $disposalJournalId,
                        );
                    }

                    $asset->update([
                        'status' => $asset_movement->status_before_disposal ?? 'active',
                    ]);
                }
            }

            return response()->json([
                'message' => __('asset_api.movement_deleted'),
            ]);
        });
    }

    public function export(ExportAssetMovementRequest $request, ExportAssetMovementsAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function payloadReferences(): array
    {
        return [
            'asset_id' => Asset::class,
            'to_branch_id' => Branch::class,
            'to_location_id' => AssetLocation::class,
            'to_employee_id' => Employee::class,
        ];
    }

    /**
     * 404 bila mutasi tidak berasal dari maupun menuju cabang pengguna.
     */
    private function abortUnlessMovementInBranchScope(AssetMovement $movement): void
    {
        $branchId = $this->resolveBranchScope(null);

        if ($branchId !== null && ! in_array($branchId, [$movement->from_branch_id, $movement->to_branch_id], true)) {
            abort(404);
        }
    }

    /**
     * Aset yang sudah dilepas atau hilang hanya boleh menerima mutasi dispose yang sah (sekali).
     */
    private function assertMovementAllowed(Asset $asset, string $movementType): void
    {
        if ($movementType === 'dispose') {
            if ($asset->status === 'disposed') {
                throw ValidationException::withMessages([
                    'movement_type' => __('asset_movements.dispose_already_disposed'),
                ]);
            }

            return;
        }

        if (in_array($asset->status, ['disposed', 'lost'], true)) {
            throw ValidationException::withMessages([
                'asset_id' => __('asset_movements.movement_not_allowed_for_status', [
                    'type' => $movementType,
                    'status' => $asset->status,
                ]),
            ]);
        }
    }

    /**
     * Mempromosikan token dokumen (jika ada) ke folder permanen. Harus dipanggil di
     * dalam transaksi penyimpanan movement. Nama asli diambil dari token, bukan klien.
     *
     * @param  array<string, mixed>  $validated
     * @return array{path: string, name: string}|null
     */
    private function promoteDocument(array $validated): ?array
    {
        $uploadId = $validated['document_upload_id'] ?? null;

        if (! is_string($uploadId) || $uploadId === '') {
            return null;
        }

        $name = (string) ChunkedUpload::query()->whereKey($uploadId)->value('original_name');
        $path = $this->promote->execute($uploadId, 'asset_movement_document');

        return [
            'path' => $path,
            'name' => $name,
        ];
    }

    private function deleteDocument(?string $path): void
    {
        if ($path) {
            ExportStorage::disk()->delete($path);
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\ApOcr\CreateDraftSupplierBillFromOcrAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\ApOcr\SupplierBillOcrRequest;
use App\Http\Resources\SupplierBills\SupplierBillResource;
use App\Jobs\ApOcr\ProcessSupplierBillOcrJob;
use App\Models\ChunkedUpload;
use App\Models\SupplierBillOcrJob;
use App\Services\ApOcr\ApOcrManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * API AP OCR (T8A-PR3b, #1650).
 *
 * - Unggah dokumen memakai token chunk upload purpose `supplier_bill_ocr_document`
 *   (disk privat `export_private`, tanpa URL publik).
 * - URL publik job memakai ULID; seluruh query dibatasi perusahaan aktif dan cabang user.
 * - Penerapan ke tagihan hanya membuat draft (tanpa jurnal/konfirmasi) dan idempoten.
 */
class SupplierBillOcrController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);

        $query = SupplierBillOcrJob::query()
            ->where('company_id', $companyId)
            ->orderByDesc('id');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $status = $request->input('status');

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $jobs = $query->paginate($perPage);

        return response()->json([
            'data' => $jobs->getCollection()
                ->map(fn (SupplierBillOcrJob $job): array => $this->jobPayload($job))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $jobs->currentPage(),
                'last_page' => $jobs->lastPage(),
                'per_page' => $jobs->perPage(),
                'total' => $jobs->total(),
            ],
        ]);
    }

    public function store(
        SupplierBillOcrRequest $request,
        ApOcrManager $manager,
        PromoteChunkedUploadAction $promoteUpload,
    ): JsonResponse {
        $driver = $manager->driver()->name();

        if ($driver === ApOcrManager::DRIVER_DISABLED) {
            throw ApiErrorException::translated(422, 'ap_ocr.driver_disabled', 'ap_ocr.driver_disabled');
        }

        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($requestedBranchId !== null) {
            $this->ensureRecordInAllowedBranch($requestedBranchId, $allowedBranchId);
            $this->abortUnlessBranchInActiveCompany($request, $requestedBranchId);
            $branchId = $requestedBranchId;
        } else {
            $branchId = $allowedBranchId;
        }

        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => [__('ap_ocr.branch_required')],
            ]);
        }

        $job = DB::transaction(function () use ($request, $validated, $companyId, $branchId, $driver, $promoteUpload): SupplierBillOcrJob {
            $upload = ChunkedUpload::query()->findOrFail((string) $validated['upload_id']);
            $path = $promoteUpload->execute((string) $upload->id, 'supplier_bill_ocr_document');
            $disk = PromoteChunkedUploadAction::diskFor('supplier_bill_ocr_document');
            $bytes = Storage::disk($disk)->get($path);

            if (! is_string($bytes) || $bytes === '') {
                throw ApiErrorException::translated(422, 'ap_ocr.invalid_payload', 'ap_ocr.invalid_payload');
            }

            $job = SupplierBillOcrJob::query()->create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'driver' => $driver,
                'source_disk' => $disk,
                'source_path' => $path,
                'source_original_name' => (string) $upload->original_name,
                'source_mime_type' => (string) ($upload->mime_type ?? 'application/octet-stream'),
                'source_sha256' => hash('sha256', $bytes),
                'status' => SupplierBillOcrJob::STATUS_QUEUED,
                'created_by' => $request->user()?->id,
            ]);

            ProcessSupplierBillOcrJob::dispatch($job->id)->afterCommit();

            return $job;
        });

        return response()->json(['data' => $this->jobPayload($job->refresh())], 201);
    }

    public function show(Request $request, SupplierBillOcrJob $supplierBillOcrJob): JsonResponse
    {
        $this->abortUnlessCompanyInScope($request, $supplierBillOcrJob->company_id);
        $this->ensureRecordInAllowedBranch($supplierBillOcrJob->branch_id, $this->resolveBranchScope(null));

        return response()->json(['data' => $this->jobPayload($supplierBillOcrJob)]);
    }

    public function createDraftBill(
        SupplierBillOcrRequest $request,
        SupplierBillOcrJob $supplierBillOcrJob,
        CreateDraftSupplierBillFromOcrAction $action,
    ): JsonResponse {
        $this->abortUnlessCompanyInScope($request, $supplierBillOcrJob->company_id);
        $this->ensureRecordInAllowedBranch($supplierBillOcrJob->branch_id, $this->resolveBranchScope(null));

        $bill = $action->execute(
            $supplierBillOcrJob,
            $request->validated(),
            (int) $request->user()?->id,
            $this->activeCompanyId($request),
        );

        $bill->load([
            'supplier',
            'branch',
            'department',
            'fiscalYear',
            'purchaseOrder',
            'goodsReceipt',
            'creator',
            'confirmer',
            'items.product',
            'items.account',
        ]);

        return (new SupplierBillResource($bill))->response()->setStatusCode(201);
    }

    /**
     * @return array<string, mixed>
     */
    private function jobPayload(SupplierBillOcrJob $job): array
    {
        $payload = is_array($job->extracted_payload_json) ? $job->extracted_payload_json : [];

        return [
            'id' => $job->id,
            'ulid' => $job->ulid,
            'company_id' => $job->company_id,
            'branch_id' => $job->branch_id,
            'driver' => $job->driver,
            'status' => $job->status,
            'source_original_name' => $job->source_original_name,
            'source_mime_type' => $job->source_mime_type,
            'source_sha256' => $job->source_sha256,
            'extracted_payload_json' => $job->extracted_payload_json,
            'matched_supplier_id' => $job->matched_supplier_id,
            'matched_purchase_order_id' => $payload['matched_purchase_order_id'] ?? null,
            'po_number' => $payload['po_number'] ?? null,
            'applied_supplier_bill_id' => $job->applied_supplier_bill_id,
            'confidence_score' => $job->confidence_score !== null ? (string) $job->confidence_score : null,
            'error_code' => $job->error_code,
            'error_message' => $job->error_message,
            'created_by' => $job->created_by,
            'processed_at' => $job->processed_at?->toIso8601String(),
            'created_at' => $job->created_at?->toIso8601String(),
            'updated_at' => $job->updated_at?->toIso8601String(),
        ];
    }
}

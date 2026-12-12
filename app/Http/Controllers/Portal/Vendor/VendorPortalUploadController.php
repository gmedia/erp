<?php

namespace App\Http\Controllers\Portal\Vendor;

use App\Actions\Portal\Vendor\SubmitVendorBillAction;
use App\Actions\Uploads\CompleteChunkedUploadAction;
use App\Actions\Uploads\InitChunkedUploadAction;
use App\Actions\Uploads\StoreChunkedUploadChunkAction;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithPortalAccount;
use App\Http\Requests\Portal\Vendor\InitVendorPortalUploadRequest;
use App\Http\Requests\Uploads\StoreChunkedUploadChunkRequest;
use App\Http\Resources\Uploads\ChunkedUploadResource;
use App\Models\ChunkedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Chunk upload khusus portal vendor (T5B-PR4, #1295).
 *
 * Memakai mesin unggah inti (`Init/Store/CompleteChunkedUploadAction`) tetapi kepemilikan
 * dikunci ke `(portal_account_id, company_id)` dan purpose hanya lampiran tagihan vendor.
 * Unggahan milik vendor lain selalu dijawab 404 (bukan 403) agar tidak menjadi oracle IDOR.
 */
class VendorPortalUploadController extends Controller
{
    use InteractsWithPortalAccount;

    public function store(InitVendorPortalUploadRequest $request, InitChunkedUploadAction $action): JsonResponse
    {
        $upload = $action->execute(
            $this->portalAccount($request),
            (string) $request->validated('purpose'),
            (string) $request->validated('file_name'),
            (int) $request->validated('file_size'),
        );

        return (new ChunkedUploadResource($upload))->response()->setStatusCode(201);
    }

    public function storeChunk(
        StoreChunkedUploadChunkRequest $request,
        string $upload,
        int $index,
        StoreChunkedUploadChunkAction $action,
    ): JsonResponse {
        $record = $this->ownedUpload($request, $upload);

        try {
            $action->execute($record, $index, $request->file('chunk'));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['chunk' => [$exception->getMessage()]]);
        }

        return (new ChunkedUploadResource($record->refresh()->load('chunks')))->response();
    }

    public function complete(
        Request $request,
        string $upload,
        CompleteChunkedUploadAction $action,
    ): JsonResponse {
        $record = $this->ownedUpload($request, $upload);

        try {
            $completed = $action->execute($record);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['upload' => [$exception->getMessage()]]);
        }

        return (new ChunkedUploadResource($completed))->response();
    }

    private function ownedUpload(Request $request, string $upload): ChunkedUpload
    {
        $account = $this->portalAccount($request);

        return ChunkedUpload::query()
            ->whereKey($upload)
            ->where('portal_account_id', (int) $account->id)
            ->where('company_id', (int) $account->company_id)
            ->where('purpose', SubmitVendorBillAction::ATTACHMENT_PURPOSE)
            ->firstOrFail();
    }
}

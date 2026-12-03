<?php

namespace App\Http\Controllers\Api;

use App\Actions\Uploads\CompleteChunkedUploadAction;
use App\Actions\Uploads\InitChunkedUploadAction;
use App\Actions\Uploads\StoreChunkedUploadChunkAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Uploads\InitChunkedUploadRequest;
use App\Http\Requests\Uploads\StoreChunkedUploadChunkRequest;
use App\Http\Resources\Uploads\ChunkedUploadResource;
use App\Models\ChunkedUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ChunkedUploadController extends Controller
{
    public function store(InitChunkedUploadRequest $request, InitChunkedUploadAction $action): JsonResponse
    {
        $upload = $action->execute(
            $request->user(),
            (string) $request->validated('purpose'),
            (string) $request->validated('file_name'),
            (int) $request->validated('file_size'),
        );

        return (new ChunkedUploadResource($upload))->response()->setStatusCode(201);
    }

    public function show(Request $request, string $upload): JsonResponse
    {
        $record = $this->ownedUpload($request, $upload)->load('chunks');

        return (new ChunkedUploadResource($record))->response();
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

    public function complete(Request $request, string $upload, CompleteChunkedUploadAction $action): JsonResponse
    {
        $record = $this->ownedUpload($request, $upload);

        try {
            $completed = $action->execute($record);
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['upload' => [$exception->getMessage()]]);
        }

        return (new ChunkedUploadResource($completed))->response();
    }

    /**
     * Upload milik pengguna lain diperlakukan sebagai tidak ditemukan.
     */
    private function ownedUpload(Request $request, string $upload): ChunkedUpload
    {
        return ChunkedUpload::query()
            ->whereKey($upload)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();
    }
}

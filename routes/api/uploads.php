<?php

use App\Http\Controllers\Api\ChunkedUploadController;
use Illuminate\Support\Facades\Route;

// Chunk upload generik (#813). Berkas dikirim per potongan ke backend; form submit
// hanya membawa token (upload_id). Tidak ada presigned URL ke object storage.
Route::middleware('throttle:api')->prefix('uploads')->group(function () {
    Route::post('/', [ChunkedUploadController::class, 'store']);
    Route::get('{upload}', [ChunkedUploadController::class, 'show']);
    Route::put('{upload}/chunks/{index}', [ChunkedUploadController::class, 'storeChunk'])
        ->whereNumber('index');
    Route::post('{upload}/complete', [ChunkedUploadController::class, 'complete']);
});

<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use App\Models\User;
use Illuminate\Support\Str;

class InitChunkedUploadAction
{
    public function execute(User $user, string $purpose, string $originalName, int $totalSize): ChunkedUpload
    {
        $chunkSize = (int) config('uploads.chunk_size');
        $totalChunks = max(1, (int) ceil($totalSize / $chunkSize));

        return ChunkedUpload::query()->create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'original_name' => Str::limit(basename($originalName), 250, ''),
            'total_size' => $totalSize,
            'total_chunks' => $totalChunks,
            'received_chunks' => 0,
            'status' => ChunkedUpload::STATUS_UPLOADING,
            'expires_at' => now()->addHours((int) config('uploads.expires_after_hours', 24)),
        ]);
    }
}

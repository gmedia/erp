<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use App\Models\PortalAccount;
use App\Models\User;
use Illuminate\Support\Str;

class InitChunkedUploadAction
{
    /**
     * Membuat sesi unggah untuk pengguna internal atau akun portal (T5B-PR4, #1295).
     * Akun portal tidak punya baris `users`, jadi kepemilikan disimpan di
     * `(portal_account_id, company_id)` dan `user_id` dibiarkan null.
     */
    public function execute(User|PortalAccount $owner, string $purpose, string $originalName, int $totalSize): ChunkedUpload
    {
        $chunkSize = (int) config('uploads.chunk_size');
        $totalChunks = max(1, (int) ceil($totalSize / $chunkSize));

        $ownership = $owner instanceof PortalAccount
            ? [
                'user_id' => null,
                'portal_account_id' => $owner->id,
                'company_id' => $owner->company_id,
            ]
            : [
                'user_id' => $owner->id,
                'portal_account_id' => null,
                'company_id' => null,
            ];

        return ChunkedUpload::query()->create([
            ...$ownership,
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

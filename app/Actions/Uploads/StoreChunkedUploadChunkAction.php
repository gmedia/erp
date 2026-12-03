<?php

namespace App\Actions\Uploads;

use App\Models\ChunkedUpload;
use App\Models\ChunkedUploadChunk;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class StoreChunkedUploadChunkAction
{
    /**
     * Menyimpan satu potongan. Idempoten: mengirim ulang potongan yang sama
     * tidak menambah jumlah potongan yang diterima.
     */
    public function execute(ChunkedUpload $upload, int $index, UploadedFile $file): ChunkedUploadChunk
    {
        if ($upload->status !== ChunkedUpload::STATUS_UPLOADING) {
            throw new InvalidArgumentException('Upload is no longer accepting chunks.');
        }

        if ($index < 0 || $index >= $upload->total_chunks) {
            throw new InvalidArgumentException('Chunk index is out of range.');
        }

        $expectedSize = $this->expectedChunkSize($upload, $index);

        if ($file->getSize() !== $expectedSize) {
            throw new InvalidArgumentException('Chunk size does not match the expected size.');
        }

        $disk = Storage::disk(config('uploads.chunks_disk'));
        $directory = config('uploads.chunk_directory') . '/' . $upload->id;
        $disk->putFileAs($directory, $file, (string) $index);

        return DB::transaction(function () use ($upload, $index, $expectedSize) {
            $chunk = ChunkedUploadChunk::query()->firstOrCreate(
                ['upload_id' => $upload->id, 'chunk_index' => $index],
                ['size' => $expectedSize],
            );

            $upload->update([
                'received_chunks' => ChunkedUploadChunk::query()
                    ->where('upload_id', $upload->id)
                    ->count(),
            ]);

            return $chunk;
        });
    }

    private function expectedChunkSize(ChunkedUpload $upload, int $index): int
    {
        $chunkSize = (int) config('uploads.chunk_size');
        $isLast = $index === $upload->total_chunks - 1;

        if (! $isLast) {
            return $chunkSize;
        }

        return $upload->total_size - ($chunkSize * ($upload->total_chunks - 1));
    }
}

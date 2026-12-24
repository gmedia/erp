<?php

namespace App\Models\Concerns;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Satu lampiran pendukung per dokumen (#2075). Model pemakai mendefinisikan `ATTACHMENT_PURPOSE`
 * (kunci di `config/uploads.php`).
 *
 * Kedua kolom sengaja tidak masuk `$fillable`: payload dokumen tidak bisa mengisinya, dan path penyimpanan tidak ikut
 * tercatat di log audit otomatis. Penulisan hanya lewat SetDocumentAttachmentAction.
 *
 * @property string|null $attachment_path
 * @property string|null $attachment_original_name
 */
trait HasDocumentAttachment
{
    public static function attachmentDisk(): FilesystemAdapter
    {
        return Storage::disk(PromoteChunkedUploadAction::diskFor(self::ATTACHMENT_PURPOSE));
    }

    /**
     * Berkas baru dihapus setelah commit, supaya rollback tidak meninggalkan dokumen yang menunjuk berkas hilang.
     * Gagal menghapus berkas hanya dilaporkan; perubahan dokumennya sudah tersimpan.
     */
    public static function deleteAttachmentFileAfterCommit(?string $path): void
    {
        if ($path === null) {
            return;
        }

        DB::afterCommit(static function () use ($path): void {
            rescue(static fn (): bool => self::attachmentDisk()->delete($path));
        });
    }

    protected static function bootHasDocumentAttachment(): void
    {
        static::deleted(static function (self $document): void {
            self::deleteAttachmentFileAfterCommit($document->attachment_path);
        });
    }

    /**
     * Data lampiran untuk API, tanpa path penyimpanan.
     *
     * @return array{has_attachment: bool, attachment_original_name: string|null}
     */
    public function attachmentSummary(): array
    {
        return [
            'has_attachment' => $this->attachment_path !== null,
            'attachment_original_name' => $this->attachment_original_name,
        ];
    }
}

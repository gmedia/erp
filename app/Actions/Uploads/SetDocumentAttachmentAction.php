<?php

namespace App\Actions\Uploads;

use App\Exceptions\ApiErrorException;
use App\Models\ChunkedUpload;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Support\Database\TransactionRetrier;
use App\Support\Uploads\AttachmentFilename;
use Illuminate\Support\Facades\Auth;

/**
 * Memasang, mengganti, atau menghapus lampiran pendukung dokumen (#2075).
 *
 * Berlaku untuk semua status, termasuk dokumen yang sudah diposting: hanya kolom lampiran (dan `updated_at`) yang ditulis, tanpa event
 * model, sehingga nilai, baris, status, dan jurnal tidak tersentuh. Perubahannya dicatat eksplisit di log audit.
 */
class SetDocumentAttachmentAction
{
    public function __construct(
        private readonly PromoteChunkedUploadAction $promoteUpload,
    ) {}

    /**
     * @template TDocument of JournalEntry|CustomerInvoice
     *
     * @param  TDocument  $document
     * @param  string|null  $uploadId  token yang sudah lolos UploadTokenRule; null = hapus lampiran
     * @return TDocument
     */
    public function execute(JournalEntry|CustomerInvoice $document, ?string $uploadId): JournalEntry|CustomerInvoice
    {
        return TransactionRetrier::run(function () use ($document, $uploadId): JournalEntry|CustomerInvoice {
            /** @var TDocument $locked */
            $locked = $document->newQuery()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();
            $oldPath = $locked->attachment_path;
            $oldName = $locked->attachment_original_name;

            if ($uploadId === null && $oldPath === null) {
                throw ApiErrorException::translated(404, 'document_attachment.not_found', 'document_attachment.not_found');
            }

            $newName = $uploadId === null
                ? null
                : AttachmentFilename::sanitize(ChunkedUpload::query()->findOrFail($uploadId)->original_name);
            $newPath = $uploadId === null
                ? null
                : $this->promoteUpload->execute($uploadId, $document::ATTACHMENT_PURPOSE);

            $locked->forceFill([
                'attachment_path' => $newPath,
                'attachment_original_name' => $newName,
            ])->saveQuietly();

            $locked::deleteAttachmentFileAfterCommit($oldPath);

            $event = match (true) {
                $newPath === null => 'attachment_removed',
                $oldPath === null => 'attachment_added',
                default => 'attachment_replaced',
            };

            activity('finance')
                ->performedOn($locked)
                ->causedBy(Auth::user())
                ->event($event)
                ->withChanges([
                    'old' => ['attachment_original_name' => $oldName],
                    'attributes' => ['attachment_original_name' => $newName],
                ])
                ->log($event);

            return $locked;
        });
    }
}

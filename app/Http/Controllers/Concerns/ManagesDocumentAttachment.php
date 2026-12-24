<?php

namespace App\Http\Controllers\Concerns;

use App\Actions\Uploads\SetDocumentAttachmentAction;
use App\Exceptions\ApiErrorException;
use App\Models\CustomerInvoice;
use App\Models\JournalEntry;
use App\Support\Uploads\AttachmentFilename;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Endpoint lampiran dokumen (#2075). Izin ada di route dan perusahaan diperiksa middleware ResolvesCompanyScope (403).
 * Cabang diperiksa di sini (404) sebelum token divalidasi, supaya jawaban 422 tidak membocorkan dokumen cabang lain.
 */
trait ManagesDocumentAttachment
{
    abstract protected function abortUnlessBranchInScope(?int $recordBranchId): void;

    protected function storeDocumentAttachment(Request $request, JournalEntry|CustomerInvoice $document): JsonResponse
    {
        $this->abortUnlessBranchInScope($document->branch_id);

        $validated = $request->validate([
            'upload_id' => ['bail', 'required', 'string', new UploadTokenRule($document::ATTACHMENT_PURPOSE)],
        ]);

        return $this->documentAttachmentResponse(
            app(SetDocumentAttachmentAction::class)->execute($document, $validated['upload_id']),
        );
    }

    protected function downloadDocumentAttachment(JournalEntry|CustomerInvoice $document): StreamedResponse
    {
        $this->abortUnlessBranchInScope($document->branch_id);

        $path = $document->attachment_path;
        $disk = $document::attachmentDisk();

        if ($path === null || ! $disk->exists($path)) {
            throw ApiErrorException::translated(404, 'document_attachment.not_found', 'document_attachment.not_found');
        }

        return $disk->download($path, headers: [
            'Content-Disposition' => AttachmentFilename::contentDisposition($document->attachment_original_name ?? basename($path)),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    protected function destroyDocumentAttachment(JournalEntry|CustomerInvoice $document): JsonResponse
    {
        $this->abortUnlessBranchInScope($document->branch_id);

        return $this->documentAttachmentResponse(
            app(SetDocumentAttachmentAction::class)->execute($document, null),
        );
    }

    private function documentAttachmentResponse(JournalEntry|CustomerInvoice $document): JsonResponse
    {
        return response()->json([
            'data' => ['ulid' => $document->ulid, ...$document->attachmentSummary()],
        ]);
    }
}

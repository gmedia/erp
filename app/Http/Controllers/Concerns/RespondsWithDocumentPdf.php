<?php

namespace App\Http\Controllers\Concerns;

use App\DTOs\Pdf\RenderedDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Respons PDF dokumen bisnis: unduhan secara default, `?inline=1` untuk pratinjau cetak di browser.
 *
 * Trait ini tidak memeriksa akses. Setiap endpoint wajib memanggil pemeriksaan cabang yang sama dengan `show()` dulu.
 */
trait RespondsWithDocumentPdf
{
    protected function documentPdfResponse(Request $request, RenderedDocument $document): Response
    {
        $disposition = $request->boolean('inline') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;

        return response($document->content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $document->filename),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

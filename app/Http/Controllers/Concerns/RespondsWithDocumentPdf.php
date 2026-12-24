<?php

namespace App\Http\Controllers\Concerns;

use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Models\CustomerInvoice;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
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
    protected function documentPdfResponse(
        Request $request,
        ExportBusinessDocumentPdfAction $action,
        SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document,
        ?string $number,
    ): Response {
        $disposition = $request->boolean('inline') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;

        return response($action->execute($document), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, $this->documentPdfFilename($number, $document)),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Nomor dokumen bisa diisi bebas, jadi hanya karakter aman yang boleh masuk header (tanpa kutip, garis miring, CRLF).
     */
    private function documentPdfFilename(?string $number, SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document): string
    {
        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $number), '-.');

        return ($safe !== '' ? substr($safe, 0, 100) : str_replace('_', '-', $document->getTable()) . '-' . $document->ulid) . '.pdf';
    }
}

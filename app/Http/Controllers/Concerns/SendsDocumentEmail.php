<?php

namespace App\Http\Controllers\Concerns;

use App\Actions\DocumentEmails\SendBusinessDocumentEmailAction;
use App\Http\Requests\DocumentEmails\SendDocumentEmailRules;
use App\Models\CustomerInvoice;
use App\Models\PurchaseOrder;
use App\Models\SalesQuotation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Kirim PDF dokumen lewat email. Seperti {@see RespondsWithDocumentPdf}, trait ini tidak memeriksa akses: setiap endpoint
 * wajib memanggil pemeriksaan cabang yang sama dengan `show()` dulu.
 */
trait SendsDocumentEmail
{
    protected function documentEmailResponse(
        Request $request,
        SalesQuotation|CustomerInvoice|PurchaseOrder $document,
        SendBusinessDocumentEmailAction $action,
    ): JsonResponse {
        /** @var array{to: string, cc?: list<string>|null, subject?: string|null, message?: string|null} $validated */
        $validated = Validator::make(
            $request->all(),
            SendDocumentEmailRules::rules(),
            attributes: SendDocumentEmailRules::attributes(),
        )->validate();

        $action->execute($document, $validated, $request->user());

        return response()->json(['message' => __('document_email.sent', ['email' => $validated['to']])]);
    }
}

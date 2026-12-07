<?php

namespace App\Services\Sales;

use App\Actions\DocumentSequences\EnsureDefaultDocumentSequenceAction;
use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\DocumentSequences\SyncYearlyDocumentCounterAction;
use App\Models\CustomerInvoice;
use App\Models\DocumentSequence;
use Illuminate\Support\Carbon;

/**
 * Nomor faktur penjualan `INV-YYYY-NNNNNN` atomik lewat counter `document_sequences` (`customer_invoice`).
 *
 * Satu sumber untuk faktur dari SO (penagihan milestone/jasa/stok) dan faktur langganan. Saat definisi baru dibuat,
 * `last_number` disinkronkan ke nomor INV-YYYY-* tertinggi yang sudah ada agar tidak bertabrakan.
 */
class CustomerInvoiceNumberGenerator
{
    public const DOCUMENT_TYPE = 'customer_invoice';

    private const PREFIX = 'INV';

    private const FORMAT_PATTERN = '{PREFIX}-{YYYY}-{SEQ}';

    private const PADDING = 6;

    public function __construct(
        private readonly EnsureDefaultDocumentSequenceAction $ensureSequence,
        private readonly SyncYearlyDocumentCounterAction $syncCounter,
        private readonly GenerateDocumentNumberAction $generate,
    ) {}

    public function next(?int $companyId, Carbon $invoiceDate): string
    {
        // Definisi default dibuat tanpa startingNumber: sinkron di bawah yang menaikkan counter
        // ke nomor tertinggi yang sudah ada. Dengan begitu customer_invoices hanya dipindai sekali.
        $resolvedCompanyId = $this->ensureSequence->execute(
            documentType: self::DOCUMENT_TYPE,
            companyId: (int) ($companyId ?? DocumentSequence::DEFAULT_COMPANY_ID),
            prefix: self::PREFIX,
            formatPattern: self::FORMAT_PATTERN,
            padding: self::PADDING,
            resetPolicy: 'yearly',
            branchId: null,
        );

        $this->syncCounter->execute(
            companyId: $resolvedCompanyId,
            documentType: self::DOCUMENT_TYPE,
            prefix: self::PREFIX,
            formatPattern: self::FORMAT_PATTERN,
            padding: self::PADDING,
            date: $invoiceDate,
            modelClass: CustomerInvoice::class,
            numberColumn: 'invoice_number',
        );

        return $this->generate->execute(
            documentType: self::DOCUMENT_TYPE,
            branchId: null,
            date: $invoiceDate,
            companyId: $resolvedCompanyId,
        );
    }
}

<?php

namespace App\Actions\Subscriptions;

use App\Actions\DocumentSequences\GenerateDocumentNumberAction;
use App\Actions\Tax\CreateTaxInvoiceAction;
use App\Models\CustomerInvoice;
use App\Models\DocumentSequence;
use App\Models\TaxInvoice;

/**
 * Faktur Pajak draf bersyarat untuk faktur langganan yang sudah diposting (T4A-PR2b, #1090).
 *
 * Hanya dibuat bila ada PPN keluaran dan ada `DocumentSequence` aktif bertipe `faktur_pajak` untuk perusahaan/cabang
 * faktur. Tanpa definisi itu tidak ada galat: faktur tetap terposting dan layak dibuatkan Faktur Pajak manual/batch
 * (tidak ada `TaxInvoice` bersumber faktur ini). Idempoten: faktur yang sudah punya Faktur Pajak dilewati.
 */
class CreateSubscriptionTaxInvoiceAction
{
    public const DOCUMENT_TYPE = 'faktur_pajak';

    public function __construct(
        private readonly CreateTaxInvoiceAction $createTaxInvoice,
        private readonly GenerateDocumentNumberAction $numbers,
    ) {}

    public function isConfigured(?int $companyId, ?int $branchId): bool
    {
        return DocumentSequence::query()
            ->active()
            ->where('company_id', $companyId)
            ->where('document_type', self::DOCUMENT_TYPE)
            ->where('period_key', DocumentSequence::PERIOD_ALL)
            ->where(fn ($query) => $query->whereNull('branch_id')->when(
                $branchId !== null,
                fn ($inner) => $inner->orWhere('branch_id', $branchId),
            ))
            ->exists();
    }

    public function execute(CustomerInvoice $invoice, ?int $userId): ?TaxInvoice
    {
        if (bccomp((string) $invoice->tax_amount, '0', 2) <= 0) {
            return null;
        }

        $companyId = $invoice->company_id ?? $invoice->branch()->value('company_id');
        $companyId = $companyId !== null ? (int) $companyId : null;

        if (! $this->isConfigured($companyId, (int) $invoice->branch_id)) {
            return null;
        }

        $alreadyIssued = TaxInvoice::query()
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->getKey())
            ->exists();

        if ($alreadyIssued) {
            return null;
        }

        $taxDate = $invoice->invoice_date;

        return $this->createTaxInvoice->execute([
            'source_type' => CustomerInvoice::class,
            'source_id' => $invoice->getKey(),
            'tax_invoice_number' => $this->numbers->execute(self::DOCUMENT_TYPE, (int) $invoice->branch_id, $taxDate, $companyId),
            'tax_date' => $taxDate->toDateString(),
            'created_by' => $userId,
        ]);
    }
}

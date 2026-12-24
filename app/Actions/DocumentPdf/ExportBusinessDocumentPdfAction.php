<?php

declare(strict_types=1);

namespace App\Actions\DocumentPdf;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\BusinessDocumentMapper;
use App\Services\Pdf\CompanyBrandingResolver;

/**
 * Render penawaran, pesanan penjualan, faktur pelanggan, atau pesanan pembelian menjadi PDF A4 ber-kop perusahaan
 * penerbit (#2040). Tidak memeriksa akses: pemanggil wajib sudah menjaga perusahaan dan cabang dokumen.
 */
final class ExportBusinessDocumentPdfAction
{
    public function __construct(
        private readonly BusinessDocumentMapper $mapper,
        private readonly CompanyBrandingResolver $branding,
        private readonly BrandedPdfRenderer $renderer,
        private readonly CompanyScopeResolver $companies,
    ) {}

    public function execute(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document): string
    {
        return $this->renderer->render('pdf.business-document', [
            'locale' => app()->getLocale(),
            'branding' => $this->branding->resolve($this->issuer($document), $this->branch($document)),
            'document' => $this->mapper->map($document),
        ]);
    }

    /**
     * Dokumen lama tanpa `company_id` milik perusahaan default (konsisten dengan CompanyQueryScope).
     */
    private function issuer(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document): ?Company
    {
        return Company::query()->find($document->company_id ?? $this->companies->defaultCompanyId());
    }

    /**
     * Pesanan pembelian tidak punya cabang sendiri; cabangnya berasal dari gudang.
     */
    private function branch(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder $document): ?Branch
    {
        return $document instanceof PurchaseOrder ? $document->warehouse->branch : $document->branch;
    }
}

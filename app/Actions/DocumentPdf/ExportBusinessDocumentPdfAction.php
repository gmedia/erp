<?php

declare(strict_types=1);

namespace App\Actions\DocumentPdf;

use App\Domain\Company\CompanyScopeResolver;
use App\DTOs\Pdf\RenderedDocument;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\PayrollItem;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\BusinessDocumentMapper;
use App\Services\Pdf\CompanyBrandingResolver;
use App\Services\Pdf\PayslipDocumentMapper;
use App\Services\Pdf\SignatureImageEligibility;
use App\Services\Pdf\TabularDocumentMapper;

/**
 * Render dokumen bisnis menjadi PDF A4 ber-kop perusahaan penerbit (#2040, #2050).
 *
 * Tidak memeriksa akses: pemanggil wajib sudah menjaga perusahaan dan cabang dokumen, dan untuk slip gaji juga pemiliknya.
 */
final class ExportBusinessDocumentPdfAction
{
    public function __construct(
        private readonly BusinessDocumentMapper $mapper,
        private readonly TabularDocumentMapper $tabular,
        private readonly PayslipDocumentMapper $payslips,
        private readonly CompanyBrandingResolver $branding,
        private readonly SignatureImageEligibility $signatureImage,
        private readonly BrandedPdfRenderer $renderer,
        private readonly CompanyScopeResolver $companies,
    ) {}

    public function execute(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder|DeliveryOrder|ArReceipt|PayrollItem $document): RenderedDocument
    {
        // Slip gaji tidak punya kotak tanda tangan, jadi data penanda tangan tidak pernah dimuat untuknya.
        $branding = $this->branding->resolve(
            $this->issuer($document),
            $this->branch($document),
            withSigner: ! $document instanceof PayrollItem,
            withSignatureImage: $this->signatureImage->allows($document),
        );
        [$view, $content] = match (true) {
            $document instanceof PayrollItem => ['pdf.payslip', $this->payslips->map($document, $document->run()->firstOrFail())],
            $document instanceof DeliveryOrder, $document instanceof ArReceipt => ['pdf.tabular-document', $this->tabular->map($document)],
            default => ['pdf.business-document', $this->mapper->map($document)],
        };
        // Satu payroll run berisi banyak karyawan, jadi nomor run saja tidak membedakan berkas slip.
        $basename = $document instanceof PayrollItem ? "{$content->number}-{$document->employee?->employee_id}" : $content->number;

        return new RenderedDocument(
            filename: $this->filename($basename, $document),
            content: $this->renderer->render($view, [
                'locale' => app()->getLocale(),
                'branding' => $branding,
                'document' => $content,
            ]),
            title: $content->title,
            number: $content->number,
            companyName: $branding->name,
        );
    }

    /**
     * Nomor dokumen bisa diisi bebas, jadi hanya karakter aman yang boleh masuk header (tanpa kutip, garis miring, CRLF).
     */
    private function filename(string $number, SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder|DeliveryOrder|ArReceipt|PayrollItem $document): string
    {
        $safe = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $number), '-.');

        return ($safe !== '' ? substr($safe, 0, 100) : str_replace('_', '-', $document->getTable()) . '-' . $document->ulid) . '.pdf';
    }

    /**
     * Dokumen lama tanpa `company_id` milik perusahaan default (konsisten dengan CompanyQueryScope).
     */
    private function issuer(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder|DeliveryOrder|ArReceipt|PayrollItem $document): ?Company
    {
        return Company::query()->find($document->company_id ?? $this->companies->defaultCompanyId());
    }

    /**
     * Pesanan pembelian tidak punya cabang sendiri; cabangnya berasal dari gudang.
     */
    private function branch(SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder|DeliveryOrder|ArReceipt|PayrollItem $document): ?Branch
    {
        return $document instanceof PurchaseOrder ? $document->warehouse->branch : $document->branch;
    }
}

<?php

declare(strict_types=1);

namespace App\Actions\Reports;

use App\DTOs\Pdf\FinancialReportDocument;
use App\DTOs\Pdf\RenderedDocument;
use App\DTOs\Reports\FinancialReportFilters;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\CompanyBrandingResolver;
use App\Services\Pdf\FinancialReportPdfMapper;
use Closure;

/**
 * Render laporan keuangan menjadi PDF A4 ber-kop perusahaan aktif (#2264).
 *
 * Tidak memeriksa akses dan tidak menghitung angka: pemanggil sudah menjaga perusahaan dan cabang, lalu memberi isi
 * laporan yang sama dengan yang tampil di layar.
 */
final class ExportFinancialReportPdfAction
{
    /**
     * Batas sel tabel per berkas, sekitar 1.600 akun dengan pembanding. Terukur 15 detik dan 240 MB; 15.000 sel sudah
     * 27 detik, terlalu dekat dengan batas 30 detik Octane.
     */
    private const MAX_CELLS = 10_000;

    private const MEMORY_LIMIT_MB = 512;

    public function __construct(
        private readonly FinancialReportPdfMapper $mapper,
        private readonly CompanyBrandingResolver $branding,
        private readonly BrandedPdfRenderer $renderer,
    ) {}

    /**
     * @param  'trial-balance'|'balance-sheet'|'income-statement'|'income-statement-psak118'|'cash-flow'|'comparative'|'profit-loss-by-department'  $report
     * @param  array<string, mixed>  $data
     */
    public function execute(string $report, FinancialReportFilters $filters, array $data): RenderedDocument
    {
        $document = $this->mapper->map($report, $filters, $data);

        if ($this->cellCount($document) > self::MAX_CELLS) {
            throw ApiErrorException::translated(422, 'report.pdf_too_large', 'financial_reports.pdf.too_large');
        }

        $branding = $this->branding->resolve(
            Company::query()->find($filters->companyId),
            $filters->branchId !== null ? Branch::query()->find($filters->branchId) : null,
        );

        return new RenderedDocument(
            filename: $report . '-' . trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $document->number), '-.') . '.pdf',
            content: $this->withEnoughMemory(fn (): string => $this->renderer->render('pdf.financial-report', [
                'locale' => app()->getLocale(),
                'branding' => $branding,
                'document' => $document,
            ], $document->orientation)),
            title: $document->title,
            number: $document->number,
            companyName: $branding->name,
        );
    }

    /**
     * Batas memori bawaan PHP (128 MB) tidak cukup untuk bagan akun besar, jadi dinaikkan selama render saja. Nilai lama
     * dikembalikan karena Octane memakai proses yang sama untuk permintaan berikutnya.
     *
     * @param  Closure(): string  $render
     */
    private function withEnoughMemory(Closure $render): string
    {
        $configured = (string) ini_get('memory_limit');
        $bytes = ini_parse_quantity($configured);

        if ($bytes <= 0 || $bytes >= self::MEMORY_LIMIT_MB * 1024 * 1024) {
            return $render();
        }

        ini_set('memory_limit', self::MEMORY_LIMIT_MB . 'M');

        try {
            return $render();
        } finally {
            // Objek Dompdf saling merujuk, jadi baru dilepas oleh pengumpul siklus.
            gc_collect_cycles();
            @ini_set('memory_limit', $configured);
        }
    }

    private function cellCount(FinancialReportDocument $document): int
    {
        return array_sum(array_map(
            fn (array $table): int => count($table['rows']) * count($table['columns']),
            $document->tables,
        ));
    }
}

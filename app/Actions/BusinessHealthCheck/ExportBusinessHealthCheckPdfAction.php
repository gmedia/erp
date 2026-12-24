<?php

declare(strict_types=1);

namespace App\Actions\BusinessHealthCheck;

use App\Models\BusinessHealthCheck;
use App\Models\Company;
use App\Services\BusinessHealthCheck\BhcBenchmarkRegistry;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\CompanyBrandingResolver;
use Dompdf\Options;

/**
 * Render laporan Business Health Check menjadi PDF A4 untuk rapat direksi (BHC-PR6, #1225; blueprint §7.2/§8.2 Gate #5).
 *
 * Opsi Dompdf terkunci ada di {@see BrandedPdfRenderer}, kop perusahaan (logo atau monogram) di
 * {@see CompanyBrandingResolver}. Seluruh teks bebas (judul, narasi) di-escape oleh Blade.
 */
final class ExportBusinessHealthCheckPdfAction
{
    public function __construct(
        private readonly BhcBenchmarkRegistry $benchmarks,
        private readonly BrandedPdfRenderer $renderer,
        private readonly CompanyBrandingResolver $branding,
    ) {}

    public static function makeOptions(): Options
    {
        return BrandedPdfRenderer::makeOptions();
    }

    public function execute(BusinessHealthCheck $check, ?string $locale = null): string
    {
        $locale = $this->resolveLocale($locale);
        $branding = $this->branding->resolve(Company::query()->find($check->company_id));

        return $this->renderer->render('pdf.business-health-check', [
            'check' => $check,
            'locale' => $locale,
            'companyName' => $branding->name,
            'monogram' => $branding->monogram,
            'logoDataUri' => $branding->logoDataUri,
            'branchName' => $check->branch()->value('name'),
            'benchmarks' => $this->benchmarks,
            'profileName' => $this->benchmarks->profileName($check->industry_benchmark_profile, $locale),
            't' => fn (string $key, array $params = []): string => (string) trans('business_health_check.pdf.' . $key, $params, $locale),
            'label' => fn (string $key, array $params = []): string => $this->benchmarks->text($key, $params, $locale),
        ]);
    }

    private function resolveLocale(?string $locale): string
    {
        $locale ??= app()->getLocale();

        return str_starts_with($locale, 'en') ? 'en' : 'id';
    }
}

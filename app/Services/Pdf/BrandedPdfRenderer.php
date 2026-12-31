<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * Satu-satunya pintu render PDF ber-kop perusahaan (A4, bawaan potret).
 *
 * Opsi Dompdf TERKUNCI: `isRemoteEnabled=false` (tidak ada koneksi keluar/SSRF), `isPhpEnabled=false`, dan
 * `chroot=base_path('public')`. Teks bebas wajib di-escape oleh Blade di masing-masing template.
 */
final class BrandedPdfRenderer
{
    public static function makeOptions(): Options
    {
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setChroot(base_path('public'));
        $options->setDefaultFont('DejaVu Sans');
        $options->setTempDir(sys_get_temp_dir());

        return $options;
    }

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     * @param  'portrait'|'landscape'  $orientation
     */
    public function render(string $view, array $data, string $orientation = 'portrait'): string
    {
        $dompdf = new Dompdf(self::makeOptions());
        $dompdf->setPaper('A4', $orientation);
        $dompdf->loadHtml(view($view, $data)->render(), 'UTF-8');
        $dompdf->render();

        return (string) $dompdf->output();
    }
}

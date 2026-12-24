<?php

declare(strict_types=1);

namespace App\Services\Pdf\Concerns;

use App\DTOs\Pdf\BusinessDocument;
use App\Support\LocaleJsonTranslator;
use Illuminate\Support\Str;

/**
 * Label dan teks dokumen cetak dalam bahasa request aktif.
 *
 * @phpstan-import-type PdfField from BusinessDocument
 */
trait BuildsDocumentText
{
    /**
     * @return PdfField
     */
    private function field(string $label, string $value): array
    {
        return ['label' => $this->label("label.{$label}"), 'value' => $value];
    }

    private function label(string $key): string
    {
        return LocaleJsonTranslator::get("document_pdf.{$key}");
    }

    private function statusLabel(string $status): string
    {
        return $this->optionLabel("status.{$status}", $status);
    }

    /**
     * Label pilihan yang sudah dipakai di layar; kode mentah dirapikan bila terjemahannya tidak ada.
     */
    private function optionLabel(string $key, string $code): string
    {
        $label = LocaleJsonTranslator::get($key);

        return $label === $key ? Str::headline($code) : $label;
    }

    private function text(?string $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

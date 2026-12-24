<?php

namespace App\Actions\Imports;

use App\Imports\CompanyMasterImport;
use App\Services\DataMigration\MigrationTemplateExporter;
use Illuminate\Http\Response;

/**
 * Templat impor .xlsx kosong. Judul kolom diambil dari importer-nya sendiri, jadi templat dan importer selalu cocok.
 */
class DownloadImportTemplateAction
{
    public function __construct(private readonly MigrationTemplateExporter $exporter) {}

    /**
     * @param  class-string<CompanyMasterImport>  $import
     */
    public function execute(string $import, string $filename): Response
    {
        $body = $this->exporter->renderXlsx(array_keys($import::columns()), [], $import::templateColumnTypes());

        return response($body, 200, [
            'Content-Type' => MigrationTemplateExporter::CONTENT_TYPES[MigrationTemplateExporter::FORMAT_XLSX],
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

<?php

namespace App\Actions\Consolidation;

use App\Exports\ConsolidationStatementExport;
use App\Models\ConsolidationRun;
use App\Services\Consolidation\ConsolidationReportService;
use App\Services\Consolidation\ConsolidationStatementTable;
use App\Support\ExportStorage;
use App\Support\SimpleTablePdf;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;

/**
 * Ekspor satu laporan konsolidasi (CSV/XLSX/PDF) dari snapshot run (T4D-PR5, #1098). Mengembalikan
 * `url` + `filename` sesuai pola ekspor repo; berkas disimpan lewat ExportStorage.
 */
class ExportConsolidationAction
{
    public function __construct(
        private readonly ConsolidationReportService $reports,
        private readonly ConsolidationStatementTable $tables,
    ) {}

    /**
     * @return array{url: string, filename: string}
     */
    public function execute(ConsolidationRun $run, string $format, string $statement): array
    {
        $run->loadMissing('reportingCurrency');
        $table = $this->tables->build($this->reports->getReport($run, (string) ($run->book_code ?? 'STATUTORY')), $statement);
        $filename = sprintf('consolidation_%s_%s_%s.%s', $statement, Str::slug((string) $run->run_number, '-'), Str::ulid(), $format);
        $path = 'exports/' . $filename;

        if ($format === 'pdf') {
            $subtitle = sprintf('%s | as of %s | %s', $run->run_number, $run->as_of_date->toDateString(), $run->reportingCurrency->code);
            ExportStorage::disk()->put($path, SimpleTablePdf::render($table['title'], $subtitle, $table['headings'], $table['rows']));
        } else {
            ExportStorage::store(
                new ConsolidationStatementExport($table['headings'], $table['rows']),
                $path,
                $format === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX,
            );
        }

        return ['url' => ExportStorage::url($path), 'filename' => $filename];
    }
}

<?php

namespace App\Console\Commands;

use App\Services\ApiKeys\ExternalApiPackExporter;
use Dedoc\Scramble\Generator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Ekspor paket integrator API eksternal v1 (V31-PR5, #1775).
 */
class ExportApiIntegratorPackCommand extends Command
{
    protected $signature = 'erp:export-api-pack
        {--format=all : Format to export (all|openapi|postman|typescript)}
        {--output=storage/app/api-integrator-pack : Output directory}';

    protected $description = 'Export the External API v1 integrator pack (OpenAPI 3.1, Postman v2.1, TypeScript SDK)';

    public function handle(Generator $generator, ExternalApiPackExporter $exporter): int
    {
        $format = strtolower(trim((string) $this->option('format')));
        $formats = $format === 'all' ? ExternalApiPackExporter::FORMATS : [$format];

        foreach ($formats as $candidate) {
            if (! in_array($candidate, ExternalApiPackExporter::FORMATS, true)) {
                $allowed = ['all', ...ExternalApiPackExporter::FORMATS];
                $this->error("Unsupported format [{$format}]. Allowed: " . implode(', ', $allowed) . '.');

                return self::FAILURE;
            }
        }

        $output = trim((string) $this->option('output'));

        if ($output === '') {
            $output = 'storage/app/api-integrator-pack';
        }

        $directory = str_starts_with($output, DIRECTORY_SEPARATOR) || preg_match('/\A[A-Za-z]:[\\\\\/]/', $output) === 1
            ? $output
            : base_path($output);

        File::ensureDirectoryExists($directory);

        $spec = ExternalApiPackExporter::generateOpenApiSpec($generator);

        foreach ($formats as $candidate) {
            $pack = $exporter->export($candidate, $spec);
            $path = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $pack['filename'];
            $written = File::put($path, $pack['body']);

            if ($written === false) {
                $this->error("Failed to write {$path}.");

                return self::FAILURE;
            }

            $this->info("Exported {$pack['filename']} to {$path}");
        }

        return self::SUCCESS;
    }
}

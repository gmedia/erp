<?php

namespace App\Actions\Employees;

use App\Services\Employees\CsvStructureChecker;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stages an uploaded CSV in a private directory and runs the advisory
 * structure checker. The existing import flow is never modified or blocked.
 */
class CheckEmployeeImportStructureAction
{
    private const SUPPORTED_EXTENSIONS = ['csv', 'txt'];

    /**
     * @return array<string, mixed>
     */
    public function execute(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, self::SUPPORTED_EXTENSIONS, true)) {
            return [
                'available' => true,
                'engine' => 'php',
                'supported' => false,
                'ok' => false,
                'format' => $extension !== '' ? $extension : 'unknown',
                'message' => 'The structure check currently supports CSV files only.',
            ];
        }

        $tempDir = (string) (config('employee_import.structure_check.temp_dir') ?: storage_path('app/private/employee-import-check'));
        File::ensureDirectoryExists($tempDir, 0700);

        $tempPath = $tempDir . '/' . Str::uuid()->toString() . '.csv';

        try {
            if (! copy((string) $file->getRealPath(), $tempPath)) {
                throw new RuntimeException('Unable to stage the uploaded file for the structure check.');
            }

            @chmod($tempPath, 0600);

            return (new CsvStructureChecker)->check($tempPath, (array) config('employee_import.structure_check'));
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }
}

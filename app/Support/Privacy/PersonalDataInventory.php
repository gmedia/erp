<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Ringkasan data seorang subjek: apa yang akan dianonimkan, apa yang disimpan, dan alasannya (#2263). Hanya nama tabel,
 * nama kolom, dan jumlah; tidak pernah memuat nilainya, sehingga aman disimpan di permintaan dan dicetak di berita acara.
 *
 * @phpstan-type InventoryErased array{table: string, rows: int, columns: list<string>, deleted: bool}
 * @phpstan-type InventoryKept array{table: string, rows: int, reason: string}
 * @phpstan-type InventorySummary array{anonymised: list<InventoryErased>, kept: list<InventoryKept>, files: int, audit_log_rows: int, documents_to_archive: int}
 */
final class PersonalDataInventory
{
    private const ID_CHUNK = 500;

    public function __construct(private readonly PersonalDataRows $rows) {}

    /**
     * @param  list<int|string>  $ids
     */
    public static function auditLog(PersonalDataSource $source, array $ids): Builder
    {
        return DB::table('activity_log')->where('subject_type', $source->model)->whereIn('subject_id', $ids);
    }

    private static function disk(string $purpose): string
    {
        return $purpose === 'vehicle_loan_selfie'
            ? (string) config('vehicle_loan.photo_disk', 'local')
            : PromoteChunkedUploadAction::diskFor($purpose);
    }

    /**
     * @return InventorySummary
     */
    public function summary(string $subjectType, int $subjectId, ?int $companyId = null): array
    {
        $summary = ['anonymised' => [], 'kept' => [], 'files' => 0, 'audit_log_rows' => 0, 'documents_to_archive' => 0];

        foreach (PersonalDataMap::sources($subjectType) as $source) {
            $ids = $this->rows->query($subjectType, $subjectId, $source, $companyId)->pluck($source->table . '.' . $source->primaryKey)->all();
            $count = count($ids);

            if ($count === 0) {
                continue;
            }

            $erased = $source->deletesRows ? $count : $this->rowsWithPersonalData($subjectType, $subjectId, $source, $companyId);

            if ($erased > 0) {
                $summary['anonymised'][] = [
                    'table' => $source->table,
                    'rows' => $erased,
                    'columns' => $source->deletesRows ? [] : $source->erasedPersonalColumns(),
                    'deleted' => $source->deletesRows,
                ];
            }

            if ($source->keepReason !== null) {
                $summary['kept'][] = ['table' => $source->table, 'rows' => $count, 'reason' => $source->keepReason];
            }

            if ($source->printsMasterData) {
                $summary['documents_to_archive'] += $count;
            }

            $summary['files'] += count($this->files($subjectType, $subjectId, $source, $companyId));

            if ($source->model !== null) {
                foreach (array_chunk($ids, self::ID_CHUNK) as $chunk) {
                    $summary['audit_log_rows'] += self::auditLog($source, $chunk)->count();
                }
            }
        }

        return $summary;
    }

    /**
     * @return list<array{disk: string, path: string}>
     */
    public function files(string $subjectType, int $subjectId, PersonalDataSource $source, ?int $companyId = null): array
    {
        $files = [];

        foreach ($source->columns as $name => $column) {
            if ($column->filePurpose === null) {
                continue;
            }

            $paths = $this->rows->query($subjectType, $subjectId, $source, $companyId)->whereNotNull($name)->pluck($name);

            foreach ($paths as $path) {
                if ($path !== '' && $path !== PersonalDataColumn::PLACEHOLDER) {
                    $files[] = ['disk' => self::disk($column->filePurpose), 'path' => (string) $path];
                }
            }
        }

        return $files;
    }

    private function rowsWithPersonalData(string $subjectType, int $subjectId, PersonalDataSource $source, ?int $companyId = null): int
    {
        $columns = $source->erasedPersonalColumns();

        return $columns === [] ? 0 : $this->rows->query($subjectType, $subjectId, $source, $companyId)
            ->where(function (Builder $row) use ($columns): void {
                foreach ($columns as $column) {
                    $row->orWhereNotNull($column);
                }
            })
            ->count();
    }
}

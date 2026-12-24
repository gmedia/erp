<?php

namespace App\Imports;

use App\Imports\Concerns\InteractsWithImportRows;
use App\Services\DataMigration\MigrationTemplateExporter;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Support\Database\TransactionRetrier;
use App\Support\Validation\SpreadsheetDate;
use Closure;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStartRow;
use Maatwebsite\Excel\Row;
use Throwable;

/**
 * Impor rutin data master (#2045, #2052).
 *
 * Setiap baris valid membuat record baru. Record yang sudah ada tidak pernah ditimpa: kunci yang sudah dipakai, di
 * berkas maupun di database, dilaporkan sebagai galat baris dan barisnya dilewati.
 *
 * Memakai `OnEachRow`, bukan `ToCollection`, supaya nomor baris pada galat sama dengan nomor baris di Excel walaupun
 * ada baris kosong di tengah berkas.
 */
abstract class MasterImport implements OnEachRow, SkipsEmptyRows, WithHeadingRow, WithMultipleSheets, WithStartRow
{
    use InteractsWithImportRows;

    protected const TEXT = 'text';

    /** Teks dari daftar pilihan tetap; huruf besar/kecil diabaikan. */
    protected const OPTION = 'option';

    protected const NUMBER = 'number';

    /** Sel tanggal Excel atau teks `YYYY-MM-DD`. */
    protected const DATE = 'date';

    protected const YES_NO = ['yes', 'no'];

    /** Batas kolom `decimal(15,2)`. */
    protected const MAX_AMOUNT = '9999999999999.99';

    private const HEADING_ROW = 1;

    /** Nomor telepon seperti `+62 812-3456-7890` atau tanda `-` saja bukan formula. */
    private const SIGNED_DIGITS_PATTERN = '/\A[+-][\d\s().-]*\z/';

    public int $importedCount = 0;

    public int $skippedCount = 0;

    /** @var list<array{row: int, field: string, message: string}> */
    public array $errors = [];

    /** @var array<int, array<string, mixed>>|null */
    private ?array $lookupConfigs = null;

    /** @var array<string, list<string|Closure>>|null */
    private ?array $rowRules = null;

    /**
     * Tipe kolom untuk {@see MigrationTemplateExporter::renderXlsx()}.
     *
     * @return list<string>
     */
    final public static function templateColumnTypes(): array
    {
        return array_map(
            static fn (string $type): string => match ($type) {
                self::NUMBER => 'decimal',
                // Tanpa format teks, supaya Excel menyimpan tanggal yang diketik sebagai sel tanggal.
                self::DATE => 'date',
                default => 'identifier',
            },
            array_values(static::columns()),
        );
    }

    /**
     * Kolom berkas impor, sekaligus judul kolom templat.
     *
     * @return array<string, string> nama kolom => TEXT, OPTION, NUMBER, atau DATE
     */
    abstract public static function columns(): array;

    /**
     * Hanya sheet pertama yang dibaca, supaya sheet catatan milik pengguna tidak ikut diimpor.
     *
     * @return array<int, $this>
     */
    final public function sheets(): array
    {
        return [0 => $this];
    }

    /**
     * Mulai dari baris judul, yang lalu dilewati `onRow()`. Mulai dari baris 2 membuat PhpSpreadsheet melempar galat
     * bila berkas hanya berisi judul, mis. templat yang belum diisi.
     */
    final public function startRow(): int
    {
        return self::HEADING_ROW;
    }

    final public function onRow(Row $row): void
    {
        $rowNumber = $row->getIndex();

        if ($rowNumber === self::HEADING_ROW) {
            return;
        }

        $data = $this->normalizeRow($row->toArray(null, false, false));

        if (! $this->validateImportRow($data, $rowNumber, $this->rowRules ??= $this->rules(), true)) {
            return;
        }

        $lookups = $this->resolveLookupAssignments($data, $rowNumber, $this->lookupConfigs ??= $this->lookups());

        if ($lookups === null) {
            return;
        }

        $rejection = $this->rejectRow($data, $lookups) ?? $this->rejectDuplicate($data, $lookups);

        if ($rejection !== null) {
            $this->errors[] = ['row' => $rowNumber, ...$rejection];
            $this->skippedCount++;

            return;
        }

        $this->performImportUpsert($rowNumber, fn () => $this->createRecord($data, $lookups), true);
    }

    /**
     * @return array{imported: int, skipped: int, errors: list<array{row: int, field: string, message: string}>}
     */
    final public function summary(): array
    {
        return [
            'imported' => $this->importedCount,
            'skipped' => $this->skippedCount,
            'errors' => $this->errors,
        ];
    }

    /**
     * Kolom yang harus unik, sekaligus tempat galat duplikat dicatat.
     */
    abstract protected function identityColumn(): string;

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $lookups
     */
    abstract protected function identityIsTaken(array $row, array $lookups): bool;

    /**
     * @return array<string, list<string|Closure>>
     */
    abstract protected function rules(): array;

    /**
     * @return array<int, array<string, mixed>> konfigurasi untuk `resolveLookupAssignments()`
     */
    abstract protected function lookups(): array;

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $lookups
     */
    abstract protected function createRecord(array $row, array $lookups): void;

    /**
     * Kunci yang tidak boleh berulang di dalam berkas. Timpa bila keunikannya gabungan beberapa kolom.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $lookups
     */
    protected function identityKey(array $row, array $lookups): string
    {
        return Str::lower((string) $row[$this->identityColumn()]);
    }

    /**
     * Pemeriksaan tambahan yang butuh hasil lookup. Null berarti baris boleh dibuat.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $lookups
     * @return array{field: string, message: string}|null
     */
    protected function rejectRow(array $row, array $lookups): ?array
    {
        return null;
    }

    protected function duplicateInFileMessage(string $value): string
    {
        return __('import_rows.duplicate_in_file', ['column' => $this->identityColumn(), 'value' => $value]);
    }

    protected function alreadyExistsMessage(string $value): string
    {
        return __('import_rows.already_exists', ['column' => $this->identityColumn(), 'value' => $value]);
    }

    /**
     * @param  list<string>  $options
     */
    protected function optionRule(array $options): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($options): void {
            if (! in_array($value, $options, true)) {
                $fail('import_rows.invalid_option')->translate([
                    'column' => $attribute,
                    'options' => implode(', ', $options),
                ]);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function lookupConfig(mixed $lookup, string $source, string $entity, string $target, bool $required = true): array
    {
        return [
            'lookup' => $lookup,
            'source' => $source,
            'entity' => $entity,
            'target' => $target,
            'required' => $required,
            'incrementSkippedOnFailure' => true,
        ];
    }

    /**
     * Galat dicatat pada kolomnya, satu pesan per kolom.
     */
    protected function recordValidationErrors(ValidatorContract $validator, int $rowNumber): void
    {
        foreach ($validator->errors()->keys() as $column) {
            $this->errors[] = [
                'row' => $rowNumber,
                'field' => $column,
                'message' => $validator->errors()->first($column),
            ];
        }
    }

    /**
     * Pesan database tidak ditampilkan ke pengguna. Deadlock dilempar ulang karena database sudah membatalkan
     * seluruh transaksi, termasuk baris sebelumnya yang terlanjur dihitung berhasil.
     */
    protected function recordSystemError(int $rowNumber, Throwable $exception): void
    {
        if (TransactionRetrier::isRetryable($exception)) {
            throw $exception;
        }

        report($exception);

        $this->errors[] = [
            'row' => $rowNumber,
            'field' => '-',
            'message' => __('import_rows.row_not_saved'),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $lookups
     * @return array{field: string, message: string}|null
     */
    private function rejectDuplicate(array $row, array $lookups): ?array
    {
        $column = $this->identityColumn();
        $value = (string) $row[$column];

        $message = match (true) {
            ! $this->claimImportKey($this->identityKey($row, $lookups)) => $this->duplicateInFileMessage($value),
            $this->identityIsTaken($row, $lookups) => $this->alreadyExistsMessage($value),
            default => null,
        };

        return $message === null ? null : ['field' => $column, 'message' => $message];
    }

    /**
     * Hanya kolom templat yang dibaca. Sel kosong menjadi null.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        $data = [];

        foreach (static::columns() as $column => $type) {
            $value = $row[$column] ?? null;
            $value = is_string($value) ? trim($value) : $value;

            $data[$column] = match (true) {
                $value === null, $value === '' => null,
                $type === self::NUMBER => $value,
                $type === self::DATE => SpreadsheetDate::normalize($value),
                // Excel dan pembaca CSV mengubah TRUE/FALSE menjadi boolean.
                $type === self::OPTION && is_bool($value) => $value ? 'yes' : 'no',
                $type === self::OPTION => Str::lower((string) $value),
                default => $this->neutralizeFormula((string) $value),
            };
        }

        return $data;
    }

    private function neutralizeFormula(string $value): string
    {
        return preg_match(self::SIGNED_DIGITS_PATTERN, $value) === 1
            ? $value
            : SpreadsheetArchiveGuard::sanitizeCellString($value);
    }
}

<?php

namespace App\Imports\CustomFields;

use App\Models\CustomFieldDefinition;
use App\Models\User;
use App\Services\CustomFields\CustomFieldEntityLocator;
use App\Services\CustomFields\CustomFieldSpreadsheet;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Throwable;

/**
 * Impor nilai field kustom dari Excel (T6A-PR7, #1419).
 *
 * Setiap baris = satu nilai (`entity`, `entity_id`, `code`, `value`):
 * - Record harus terlihat user (perusahaan aktif + cabang yang diizinkan) lewat `CustomFieldEntityLocator`.
 *   Tidak terlihat -> baris ditolak dengan pesan seragam (tanpa oracle keberadaan).
 * - Nilai divalidasi dan ditulis lewat `CustomFieldValueService::setValues()` (tipe ketat, BCMath,
 *   required, opsi, min/max). Idempoten: upsert per (definisi, entity, entity_id).
 * - Setiap baris dalam savepoint sendiri; baris invalid dilaporkan, baris valid tetap tersimpan.
 */
class CustomFieldValueImport implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    /** @var list<array{row: int, message: string}> */
    public array $errors = [];

    public int $saved = 0;

    public function __construct(
        private readonly int $companyId,
        private readonly ?User $user,
        private readonly CustomFieldValueService $values,
        private readonly CustomFieldEntityLocator $locator,
    ) {}

    public function collection(Collection $rows): void
    {
        CustomFieldSpreadsheet::assertWithinRowLimit($rows->count());

        foreach ($rows->values() as $index => $row) {
            $this->importRow(is_array($row) ? $row : $row->toArray(), $index + 1);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importRow(array $row, int $line): void
    {
        $entity = CustomFieldSpreadsheet::text($row['entity'] ?? null);
        $entityId = CustomFieldSpreadsheet::text($row['entity_id'] ?? null);
        $code = CustomFieldSpreadsheet::text($row['code'] ?? null);
        $value = CustomFieldSpreadsheet::value($row['value'] ?? null);

        if ($entity === null || ! in_array($entity, CustomFieldDefinition::ENTITIES, true)) {
            $this->reject($line, 'custom_fields.import_entity_unsupported');

            return;
        }

        if ($entityId === null || ctype_digit($entityId) === false || (int) $entityId < 1) {
            $this->reject($line, 'custom_fields.import_entity_id_invalid');

            return;
        }

        if ($code === null) {
            $this->reject($line, 'custom_fields.import_code_required');

            return;
        }

        // Record di luar perusahaan/cabang yang boleh diakses = pesan yang sama dengan "tidak ada" (anti-oracle).
        if ($this->locator->find($entity, (int) $entityId, $this->companyId, $this->user) === null) {
            $this->reject($line, 'custom_fields.import_record_not_found');

            return;
        }

        try {
            DB::transaction(function () use ($entity, $entityId, $code, $value): void {
                $this->values->setValues([$code => $value], $entity, (int) $entityId, $this->companyId);
            });
            $this->saved++;
        } catch (ValidationException $exception) {
            $this->reject($line, (string) collect($exception->errors())->flatten()->first());
        } catch (Throwable) {
            $this->reject($line, 'custom_fields.import_row_failed');
        }
    }

    private function reject(int $line, string $translationKey): void
    {
        $this->errors[] = ['row' => $line, 'message' => __($translationKey)];
    }
}

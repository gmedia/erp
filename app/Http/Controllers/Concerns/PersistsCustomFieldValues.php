<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use App\Services\CustomFields\CustomFieldEntityLocator;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Simpan nilai field kustom entity di dalam transaksi yang sama dengan penulisan entity (T6A-PR4, #1416).
 *
 * Tanpa payload `custom_fields` (null/kosong), tidak ada panggilan sama sekali: perilaku entity tidak berubah.
 * Penulisan selalu lewat `CustomFieldValueService::setValues()` (validasi tipe, BCMath, upsert idempoten).
 * Pemanggil wajib membungkus pemanggilan ini dengan `DB::transaction` yang juga memuat penulisan entity.
 *
 * Guard cabang: record target harus terlihat lewat `CustomFieldEntityLocator` (perusahaan aktif + cabang yang
 * diizinkan user). Record tak terlihat -> 404 seragam, sama dengan endpoint nilai PR3 (anti-oracle).
 */
trait PersistsCustomFieldValues
{
    /**
     * @param  array<string, mixed>|null  $customFields
     */
    protected function persistCustomFields(
        Request $request,
        ?array $customFields,
        string $entity,
        int $entityId,
        int $companyId,
    ): void {
        if ($customFields === null || $customFields === []) {
            return;
        }

        $user = $request->user();

        abort_unless(
            app(CustomFieldEntityLocator::class)->find($entity, $entityId, $companyId, $user instanceof User ? $user : null) !== null,
            404,
        );

        try {
            app(CustomFieldValueService::class)->setValues($customFields, $entity, $entityId, $companyId);
        } catch (ValidationException $e) {
            // Service memakai kunci `values.{code}` (kontrak PR2). Entity mengekspos `custom_fields.{code}`
            // (kontrak request), jadi kunci dipetakan ulang agar klien hanya melihat satu bentuk error.
            throw ValidationException::withMessages($this->remapErrorKeys($e->errors()));
        }
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, array<int, string>>
     */
    private function remapErrorKeys(array $errors): array
    {
        $remapped = [];

        foreach ($errors as $key => $messages) {
            $newKey = str_starts_with($key, 'values.') ? 'custom_fields.' . substr($key, strlen('values.')) : $key;
            $remapped[$newKey] = $messages;
        }

        return $remapped;
    }
}

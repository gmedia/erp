<?php

namespace App\Http\Resources\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Menambahkan `custom_fields` (nilai bertipe, di-cast sesuai tipe definisi) ke resource entity
 * (T6A-PR4, #1416).
 *
 * Tanpa definisi aktif untuk entity pada perusahaan aktif, kunci TIDAK ditambahkan sama sekali
 * sehingga respons identik dengan perilaku sebelumnya. Nilai dibaca lewat `CustomFieldValueService`
 * (BCMath untuk decimal, tipe ketat), tanpa logika tipe duplikat di resource.
 */
trait ExposesCustomFields
{
    /**
     * Entity whitelist resource ini (kunci sama dengan `CustomFieldDefinition::ENTITIES`).
     */
    abstract protected function customFieldEntity(): string;

    /**
     * @return array<string, int|string|bool|null>|null
     */
    protected function customFieldsPayload(Request $request): ?array
    {
        $model = $this->resource;

        if (! $model instanceof Model) {
            return null;
        }

        // Perusahaan dari record bila ada kolomnya. Employee tidak punya kolom `company_id`: perusahaan
        // diambil dari atribut request yang SUDAH di-resolve middleware/controller (bukan resolve ulang
        // dengan query), agar filter `?company_id=` lintas perusahaan pada endpoint baca tidak memicu 403.
        $recordCompany = $model->getAttribute('company_id');
        $companyId = is_numeric($recordCompany)
            ? (int) $recordCompany
            : $this->resolvedRequestCompanyId($request);

        if ($companyId === null) {
            return null;
        }

        $hasDefinitions = CustomFieldDefinition::query()
            ->where('company_id', (int) $companyId)
            ->where('entity', $this->customFieldEntity())
            ->where('is_active', true)
            ->exists();

        if (! $hasDefinitions) {
            return null;
        }

        return app(CustomFieldValueService::class)
            ->getValues($this->customFieldEntity(), (int) $model->getKey(), (int) $companyId);
    }

    /**
     * @return array<string, int|string|bool|null>|null null = tidak ada definisi (kunci disembunyikan)
     */
    /**
     * Perusahaan yang sudah di-resolve untuk request ini (atribut diisi resolver/middleware). Tidak pernah
     * memicu resolve ulang yang bisa melempar 403 pada endpoint baca.
     */
    private function resolvedRequestCompanyId(Request $request): ?int
    {
        $resolved = $request->attributes->get(CompanyScopeResolver::ATTRIBUTE);

        return is_int($resolved) ? $resolved : null;
    }
}

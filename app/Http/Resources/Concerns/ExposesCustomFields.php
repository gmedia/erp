<?php

namespace App\Http\Resources\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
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
    private const CUSTOM_FIELD_DEFINITIONS_ATTRIBUTE = '_custom_field_definitions';

    /**
     * Entity whitelist resource ini (kunci sama dengan `CustomFieldDefinition::ENTITIES`).
     */
    abstract protected function customFieldEntity(): string;

    /**
     * @return array<string, int|string|bool|null>|null null = tidak ada definisi (kunci disembunyikan)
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

        $definitions = $this->memoizedActiveDefinitions($request, (int) $companyId);

        if ($definitions->isEmpty()) {
            return null;
        }

        return app(CustomFieldValueService::class)
            ->getValues($this->customFieldEntity(), (int) $model->getKey(), (int) $companyId, $definitions);
    }

    /**
     * Definisi aktif entity untuk satu perusahaan, dimemoize per request. Satu query dipakai untuk seluruh
     * baris pada respons index (bukan N+1 per resource). Cache disimpan di atribut request, jadi tidak
     * bocor antar request (Octane) maupun antar test.
     *
     * @return EloquentCollection<int, CustomFieldDefinition>
     */
    private function memoizedActiveDefinitions(Request $request, int $companyId): EloquentCollection
    {
        $key = self::CUSTOM_FIELD_DEFINITIONS_ATTRIBUTE . '.' . $this->customFieldEntity() . '.' . $companyId;

        $cached = $request->attributes->get($key);

        if ($cached instanceof EloquentCollection) {
            return $cached;
        }

        $definitions = CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $this->customFieldEntity())
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $request->attributes->set($key, $definitions);

        return $definitions;
    }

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

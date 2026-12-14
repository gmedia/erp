<?php

namespace App\Http\Controllers\CustomFields;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomFields\IndexCustomFieldValuesRequest;
use App\Http\Requests\CustomFields\SetCustomFieldValuesRequest;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Services\CustomFields\CustomFieldEntityLocator;
use App\Services\CustomFields\CustomFieldValueService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Nilai field kustom per record entity (T6A-PR3, #1415).
 *
 * - Record route-bound dicari lewat `CustomFieldEntityLocator` (perusahaan + cabang). Tidak ada / milik
 *   perusahaan lain / cabang tak diizinkan -> 404 seragam, dan itu dicek SEBELUM body divalidasi.
 * - Penulisan lewat `CustomFieldValueService::setValues()` (all-or-nothing, BCMath, tipe ketat) dalam
 *   satu transaksi. Definisi di luar perusahaan/entity -> 422 seragam (tanpa oracle keberadaan).
 * - Daftar nilai per definisi hanya memuat record yang masih terlihat oleh user; di luar scope -> 200 kosong.
 */
class CustomFieldValueController extends Controller
{
    use ResolvesCompanyScope;

    public function show(IndexCustomFieldValuesRequest $request, CustomFieldValueService $values, CustomFieldEntityLocator $locator): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $entity = (string) $request->validated('entity');
        $entityId = (int) $request->validated('entityId');

        $this->ensureEntityVisible($locator, $entity, $entityId, $companyId, $request);

        return response()->json([
            'data' => [
                'entity' => $entity,
                'entity_id' => $entityId,
                'values' => $values->getValues($entity, $entityId, $companyId),
            ],
        ]);
    }

    public function update(
        SetCustomFieldValuesRequest $request,
        string $entity,
        int $entityId,
        CustomFieldValueService $values,
        CustomFieldEntityLocator $locator,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);

        $this->ensureEntityVisible($locator, $entity, $entityId, $companyId, $request);

        $definitions = CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->where('entity', $entity)
            ->where('is_active', true)
            ->get()
            ->all();

        // Definisi asing (id/code tidak ada di perusahaan+entity aktif) -> 422 seragam, bukan 404.
        $byCode = $request->valuesByCode($definitions);

        $result = DB::transaction(fn (): array => $values->setValues($byCode, $entity, $entityId, $companyId));

        return response()->json([
            'data' => [
                'entity' => $entity,
                'entity_id' => $entityId,
                'values' => $result,
            ],
        ]);
    }

    /**
     * Nilai per definisi, dibatasi ke record yang masih terlihat user (perusahaan + cabang).
     */
    public function indexByDefinition(Request $request, CustomFieldDefinition $customField, CustomFieldEntityLocator $locator): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        if ((int) $customField->company_id !== $companyId) {
            abort(404);
        }

        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);
        $user = $request->user();
        $values = app(CustomFieldValueService::class);

        $rows = CustomFieldValue::query()
            ->where('custom_field_definition_id', $customField->id)
            ->where('entity', $customField->entity)
            ->orderBy('id')
            ->paginate($perPage);

        // Hanya record yang masih terlihat (perusahaan + cabang) yang ikut terkirim. Baris di luar scope
        // disaring dari halaman ini: tidak ada oracle keberadaan. `meta` mencerminkan halaman SQL, bukan total
        // yang sudah disaring, agar tidak ada angka total yang menyesatkan.
        $visible = collect($rows->items())
            ->filter(fn (CustomFieldValue $row): bool => $locator->find($customField->entity, (int) $row->entity_id, $companyId, $user) !== null)
            ->map(fn (CustomFieldValue $row): array => [
                'entity' => $row->entity,
                'entity_id' => (int) $row->entity_id,
                'value' => $values->typedValue($customField, $row),
            ])
            ->values();

        return response()->json([
            'data' => $visible,
            'meta' => [
                'current_page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'last_page' => $rows->lastPage(),
            ],
        ]);
    }

    /**
     * Kontrak PR3: definisi/record perusahaan lain disembunyikan sebagai 404 (anti-oracle keberadaan),
     * bukan 403 `company.scope_forbidden` dari trait.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * 404 seragam bila record tidak terlihat. Entity di luar whitelist sudah ditolak 422 di FormRequest.
     */
    private function ensureEntityVisible(CustomFieldEntityLocator $locator, string $entity, int $entityId, int $companyId, Request $request): void
    {
        if (! $locator->isSupported($entity)) {
            throw ApiErrorException::translated(422, 'custom_field.entity_unsupported', 'custom_fields.entity_unsupported');
        }

        if ($locator->find($entity, $entityId, $companyId, $request->user()) === null) {
            abort(404);
        }
    }
}

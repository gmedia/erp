<?php

namespace App\Http\Controllers\CustomFields;

use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Exceptions\ApiErrorException;
use App\Exports\CustomFields\CustomFieldDefinitionExport;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomFields\ExportCustomFieldDefinitionsRequest;
use App\Http\Requests\CustomFields\ImportCustomFieldDefinitionsRequest;
use App\Http\Requests\CustomFields\SaveCustomFieldDefinitionRequest;
use App\Http\Resources\CustomFields\CustomFieldDefinitionResource;
use App\Imports\CustomFields\CustomFieldDefinitionImport;
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldValueService;
use App\Support\ExportStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Definisi field kustom (T6A-PR1, #1413). Semua record dikunci ke perusahaan aktif: record milik perusahaan
 * lain ditolak 404 seragam oleh middleware company-scope SEBELUM validasi (anti-oracle).
 *
 * `destroy` menolak 422 `custom_field.in_use` bila definisi masih punya nilai (T6A-PR2, #1414).
 */
class CustomFieldDefinitionController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $definitions = CustomFieldDefinition::query()
            ->where('company_id', $companyId)
            ->when($request->filled('entity'), fn (Builder $query) => $query->where('entity', (string) $request->query('entity')))
            ->when($request->filled('type'), fn (Builder $query) => $query->where('type', (string) $request->query('type')))
            ->when(
                $request->has('is_active') && $request->query('is_active') !== '',
                fn (Builder $query) => $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN)),
            )
            ->orderBy('entity')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(min(max((int) $request->query('per_page', 15), 1), 100));

        return CustomFieldDefinitionResource::collection($definitions)->response();
    }

    /**
     * Ekspor definisi perusahaan aktif ke Excel (T6A-PR7, #1419). Berkas disimpan di disk ekspor,
     * respons `{url, filename}` seperti ekspor modul lain.
     */
    public function export(ExportCustomFieldDefinitionsRequest $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $entity = $request->filled('entity') ? (string) $request->query('entity') : null;

        $filename = 'custom_field_definitions_export_' . now()->format('Y-m-d_H-i-s') . '.xlsx';
        $filePath = 'exports/' . $filename;

        ExportStorage::store(new CustomFieldDefinitionExport($companyId, $entity), $filePath);

        return response()->json([
            'url' => ExportStorage::url($filePath),
            'filename' => $filename,
        ]);
    }

    /**
     * Impor definisi dari Excel (T6A-PR7, #1419). Idempoten per (perusahaan, entity, code); baris invalid
     * dilaporkan tanpa menggagalkan baris valid.
     */
    public function import(ImportCustomFieldDefinitionsRequest $request, ConsumeImportSpreadsheetAction $consume): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $summary = $consume->executeFromRequest(
            $request,
            function (UploadedFile $file) use ($companyId): array {
                $importer = new CustomFieldDefinitionImport($companyId);
                Excel::import($importer, $file);

                return [
                    'created' => $importer->created,
                    'updated' => $importer->updated,
                    'errors' => $importer->errors,
                ];
            },
        );

        return response()->json($summary);
    }

    public function store(SaveCustomFieldDefinitionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['company_id'] = $this->activeCompanyId($request);

        $definition = CustomFieldDefinition::query()->create($validated);

        return (new CustomFieldDefinitionResource($definition->refresh()))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, CustomFieldDefinition $customField): JsonResponse
    {
        $this->ensureRecordAccessible($request, $customField);

        return (new CustomFieldDefinitionResource($customField))->response();
    }

    public function update(SaveCustomFieldDefinitionRequest $request, CustomFieldDefinition $customField): JsonResponse
    {
        $this->ensureRecordAccessible($request, $customField);

        $customField->update($request->validated());

        return (new CustomFieldDefinitionResource($customField->refresh()))->response();
    }

    public function destroy(Request $request, CustomFieldDefinition $customField, CustomFieldValueService $values): JsonResponse
    {
        $this->ensureRecordAccessible($request, $customField);

        // Definisi yang masih punya nilai ditolak 422 terlokalisasi (bukan error FK mentah). FK RESTRICT tetap
        // menjadi pengaman terakhir bila ada jalur lain yang lolos guard ini.
        if ($values->definitionHasValues($customField->id)) {
            throw ApiErrorException::translated(422, 'custom_field.in_use', 'custom_fields.value_in_use');
        }

        $customField->delete();

        return response()->json(null, 204);
    }

    /**
     * Record route-bound milik perusahaan lain -> 404 seragam (anti-oracle), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRecordAccessible(Request $request, CustomFieldDefinition $definition): void
    {
        if ((int) $definition->company_id !== $this->activeCompanyId($request)) {
            abort(404);
        }
    }
}

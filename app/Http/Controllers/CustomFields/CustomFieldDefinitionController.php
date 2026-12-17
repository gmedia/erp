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
use App\Models\CustomFieldDefinition;
use App\Services\CustomFields\CustomFieldSpreadsheet;
use App\Services\CustomFields\CustomFieldValueService;
use App\Support\ExportStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * Definisi field kustom (T6A-PR1, #1413; v2 #1637). Semua record dikunci ke perusahaan aktif: record
 * milik perusahaan lain ditolak 404 seragam oleh middleware company-scope SEBELUM validasi (anti-oracle).
 *
 * `destroy` menolak 422 `custom_field.in_use` bila definisi masih punya nilai (T6A-PR2, #1414).
 * Respons definisi menyertakan `visibility_rule` (aditif v2). Impor definisi v2 memakai instance controller
 * sebagai `ToCollection` reader agar kontrak impor lama tetap satu jalur (satu kelas per berkas).
 */
class CustomFieldDefinitionController extends Controller implements SkipsEmptyRows, ToCollection, WithHeadingRow
{
    use ResolvesCompanyScope;

    /** @var list<array{row: int, message: string}> */
    public array $importErrors = [];

    public int $importCreated = 0;

    public int $importUpdated = 0;

    private int $importCompanyId = 0;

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

        $models = $definitions->getCollection()->values();
        $response = CustomFieldDefinitionResource::collection($definitions)->response();
        /** @var array<string, mixed> $payload */
        $payload = $response->getData(true);
        $payload['data'] = $models
            ->map(fn (CustomFieldDefinition $definition): array => $this->definitionData($request, $definition))
            ->all();

        return response()->json($payload, $response->getStatusCode());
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
     * Impor definisi dari Excel (T6A-PR7, #1419; v2 #1637). Idempoten per (perusahaan, entity, code);
     * baris invalid dilaporkan tanpa menggagalkan baris valid. Siklus dependensi ditolak per baris.
     */
    public function import(ImportCustomFieldDefinitionsRequest $request, ConsumeImportSpreadsheetAction $consume): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $summary = $consume->executeFromRequest(
            $request,
            function (UploadedFile $file) use ($companyId): array {
                $this->importCompanyId = $companyId;
                $this->importErrors = [];
                $this->importCreated = 0;
                $this->importUpdated = 0;

                Excel::import($this, $file);

                return [
                    'created' => $this->importCreated,
                    'updated' => $this->importUpdated,
                    'errors' => $this->importErrors,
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

        return $this->definitionResponse($request, $definition->refresh(), 201);
    }

    public function show(Request $request, CustomFieldDefinition $customField): JsonResponse
    {
        $this->ensureRecordAccessible($request, $customField);

        return $this->definitionResponse($request, $customField);
    }

    public function update(SaveCustomFieldDefinitionRequest $request, CustomFieldDefinition $customField): JsonResponse
    {
        $this->ensureRecordAccessible($request, $customField);

        $customField->update($request->validated());

        return $this->definitionResponse($request, $customField->refresh());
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

    public function collection(Collection $rows): void
    {
        CustomFieldSpreadsheet::assertWithinRowLimit($rows->count());

        foreach ($rows->values() as $index => $row) {
            $this->importRow(is_array($row) ? $row : $row->toArray(), $index + 1);
        }
    }

    /**
     * Record route-bound milik perusahaan lain -> 404 seragam (anti-oracle), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function definitionData(Request $request, CustomFieldDefinition $definition): array
    {
        return [
            ...(new CustomFieldDefinitionResource($definition))->toArray($request),
            'visibility_rule' => $definition->visibility_rule ?? null,
        ];
    }

    private function definitionResponse(Request $request, CustomFieldDefinition $definition, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->definitionData($request, $definition)], $status);
    }

    private function ensureRecordAccessible(Request $request, CustomFieldDefinition $definition): void
    {
        if ((int) $definition->company_id !== $this->activeCompanyId($request)) {
            abort(404);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function importRow(array $row, int $line): void
    {
        $data = $this->normalizeImportRow($row);

        if ($data === null) {
            $this->importErrors[] = ['row' => $line, 'message' => __('custom_fields.import_json_invalid')];

            return;
        }

        $validator = Validator::make($data, $this->importRules());

        if ($validator->fails()) {
            $this->importErrors[] = ['row' => $line, 'message' => $validator->errors()->first()];

            return;
        }

        try {
            $existing = CustomFieldDefinition::query()
                ->where('company_id', $this->importCompanyId)
                ->where('entity', $data['entity'])
                ->where('code', $data['code'])
                ->first();

            $contractErrors = CustomFieldDefinition::contractErrors($data, $existing, $this->importCompanyId);

            if ($contractErrors !== []) {
                $field = array_key_first($contractErrors);
                $key = $contractErrors[$field][0] ?? 'custom_fields.options_not_allowed_for_type';
                $this->importErrors[] = ['row' => $line, 'message' => __($key)];

                return;
            }

            DB::transaction(function () use ($data, $existing): void {
                if ($existing === null) {
                    CustomFieldDefinition::query()->create([...$data, 'company_id' => $this->importCompanyId]);
                    $this->importCreated++;

                    return;
                }

                $existing->update($data);
                $this->importUpdated++;
            });
        } catch (ApiErrorException $exception) {
            $this->importErrors[] = ['row' => $line, 'message' => $exception->getMessage()];
        } catch (Throwable) {
            $this->importErrors[] = ['row' => $line, 'message' => __('custom_fields.import_row_failed')];
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function normalizeImportRow(array $row): ?array
    {
        $options = $this->decodeImportJson($row['options'] ?? null);
        $validation = $this->decodeImportJson($row['validation'] ?? null);
        $visibilityRule = $this->decodeImportJson($row['visibility_rule'] ?? null);

        if ($options === false || $validation === false || $visibilityRule === false) {
            return null;
        }

        return [
            'entity' => CustomFieldSpreadsheet::text($row['entity'] ?? null),
            'code' => CustomFieldSpreadsheet::text($row['code'] ?? null),
            'label' => CustomFieldSpreadsheet::text($row['label'] ?? null),
            'type' => CustomFieldSpreadsheet::text($row['type'] ?? null),
            'options' => $options,
            'validation' => $validation,
            'visibility_rule' => $visibilityRule,
            'required' => CustomFieldSpreadsheet::toBool($row['required'] ?? 0) ?? false,
            'is_active' => CustomFieldSpreadsheet::toBool($row['is_active'] ?? 1) ?? true,
            'sort_order' => ($row['sort_order'] ?? null) === null || $row['sort_order'] === ''
                ? 0
                : (int) $row['sort_order'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function importRules(): array
    {
        return [
            'entity' => ['required', 'string', 'in:' . implode(',', CustomFieldDefinition::ENTITIES)],
            'code' => ['required', 'string', 'regex:' . SaveCustomFieldDefinitionRequest::CODE_PATTERN],
            'label' => ['required', 'string', 'max:150'],
            'type' => ['required', 'string', 'in:' . implode(',', CustomFieldDefinition::TYPES)],
            'options' => ['nullable', 'array'],
            'validation' => ['nullable', 'array'],
            'visibility_rule' => ['nullable', 'array'],
            'required' => ['boolean'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer', 'min:0', 'max:65535'],
        ];
    }

    /**
     * @return array<array-key, mixed>|null|false
     */
    private function decodeImportJson(mixed $raw): array|null|false
    {
        $text = CustomFieldSpreadsheet::text($raw);

        if ($text === null) {
            return null;
        }

        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : false;
    }
}

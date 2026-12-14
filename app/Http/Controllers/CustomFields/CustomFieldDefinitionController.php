<?php

namespace App\Http\Controllers\CustomFields;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\CustomFields\SaveCustomFieldDefinitionRequest;
use App\Http\Resources\CustomFields\CustomFieldDefinitionResource;
use App\Models\CustomFieldDefinition;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Definisi field kustom (T6A-PR1, #1413). Semua record dikunci ke perusahaan aktif: record milik perusahaan
 * lain ditolak 404 seragam oleh middleware company-scope SEBELUM validasi (anti-oracle).
 *
 * Belum ada tabel nilai (PR2), jadi `destroy` belum memerlukan guard "masih dipakai". Guard itu
 * ditambahkan bersama tabel nilai di PR2.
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

    public function destroy(Request $request, CustomFieldDefinition $customField): JsonResponse
    {
        $this->ensureRecordAccessible($request, $customField);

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

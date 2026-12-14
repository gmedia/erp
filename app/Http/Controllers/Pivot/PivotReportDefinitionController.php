<?php

namespace App\Http\Controllers\Pivot;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pivot\StorePivotReportDefinitionRequest;
use App\Http\Requests\Pivot\UpdatePivotReportDefinitionRequest;
use App\Models\PivotReportDefinition;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD definisi laporan pivot (T6A-PR8, #1420). Permission: pivot_report.create|edit|delete.
 *
 * Anti-IDOR: definisi milik perusahaan lain disembunyikan 404 (seragam) oleh middleware
 * ResolvesCompanyScope SEBELUM validasi; daftar dibatasi CompanyQueryScope.
 */
class PivotReportDefinitionController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $items = PivotReportDefinition::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->orderBy('name')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function show(PivotReportDefinition $pivotReportDefinition): JsonResponse
    {
        return response()->json(['data' => $pivotReportDefinition]);
    }

    public function store(StorePivotReportDefinitionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);

        $definition = PivotReportDefinition::query()->create([
            'company_id' => $companyId,
            'name' => $validated['name'],
            'dataset' => $validated['dataset'],
            'config' => $validated['config'],
            'is_shared' => (bool) ($validated['is_shared'] ?? false),
            'created_by' => $request->user()?->id,
        ]);

        return response()->json(['data' => $definition], 201);
    }

    public function update(UpdatePivotReportDefinitionRequest $request, PivotReportDefinition $pivotReportDefinition): JsonResponse
    {
        $validated = array_filter(
            $request->validated(),
            static fn (mixed $value): bool => $value !== null,
        );

        $pivotReportDefinition->update($validated);

        return response()->json(['data' => $pivotReportDefinition->refresh()]);
    }

    public function destroy(PivotReportDefinition $pivotReportDefinition): JsonResponse
    {
        $pivotReportDefinition->delete();

        return response()->json(null, 204);
    }

    /**
     * Definisi milik perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }
}

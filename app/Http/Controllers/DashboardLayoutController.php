<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Dashboard\UpdateDashboardLayoutRequest;
use App\Models\UserDashboardLayout;
use App\Services\Dashboard\DashboardWidgetCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Layout widget dasbor per pengguna per perusahaan aktif (#2308).
 *
 * Tidak memakai izin modul: endpoint selalu dibatasi ke `auth()->id()` + perusahaan aktif,
 * sehingga pengguna hanya dapat membaca/mengubah layout miliknya sendiri.
 */
class DashboardLayoutController extends Controller
{
    use ResolvesCompanyScope;

    public function show(Request $request): JsonResponse
    {
        $userId = (int) $request->user()?->getAuthIdentifier();
        $companyId = $this->activeCompanyId($request);

        $record = $this->findLayout($userId, $companyId);

        if ($record === null) {
            return response()->json([
                'data' => $this->payload(DashboardWidgetCatalog::defaultWidgets(), false),
            ]);
        }

        $stored = $record->layout_json['widgets'] ?? null;

        return response()->json([
            'data' => $this->payload(
                is_array($stored) ? DashboardWidgetCatalog::normalize($stored) : DashboardWidgetCatalog::defaultWidgets(),
                true,
            ),
        ]);
    }

    public function update(UpdateDashboardLayoutRequest $request): JsonResponse
    {
        $userId = (int) $request->user()?->getAuthIdentifier();
        $companyId = $this->activeCompanyId($request);
        $validated = $request->validated();
        $widgets = DashboardWidgetCatalog::normalize(
            is_array($validated['widgets'] ?? null) ? $validated['widgets'] : [],
        );

        UserDashboardLayout::query()->updateOrCreate(
            ['user_id' => $userId, 'company_id' => $companyId],
            ['layout_json' => ['widgets' => $widgets]],
        );

        return response()->json([
            'data' => $this->payload($widgets, true),
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $userId = (int) $request->user()?->getAuthIdentifier();
        $companyId = $this->activeCompanyId($request);

        UserDashboardLayout::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->delete();

        return response()->json([
            'data' => $this->payload(DashboardWidgetCatalog::defaultWidgets(), false),
        ]);
    }

    private function findLayout(int $userId, int $companyId): ?UserDashboardLayout
    {
        return UserDashboardLayout::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->first();
    }

    /**
     * @param  list<array{widget_key: string, visible: bool, size: string, position: int}>  $widgets
     * @return array{widgets: list<array{widget_key: string, visible: bool, size: string, position: int}>, catalog: list<array{widget_key: string, label: string, default_size: string}>, customized: bool}
     */
    private function payload(array $widgets, bool $customized): array
    {
        return [
            'widgets' => $widgets,
            'catalog' => DashboardWidgetCatalog::catalog(),
            'customized' => $customized,
        ];
    }
}

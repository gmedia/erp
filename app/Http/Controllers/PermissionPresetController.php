<?php

namespace App\Http\Controllers;

use App\Actions\PermissionPresets\ApplyPermissionPresetAction;
use App\Actions\PermissionPresets\SavePermissionPresetAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\GuardsRouteEmployee;
use App\Http\Requests\PermissionPresets\ApplyPermissionPresetRequest;
use App\Http\Requests\PermissionPresets\SavePermissionPresetRequest;
use App\Http\Resources\PermissionPresets\PermissionPresetResource;
use App\Models\Employee;
use App\Models\PermissionPreset;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Paket izin siap pakai (#2039). URL publik memakai `ulid` (Rule 10).
 *
 * Paket perusahaan lain dijawab 404, karyawan di luar perusahaan atau cabang pengguna juga 404, dan `preset_id` milik
 * perusahaan lain 403; ketiganya sebelum FormRequest divalidasi.
 */
class PermissionPresetController extends Controller
{
    use GuardsRouteEmployee;

    public function index(Request $request): JsonResponse
    {
        $presets = PermissionPreset::query()
            ->visibleToCompany($this->activeCompanyId($request))
            ->with('permissions')
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return PermissionPresetResource::collection($presets)->response();
    }

    public function store(SavePermissionPresetRequest $request, SavePermissionPresetAction $save): JsonResponse
    {
        $preset = new PermissionPreset(['company_id' => $this->activeCompanyId($request), 'is_system' => false]);

        return (new PermissionPresetResource($save->execute($preset, $request->validated())))
            ->response()
            ->setStatusCode(201);
    }

    public function show(PermissionPreset $preset): JsonResponse
    {
        return (new PermissionPresetResource($preset->load('permissions')))->response();
    }

    public function update(SavePermissionPresetRequest $request, PermissionPreset $preset, SavePermissionPresetAction $save): JsonResponse
    {
        $this->ensureEditable($preset);

        return (new PermissionPresetResource($save->execute($preset, $request->validated())))->response();
    }

    public function destroy(PermissionPreset $preset): JsonResponse
    {
        $this->ensureEditable($preset);

        return DB::transaction(function () use ($preset): JsonResponse {
            activity('permission_preset')
                ->performedOn($preset)
                ->withProperties($preset->only(['code', 'name']))
                ->log('permission_preset.deleted');

            return $this->destroyModel($preset);
        });
    }

    public function apply(ApplyPermissionPresetRequest $request, Employee $employee, ApplyPermissionPresetAction $apply): JsonResponse
    {
        $preset = PermissionPreset::query()
            ->visibleToCompany($this->activeCompanyId($request))
            ->findOrFail($request->integer('preset_id'));

        /** @var User $actor */
        $actor = $request->user();

        return response()->json([
            'message' => __('permission_presets.applied'),
            'data' => $apply->execute($employee, $preset, $request->string('mode')->toString(), $actor),
        ]);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * @return array<string, class-string<PermissionPreset>>
     */
    protected function payloadReferences(): array
    {
        return ['preset_id' => PermissionPreset::class];
    }

    private function ensureEditable(PermissionPreset $preset): void
    {
        if ($preset->is_system) {
            throw ApiErrorException::translated(422, 'permission_preset.system_read_only', 'permission_presets.system_read_only');
        }
    }
}

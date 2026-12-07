<?php

namespace App\Http\Controllers\Hr;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ParsesStrictPositiveInt;
use App\Http\Requests\Hr\SaveLeaveTypeRequest;
use App\Http\Resources\Hr\LeaveTypeResource;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Jenis cuti (T3A-PR3a, #1046). URL publik memakai `ulid` (Rule 10).
 * Jenis yang masih dipakai saldo atau pengajuan tidak dapat dihapus (422 `hr.leave_type_in_use`).
 */
class LeaveTypeController extends Controller
{
    use ParsesStrictPositiveInt;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($this->intQuery($request, 'per_page') ?? 15, 1), 100);
        $search = $this->stringParam($request, 'search');
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $isActive = $this->boolParam($request, 'is_active');

        $types = LeaveType::query()
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $sub) => $sub
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->when($isActive !== null, fn (Builder $q) => $q->where('is_active', $isActive))
            ->orderBy('code')
            ->paginate($perPage);

        return LeaveTypeResource::collection($types)->response();
    }

    public function show(LeaveType $leaveType): JsonResponse
    {
        return (new LeaveTypeResource($leaveType))->response();
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validated($request, SaveLeaveTypeRequest::rulesFor(isCreate: true));

        $type = LeaveType::query()->create($validated)->refresh();

        return (new LeaveTypeResource($type))->response()->setStatusCode(201);
    }

    public function update(Request $request, LeaveType $leaveType): JsonResponse
    {
        $validated = $this->validated($request, SaveLeaveTypeRequest::rulesFor(isCreate: false, ignoreId: $leaveType->id));

        $leaveType->update($validated);

        return (new LeaveTypeResource($leaveType->refresh()))->response();
    }

    public function destroy(LeaveType $leaveType): JsonResponse
    {
        return DB::transaction(function () use ($leaveType): JsonResponse {
            /** @var LeaveType $locked */
            $locked = LeaveType::query()->whereKey($leaveType->id)->lockForUpdate()->firstOrFail();

            if ($locked->balances()->exists() || $locked->requests()->exists()) {
                throw ApiErrorException::translated(422, 'hr.leave_type_in_use', 'hr.leave_type_in_use');
            }

            return $this->destroyModel($locked);
        });
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        return validator($request->all(), $rules)->validate();
    }

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }

    private function boolParam(Request $request, string $key): ?bool
    {
        $value = $request->query($key);

        return is_string($value) ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
    }
}

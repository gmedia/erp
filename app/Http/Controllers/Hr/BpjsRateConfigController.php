<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\BpjsRateConfigRequest;
use App\Http\Resources\Hr\BpjsRateConfigResource;
use App\Models\BpjsRateConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD tarif BPJS (T3A-PR4, #1037). Route key `ulid`.
 */
class BpjsRateConfigController extends Controller
{
    use ResolvesListPerPage;

    public function index(Request $request): JsonResponse
    {
        $query = BpjsRateConfig::query()->orderBy('program')->orderByDesc('effective_from');

        $program = $request->input('program');

        if (is_string($program) && $program !== '') {
            $query->where('program', $program);
        }

        return BpjsRateConfigResource::collection($query->paginate($this->listPerPage($request, 100)))->response();
    }

    public function store(BpjsRateConfigRequest $request): JsonResponse
    {
        $row = BpjsRateConfig::query()->create($request->validated());

        return (new BpjsRateConfigResource($row))->response()->setStatusCode(201);
    }

    public function show(BpjsRateConfig $bpjsRateConfig): JsonResponse
    {
        return (new BpjsRateConfigResource($bpjsRateConfig))->response();
    }

    public function update(BpjsRateConfigRequest $request, BpjsRateConfig $bpjsRateConfig): JsonResponse
    {
        $bpjsRateConfig->update($request->validated());

        return (new BpjsRateConfigResource($bpjsRateConfig))->response();
    }

    public function destroy(BpjsRateConfig $bpjsRateConfig): JsonResponse
    {
        return $this->destroyModel($bpjsRateConfig);
    }
}

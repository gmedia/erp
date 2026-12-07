<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\Pph21PtkpConfigRequest;
use App\Http\Resources\Hr\Pph21PtkpConfigResource;
use App\Models\Pph21PtkpConfig;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD konfigurasi PTKP & Biaya Jabatan (T3A-PR4, #1037). Route key `ulid`.
 */
class Pph21PtkpConfigController extends Controller
{
    use ResolvesListPerPage;

    public function index(Request $request): JsonResponse
    {
        $query = Pph21PtkpConfig::query()->orderBy('ptkp_code')->orderByDesc('effective_from');

        $code = $request->input('ptkp_code');

        if (is_string($code) && $code !== '') {
            $query->where('ptkp_code', $code);
        }

        return Pph21PtkpConfigResource::collection($query->paginate($this->listPerPage($request, 100)))->response();
    }

    public function store(Pph21PtkpConfigRequest $request): JsonResponse
    {
        $row = Pph21PtkpConfig::query()->create($request->validated());

        return (new Pph21PtkpConfigResource($row))->response()->setStatusCode(201);
    }

    public function show(Pph21PtkpConfig $pph21PtkpConfig): JsonResponse
    {
        return (new Pph21PtkpConfigResource($pph21PtkpConfig))->response();
    }

    public function update(Pph21PtkpConfigRequest $request, Pph21PtkpConfig $pph21PtkpConfig): JsonResponse
    {
        $pph21PtkpConfig->update($request->validated());

        return (new Pph21PtkpConfigResource($pph21PtkpConfig))->response();
    }

    public function destroy(Pph21PtkpConfig $pph21PtkpConfig): JsonResponse
    {
        return $this->destroyModel($pph21PtkpConfig);
    }
}

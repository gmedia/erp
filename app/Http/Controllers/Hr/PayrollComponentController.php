<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Hr\Concerns\ResolvesListPerPage;
use App\Http\Requests\Hr\PayrollComponentRequest;
use App\Http\Resources\Hr\PayrollComponentResource;
use App\Models\PayrollComponent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD komponen gaji (T3A-PR4, #1037). Route key `ulid`.
 */
class PayrollComponentController extends Controller
{
    use ResolvesListPerPage;

    public function index(Request $request): JsonResponse
    {
        $query = PayrollComponent::query()->orderBy('sort_order')->orderBy('code');

        if (is_string($request->input('type')) && $request->input('type') !== '') {
            $query->where('type', $request->input('type'));
        }

        $search = $this->listSearchTerm($request);

        if ($search !== '') {
            $pattern = $this->likePattern($search);
            $query->where(fn ($inner) => $inner->where('code', 'like', $pattern)->orWhere('name', 'like', $pattern));
        }

        return PayrollComponentResource::collection($query->paginate($this->listPerPage($request, 50)))->response();
    }

    public function store(PayrollComponentRequest $request): JsonResponse
    {
        $component = PayrollComponent::query()->create($request->validated());

        return (new PayrollComponentResource($component))->response()->setStatusCode(201);
    }

    public function show(PayrollComponent $payrollComponent): JsonResponse
    {
        return (new PayrollComponentResource($payrollComponent))->response();
    }

    public function update(PayrollComponentRequest $request, PayrollComponent $payrollComponent): JsonResponse
    {
        $payrollComponent->update($request->validated());

        return (new PayrollComponentResource($payrollComponent))->response();
    }

    public function destroy(PayrollComponent $payrollComponent): JsonResponse
    {
        return $this->destroyModel($payrollComponent);
    }
}

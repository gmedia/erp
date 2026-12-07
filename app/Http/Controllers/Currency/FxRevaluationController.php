<?php

namespace App\Http\Controllers\Currency;

use App\Actions\Currency\CreateFxRevaluationAction;
use App\Actions\Currency\DeleteFxRevaluationAction;
use App\Actions\Currency\IndexFxRevaluationsAction;
use App\Actions\Currency\PostFxRevaluationAction;
use App\Actions\Currency\PreviewFxRevaluationAction;
use App\Actions\Currency\ReverseFxRevaluationAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Currency\SaveFxRevaluationRequest;
use App\Http\Resources\Currency\FxRevaluationResource;
use App\Models\FxRevaluation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * API revaluasi kurs periode-akhir (T2A-PR5, #1031). Cakupan cabang ketat; cabang lain selalu 404 seragam.
 */
class FxRevaluationController extends Controller
{
    use ResolvesBranchScope;

    public function index(Request $request, IndexFxRevaluationsAction $action): AnonymousResourceCollection
    {
        $branchScope = $this->resolveBranchFromRequest($request);
        $filters = $request->only(['search', 'status', 'date_from', 'date_to', 'per_page']);

        return FxRevaluationResource::collection($action->execute($filters, $branchScope));
    }

    public function preview(SaveFxRevaluationRequest $request, PreviewFxRevaluationAction $action): JsonResponse
    {
        $branchId = $this->resolveWritableBranch($request);

        return response()->json(['data' => $action->execute($request->string('revaluation_date')->toString(), $branchId)]);
    }

    public function store(SaveFxRevaluationRequest $request, CreateFxRevaluationAction $action): JsonResponse
    {
        $branchId = $this->resolveWritableBranch($request);

        $revaluation = $action->execute([
            ...$request->validated(),
            'branch_id' => $branchId,
            'auto_reverse' => $request->boolean('auto_reverse'),
        ]);

        return (new FxRevaluationResource($revaluation))->response()->setStatusCode(201);
    }

    public function show(FxRevaluation $fxRevaluation): FxRevaluationResource
    {
        $this->abortUnlessInScope($fxRevaluation);

        return new FxRevaluationResource($fxRevaluation->load(['lines', 'branch:id,name']));
    }

    public function destroy(FxRevaluation $fxRevaluation, DeleteFxRevaluationAction $action): Response
    {
        $this->abortUnlessInScope($fxRevaluation);
        $action->execute($fxRevaluation->id);

        return response()->noContent();
    }

    public function post(FxRevaluation $fxRevaluation, PostFxRevaluationAction $action): FxRevaluationResource
    {
        $this->abortUnlessInScope($fxRevaluation);

        return new FxRevaluationResource($action->execute($fxRevaluation->id));
    }

    public function reverse(Request $request, FxRevaluation $fxRevaluation, ReverseFxRevaluationAction $action): FxRevaluationResource
    {
        $this->abortUnlessInScope($fxRevaluation);
        $reverseDate = $request->input('reverse_date');

        return new FxRevaluationResource($action->execute(
            $fxRevaluation->id,
            is_string($reverseDate) ? $reverseDate : null,
        ));
    }

    /**
     * Cabang penulisan: pengguna bercabang selalu dipaksa ke cabangnya (request diabaikan).
     * Revaluasi global (null) hanya untuk pengguna view_all_branches; selain itu 403.
     */
    private function resolveWritableBranch(Request $request): ?int
    {
        $requested = $request->input('branch_id');
        $requestedBranchId = is_numeric($requested) ? (int) $requested : null;

        // Revaluasi global (tanpa cabang) wajib view_all_branches. Diperiksa sebelum scoping, karena
        // resolveBranchScope memaksa pengguna bercabang ke cabangnya dan menelan permintaan null.
        if ($requested === null && ! $this->userCanViewAllBranches($request->user())) {
            throw ApiErrorException::translated(403, 'fx.global_revaluation_forbidden', 'fx.global_revaluation_forbidden');
        }

        return $this->resolveBranchScope($requestedBranchId);
    }

    /**
     * Baris cabang lain disamarkan sebagai 404 (tidak membocorkan keberadaan dokumen).
     */
    private function abortUnlessInScope(FxRevaluation $revaluation): void
    {
        $this->abortUnlessBranchInScope($revaluation->branch_id);
    }
}

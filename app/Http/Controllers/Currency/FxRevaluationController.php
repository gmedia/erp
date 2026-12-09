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
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Currency\ReverseFxRevaluationRequest;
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
    use ResolvesCompanyScope;

    public function index(Request $request, IndexFxRevaluationsAction $action): AnonymousResourceCollection
    {
        $branchScope = $this->resolveBranchFromRequest($request);

        // Query non-skalar (array) atau format tanggal tidak valid diabaikan, bukan 500.
        $filters = [
            'search' => $this->stringQuery($request, 'search'),
            'status' => $this->stringQuery($request, 'status'),
            'date_from' => $this->dateQuery($request, 'date_from'),
            'date_to' => $this->dateQuery($request, 'date_to'),
            'per_page' => $this->intQuery($request, 'per_page') ?? 15,
        ];

        return FxRevaluationResource::collection($action->execute($filters, $branchScope, $this->activeCompanyId($request)));
    }

    public function preview(SaveFxRevaluationRequest $request, PreviewFxRevaluationAction $action): JsonResponse
    {
        $this->activeCompanyId($request);
        $branchId = $this->resolveWritableBranch($request);

        return response()->json(['data' => $action->execute($request->string('revaluation_date')->toString(), $branchId)]);
    }

    public function store(SaveFxRevaluationRequest $request, CreateFxRevaluationAction $action): JsonResponse
    {
        $this->activeCompanyId($request);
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

    public function reverse(ReverseFxRevaluationRequest $request, FxRevaluation $fxRevaluation, ReverseFxRevaluationAction $action): FxRevaluationResource
    {
        $this->abortUnlessInScope($fxRevaluation);

        return new FxRevaluationResource($action->execute(
            $fxRevaluation->id,
            $request->input('reverse_date'),
        ));
    }

    /**
     * Parameter string skalar; array/objek/angka diabaikan (null).
     */
    private function stringQuery(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }

    /**
     * Tanggal Y-m-d kalender valid; selain itu diabaikan (null).
     */
    private function dateQuery(Request $request, string $key): ?string
    {
        $value = $this->stringQuery($request, $key);

        return $value !== null && SaveFxRevaluationRequest::isCalendarDate($value) ? $value : null;
    }

    /**
     * Integer positif dari query string; non-digit, array, atau nol dianggap tidak ada (null).
     */
    private function intQuery(Request $request, string $key): ?int
    {
        $value = $this->stringQuery($request, $key);

        if ($value === null || preg_match('/^[1-9]\d*\z/', $value) !== 1) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT) === false ? null : (int) $value;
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

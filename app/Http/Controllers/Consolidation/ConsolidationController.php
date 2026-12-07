<?php

namespace App\Http\Controllers\Consolidation;

use App\Actions\Consolidation\ExportConsolidationAction;
use App\Actions\Consolidation\RecomputeConsolidationAction;
use App\Actions\Consolidation\RunConsolidationAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Consolidation\ExportConsolidationRequest;
use App\Http\Requests\Consolidation\RunConsolidationRequest;
use App\Http\Requests\Consolidation\StoreConsolidationEliminationRequest;
use App\Http\Resources\Consolidation\ConsolidationEliminationResource;
use App\Http\Resources\Consolidation\ConsolidationRunResource;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Services\Consolidation\ConsolidationReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Konsolidasi grup (T4D-PR5, #1098). Seluruh rute dijaga `consolidation_report` (+ `.run` untuk aksi tulis)
 * DAN `view_all_companies`. Route key `ulid` (Rule 10).
 */
class ConsolidationController extends Controller
{
    private const RELATIONS = ['parentCompany', 'fiscalYear', 'reportingCurrency'];

    private const SORTABLE = ['run_number', 'as_of_date', 'status', 'created_at'];

    public function index(Request $request): JsonResponse
    {
        $sort = in_array($request->input('sort'), self::SORTABLE, true) ? (string) $request->input('sort') : 'created_at';
        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $status = $request->input('status');

        $runs = ConsolidationRun::query()
            ->with(self::RELATIONS)
            ->when(is_string($status) && in_array($status, ['draft', 'completed', 'locked'], true), fn ($query) => $query->where('status', $status))
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($perPage);

        return ConsolidationRunResource::collection($runs)->response();
    }

    public function store(RunConsolidationRequest $request, RunConsolidationAction $action): JsonResponse
    {
        $run = $action->execute($request->validated());

        return $this->present($run, 201);
    }

    public function show(ConsolidationRun $consolidationRun): JsonResponse
    {
        return $this->present($consolidationRun);
    }

    public function recompute(ConsolidationRun $consolidationRun, RecomputeConsolidationAction $action): JsonResponse
    {
        $this->ensureUnlocked($consolidationRun);

        return $this->present($action->execute($consolidationRun));
    }

    public function storeElimination(
        StoreConsolidationEliminationRequest $request,
        ConsolidationRun $consolidationRun,
        RecomputeConsolidationAction $recompute,
    ): JsonResponse {
        $this->ensureUnlocked($consolidationRun);

        DB::transaction(function () use ($request, $consolidationRun, $recompute): void {
            $consolidationRun->eliminations()->create([
                ...$request->validated(),
                'is_automatic' => false,
                'created_by' => Auth::id(),
            ]);

            $recompute->execute($consolidationRun);
        });

        return $this->present($consolidationRun->refresh(), 201);
    }

    public function destroyElimination(
        ConsolidationRun $consolidationRun,
        ConsolidationElimination $elimination,
        RecomputeConsolidationAction $recompute,
    ): JsonResponse {
        $this->ensureUnlocked($consolidationRun);

        if ((int) $elimination->consolidation_run_id !== $consolidationRun->id) {
            abort(404);
        }

        if ($elimination->is_automatic) {
            throw ApiErrorException::translated(422, 'consolidation.elimination_not_manual', 'consolidation.elimination_not_manual');
        }

        DB::transaction(function () use ($consolidationRun, $elimination, $recompute): void {
            $elimination->delete();
            $recompute->execute($consolidationRun);
        });

        return $this->present($consolidationRun->refresh());
    }

    public function lock(ConsolidationRun $consolidationRun): JsonResponse
    {
        $this->ensureUnlocked($consolidationRun);

        $consolidationRun->update([
            'status' => ConsolidationRun::STATUS_LOCKED,
            'locked_by' => Auth::id(),
            'locked_at' => now(),
        ]);

        return $this->present($consolidationRun->refresh());
    }

    public function export(ExportConsolidationRequest $request, ConsolidationRun $consolidationRun, ExportConsolidationAction $action): JsonResponse
    {
        $consolidationRun->load('reportingCurrency');

        return response()->json($action->execute(
            $consolidationRun,
            (string) ($request->validated('format') ?? 'xlsx'),
            (string) ($request->validated('statement') ?? 'trial_balance'),
        ));
    }

    private function ensureUnlocked(ConsolidationRun $run): void
    {
        if ($run->isLocked()) {
            throw ApiErrorException::translated(422, 'consolidation.run_locked', 'consolidation.run_locked');
        }
    }

    private function present(ConsolidationRun $run, int $status = 200): JsonResponse
    {
        $run->load([...self::RELATIONS, 'eliminations']);

        return response()->json([
            'data' => [
                ...(new ConsolidationRunResource($run))->resolve(),
                'rate_snapshots' => $run->rate_snapshots,
                'eliminations' => ConsolidationEliminationResource::collection($run->eliminations)->resolve(),
                'report' => app(ConsolidationReportService::class)->getReport($run),
            ],
        ], $status);
    }
}

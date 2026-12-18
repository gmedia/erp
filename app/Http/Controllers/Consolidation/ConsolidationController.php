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
use App\Support\Accounting\BookQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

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
        $bookCode = $request->input('book_code');

        $runs = ConsolidationRun::query()
            ->with(self::RELATIONS)
            ->when(is_string($status) && in_array($status, ['draft', 'completed', 'locked'], true), fn ($query) => $query->where('status', $status))
            ->when(is_string($bookCode) && trim($bookCode) !== '', fn ($query) => $query->where('book_code', BookQueryScope::normalizeBookCode($bookCode)))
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
        // Kunci baris + cek `locked` dilakukan di dalam action (transaksi yang sama) agar bebas TOCTOU.
        $run = $action->execute($consolidationRun);

        return $this->present($run);
    }

    public function storeElimination(
        StoreConsolidationEliminationRequest $request,
        ConsolidationRun $consolidationRun,
        RecomputeConsolidationAction $recompute,
    ): JsonResponse {
        $payload = $request->validated();

        $run = TransactionRetrier::run(function () use ($payload, $consolidationRun, $recompute): ConsolidationRun {
            $locked = $this->lockUnlockedRun($consolidationRun);

            $locked->eliminations()->create([
                ...$payload,
                'is_automatic' => false,
                'created_by' => Auth::id(),
            ]);

            return $recompute->execute($locked);
        }, 'concurrency.conflict');

        return $this->present($run, 201);
    }

    public function destroyElimination(
        ConsolidationRun $consolidationRun,
        ConsolidationElimination $elimination,
        RecomputeConsolidationAction $recompute,
    ): JsonResponse {
        $run = TransactionRetrier::run(function () use ($consolidationRun, $elimination, $recompute): ConsolidationRun {
            $locked = $this->lockUnlockedRun($consolidationRun);

            // Verifikasi ulang kepemilikan baris di bawah lock (baris bisa dihapus/diganti oleh proses lain).
            $current = ConsolidationElimination::query()
                ->where('consolidation_run_id', $locked->id)
                ->lockForUpdate()
                ->find($elimination->id);

            if ($current === null) {
                abort(404);
            }

            if ($current->is_automatic) {
                throw ApiErrorException::translated(422, 'consolidation.elimination_not_manual', 'consolidation.elimination_not_manual');
            }

            $current->delete();

            return $recompute->execute($locked);
        }, 'concurrency.conflict');

        return $this->present($run);
    }

    public function lock(ConsolidationRun $consolidationRun): JsonResponse
    {
        $run = TransactionRetrier::run(function () use ($consolidationRun): ConsolidationRun {
            $locked = $this->lockUnlockedRun($consolidationRun);

            $locked->update([
                'status' => ConsolidationRun::STATUS_LOCKED,
                'locked_by' => Auth::id(),
                'locked_at' => now(),
            ]);

            return $locked->refresh();
        }, 'concurrency.conflict');

        return $this->present($run);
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

    /**
     * Kunci baris run (FOR UPDATE) lalu pastikan belum `locked`. Wajib dipanggil di dalam transaksi.
     */
    private function lockUnlockedRun(ConsolidationRun $run): ConsolidationRun
    {
        $locked = ConsolidationRun::query()->lockForUpdate()->findOrFail($run->id);

        if ($locked->isLocked()) {
            throw ApiErrorException::translated(422, 'consolidation.run_locked', 'consolidation.run_locked');
        }

        return $locked;
    }

    private function present(ConsolidationRun $run, int $status = 200): JsonResponse
    {
        $run->load([...self::RELATIONS, 'eliminations']);

        return response()->json([
            'data' => [
                ...(new ConsolidationRunResource($run))->resolve(),
                'rate_snapshots' => $run->rate_snapshots,
                'eliminations' => ConsolidationEliminationResource::collection($run->eliminations)->resolve(),
                'report' => app(ConsolidationReportService::class)->getReport($run, (string) ($run->book_code ?? 'STATUTORY')),
            ],
        ], $status);
    }
}

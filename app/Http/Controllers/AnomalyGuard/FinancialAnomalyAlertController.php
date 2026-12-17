<?php

namespace App\Http\Controllers\AnomalyGuard;

use App\Actions\AnomalyGuard\ScanFinancialAnomaliesAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\FinancialAnomalyAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * API Proactive Financial Anomaly Guard (T8A-PR4, #1655).
 *
 * URL publik memakai ULID (`{financialAnomalyAlert}`). Semua query dan aksi dibatasi
 * perusahaan aktif (`ResolvesCompanyScope`) dan cabang user (`ResolvesBranchScope`);
 * record perusahaan lain -> 403 `company.scope_forbidden`, cabang lain -> 404.
 * Alert tanpa cabang (`branch_id = null`) hanya terlihat oleh pengguna `view_all_branches`.
 */
class FinancialAnomalyAlertController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);

        $query = FinancialAnomalyAlert::query()
            ->where('company_id', $companyId)
            ->orderByDesc('detected_at')
            ->orderByDesc('id');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        foreach (['status', 'severity', 'rule_code', 'subject_type'] as $filter) {
            $value = $request->input($filter);

            if (is_string($value) && trim($value) !== '') {
                $query->where($filter, trim($value));
            }
        }

        $alerts = $query->paginate($perPage);

        return response()->json([
            'data' => $alerts->getCollection()
                ->map(fn (FinancialAnomalyAlert $alert): array => $this->alertPayload($alert))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $alerts->currentPage(),
                'last_page' => $alerts->lastPage(),
                'per_page' => $alerts->perPage(),
                'total' => $alerts->total(),
            ],
        ]);
    }

    public function show(FinancialAnomalyAlert $financialAnomalyAlert): JsonResponse
    {
        $this->abortUnlessBranchInScope($financialAnomalyAlert->branch_id);

        return response()->json(['data' => $this->alertPayload($financialAnomalyAlert)]);
    }

    public function scan(Request $request, ScanFinancialAnomaliesAction $action): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => ['nullable', 'integer', 'min:1', 'exists:branches,id'],
            'lookback_days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
        $branchId = $this->resolveBranchScope($requestedBranchId);
        $lookbackDays = isset($validated['lookback_days'])
            ? (int) $validated['lookback_days']
            : ScanFinancialAnomaliesAction::DEFAULT_LOOKBACK_DAYS;

        $result = $action->execute(
            $this->activeCompanyId($request),
            $branchId,
            $lookbackDays,
            $request->user()?->id,
        );

        return response()->json($result);
    }

    public function resolve(Request $request, FinancialAnomalyAlert $financialAnomalyAlert): JsonResponse
    {
        $this->abortUnlessBranchInScope($financialAnomalyAlert->branch_id);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(FinancialAnomalyAlert::RESOLVABLE_STATUSES)],
            'resolution_note' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if (in_array($financialAnomalyAlert->status, FinancialAnomalyAlert::CLOSED_STATUSES, true)) {
            throw ApiErrorException::translated(
                422,
                'anomaly_alert.already_closed',
                'anomaly_alert.already_closed',
            );
        }

        $financialAnomalyAlert->update([
            'status' => (string) $validated['status'],
            'resolved_by' => $request->user()?->id,
            'resolved_at' => now(),
            'resolution_note' => trim((string) $validated['resolution_note']),
        ]);

        return response()->json(['data' => $this->alertPayload($financialAnomalyAlert->refresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private function alertPayload(FinancialAnomalyAlert $alert): array
    {
        return [
            'id' => $alert->id,
            'ulid' => $alert->ulid,
            'company_id' => $alert->company_id,
            'branch_id' => $alert->branch_id,
            'book_code' => $alert->book_code,
            'rule_code' => $alert->rule_code,
            'severity' => $alert->severity,
            'status' => $alert->status,
            'subject_type' => $alert->subject_type,
            'subject_id' => $alert->subject_id,
            'subject_reference' => $alert->subject_reference,
            'summary' => $alert->summary,
            'evidence_json' => $alert->evidence_json ?? [],
            'detected_at' => $alert->detected_at->toIso8601String(),
            'resolved_by' => $alert->resolved_by,
            'resolved_at' => $alert->resolved_at?->toIso8601String(),
            'resolution_note' => $alert->resolution_note,
            'created_at' => $alert->created_at?->toIso8601String(),
            'updated_at' => $alert->updated_at?->toIso8601String(),
        ];
    }
}

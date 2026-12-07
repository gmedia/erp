<?php

namespace App\Http\Controllers\Treasury;

use App\Actions\PettyCash\PettyCashReplenishmentSummaryAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SavePettyCashFundRequest;
use App\Http\Resources\Treasury\PettyCashFundResource;
use App\Models\Branch;
use App\Models\PettyCashFund;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dana kas kecil per cabang (T3B-PR1, #1036). Data dibatasi cabang user (404 di luar cabang).
 */
class PettyCashFundController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $funds = PettyCashFund::query()
            ->with(PettyCashFund::RESOURCE_RELATIONS)
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->orderBy('code')
            ->paginate($perPage);

        return PettyCashFundResource::collection($funds)->response();
    }

    public function show(PettyCashFund $pettyCashFund): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashFund->branch_id, $this->resolveBranchScope(null));

        return $this->present($pettyCashFund);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(SavePettyCashFundRequest::rulesFor(isCreate: true));
        $this->ensureTargetBranchAllowed((int) $validated['branch_id'], $this->resolveBranchScope(null));

        $validated['company_id'] = Branch::query()->whereKey((int) $validated['branch_id'])->value('company_id');
        $validated['current_balance'] = '0.00';
        $validated['currency'] = strtoupper((string) ($validated['currency'] ?? 'IDR'));

        $fund = PettyCashFund::query()->create($validated);

        return $this->present($fund, 201);
    }

    public function update(Request $request, PettyCashFund $pettyCashFund): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashFund->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate(SavePettyCashFundRequest::rulesFor(isCreate: false));
        unset($validated['code'], $validated['branch_id']);

        $pettyCashFund->update($validated);

        return $this->present($pettyCashFund);
    }

    public function destroy(PettyCashFund $pettyCashFund): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashFund->branch_id, $this->resolveBranchScope(null));

        return $this->destroyModel($pettyCashFund);
    }

    /**
     * Ringkasan pengisian ulang: saldo, batas imprest, dan jumlah yang perlu diisi ulang.
     */
    public function replenishmentSummary(PettyCashFund $pettyCashFund, PettyCashReplenishmentSummaryAction $summary): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashFund->branch_id, $this->resolveBranchScope(null));

        return response()->json(['data' => $summary->execute($pettyCashFund)]);
    }

    private function present(PettyCashFund $fund, int $status = 200): JsonResponse
    {
        $fund->load(PettyCashFund::RESOURCE_RELATIONS);

        return (new PettyCashFundResource($fund))->response()->setStatusCode($status);
    }
}

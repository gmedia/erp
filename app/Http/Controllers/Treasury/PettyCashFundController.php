<?php

namespace App\Http\Controllers\Treasury;

use App\Actions\PettyCash\PettyCashReplenishmentSummaryAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SavePettyCashFundRequest;
use App\Http\Resources\Treasury\PettyCashFundResource;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\PettyCashFund;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dana kas kecil per cabang (T3B-PR1, #1036). Data dibatasi cabang user (404 di luar cabang).
 */
class PettyCashFundController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $companyId = $this->activeCompanyId($request);

        $funds = PettyCashFund::query()
            ->with(PettyCashFund::RESOURCE_RELATIONS)
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term)))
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
        // Cakupan cabang diperiksa SEBELUM validasi kode unik, agar keberadaan fund cabang lain
        // tidak bocor lewat pesan 422 (B5/B8).
        $rawBranchId = $request->input('branch_id');
        $targetBranchId = is_numeric($rawBranchId) ? (int) $rawBranchId : null;
        $this->ensureTargetBranchAllowed($targetBranchId, $this->resolveBranchScope(null));

        // Instance rules dari request live (method & input nyata) agar aturan unik per cabang ikut berlaku.
        $validated = $request->validate(SavePettyCashFundRequest::forRequest($request)->rules());

        $validated['company_id'] = Branch::query()->whereKey($validated['branch_id'])->value('company_id');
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

        if (isset($validated['currency'])) {
            $validated['currency'] = strtoupper((string) $validated['currency']);
        }

        // Batas imprest tidak boleh di bawah saldo berjalan (422).
        if (isset($validated['imprest_limit'])
            && bccomp((string) $validated['imprest_limit'], (string) $pettyCashFund->current_balance, 2) < 0) {
            throw ApiErrorException::translated(422, 'treasury.imprest_below_balance', 'treasury.imprest_below_balance');
        }

        $pettyCashFund->update($validated);

        return $this->present($pettyCashFund);
    }

    public function destroy(PettyCashFund $pettyCashFund): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashFund->branch_id, $this->resolveBranchScope(null));

        if ($pettyCashFund->transactions()->exists()) {
            throw ApiErrorException::translated(422, 'treasury.fund_has_transactions', 'treasury.fund_has_transactions');
        }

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

    protected function payloadReferences(): array
    {
        return [
            'custodian_employee_id' => Employee::class,
        ];
    }

    private function present(PettyCashFund $fund, int $status = 200): JsonResponse
    {
        $fund->load(PettyCashFund::RESOURCE_RELATIONS);

        return (new PettyCashFundResource($fund))->response()->setStatusCode($status);
    }
}

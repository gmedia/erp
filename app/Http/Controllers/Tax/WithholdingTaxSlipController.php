<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Tax\WithholdingTaxSlipAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\StoreWithholdingTaxSlipRequest;
use App\Http\Requests\Tax\UpdateWithholdingTaxSlipRequest;
use App\Http\Resources\Tax\WithholdingTaxSlipResource;
use App\Models\WithholdingTaxSlip;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Bukti Potong PPh (T1A-PR5). Keamanan cabang sama dengan TaxInvoiceController: record cabang lain
 * selalu 404 agar keberadaannya tidak bocor. Route key ULID ({withholding_tax_slip}).
 */
class WithholdingTaxSlipController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchFromRequest($request);

        $query = WithholdingTaxSlip::query()->orderByDesc('slip_date')->orderByDesc('id');
        $query = $this->scoped($query, $allowedBranchId, WithholdingTaxSlip::class);

        $query
            ->when(is_string($request->query('direction')) && $request->query('direction') !== '', fn ($q) => $q->where('direction', $request->query('direction')))
            ->when(is_string($request->query('status')) && $request->query('status') !== '', fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->query('tax_period_year'), fn ($q, $v) => $q->where('tax_period_year', (int) $v))
            ->when($request->query('tax_period_month'), fn ($q, $v) => $q->where('tax_period_month', (int) $v))
            ->when(is_string($request->query('search')) && $request->query('search') !== '', function ($q) use ($request): void {
                $term = '%' . addcslashes((string) $request->query('search'), '%_\\') . '%';
                $q->where(fn ($inner) => $inner
                    ->where('slip_number', 'like', $term)
                    ->orWhere('counterparty_name', 'like', $term));
            });

        return WithholdingTaxSlipResource::collection($query->paginate(15))->response();
    }

    public function show(WithholdingTaxSlip $withholdingTaxSlip): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($withholdingTaxSlip))->response();
    }

    public function store(StoreWithholdingTaxSlipRequest $request, WithholdingTaxSlipAction $action): JsonResponse
    {
        $validated = $request->validated();
        $scopedBranchId = $this->resolveBranchScope(null);

        // User ber-scope: cabang dipaksa ke scope caller. User tanpa scope wajib mengirim branch_id.
        $branchId = $scopedBranchId ?? (isset($validated['branch_id']) ? (int) $validated['branch_id'] : null);

        if ($branchId === null) {
            throw ValidationException::withMessages([
                'branch_id' => __('withholding_tax.slip_invalid'),
            ]);
        }

        $slip = $action->create($validated, $branchId, $request->user()?->id);

        return (new WithholdingTaxSlipResource($slip))->response()->setStatusCode(201);
    }

    public function update(UpdateWithholdingTaxSlipRequest $request, WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($action->update($withholdingTaxSlip, $request->validated())))->response();
    }

    public function issue(WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($action->issue($withholdingTaxSlip)))->response();
    }

    public function void(WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($action->void($withholdingTaxSlip)))->response();
    }

    public function destroy(WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        $action->delete($withholdingTaxSlip);

        return response()->json(null, 204);
    }
}

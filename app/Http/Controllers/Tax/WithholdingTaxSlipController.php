<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Tax\WithholdingTaxSlipAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Tax\Concerns\AppliesTaxDocumentFilters;
use App\Http\Requests\Tax\StoreWithholdingTaxSlipRequest;
use App\Http\Requests\Tax\UpdateWithholdingTaxSlipRequest;
use App\Http\Resources\Tax\WithholdingTaxSlipResource;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Bukti Potong PPh (T1A-PR5). Keamanan cabang sama dengan TaxInvoiceController: record cabang lain
 * selalu 404 agar keberadaannya tidak bocor. Route key ULID ({withholding_tax_slip}).
 */
class WithholdingTaxSlipController extends Controller
{
    use AppliesTaxDocumentFilters;
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * Relasi yang dibutuhkan WithholdingTaxSlipResource (label AsyncSelect di form edit).
     *
     * @var list<string>
     */
    private const RESOURCE_RELATIONS = ['taxRule', 'branch'];

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchFromRequest($request);

        $query = WithholdingTaxSlip::query()->with(self::RESOURCE_RELATIONS)->orderByDesc('slip_date')->orderByDesc('id');
        $query = $this->scoped($query, $allowedBranchId, WithholdingTaxSlip::class);
        CompanyQueryScope::apply($query, $this->activeCompanyId($request));

        $query
            ->when(is_string($request->query('direction')) && $request->query('direction') !== '', fn ($q) => $q->where('direction', $request->query('direction')))
            ->when(is_string($request->query('status')) && $request->query('status') !== '', fn ($q) => $q->where('status', $request->query('status')));

        $query = $this->applyTaxPeriodFilters($query, $request);
        $query = $this->applyTaxSearchFilter($query, $request, 'slip_number', 'counterparty_name');

        return WithholdingTaxSlipResource::collection($query->paginate(15))->response();
    }

    public function show(WithholdingTaxSlip $withholdingTaxSlip): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($withholdingTaxSlip->load(self::RESOURCE_RELATIONS)))->response();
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

        $this->abortUnlessBranchInActiveCompany($request, $branchId);

        $slip = $action->create($validated, $branchId, $request->user()?->id);

        return (new WithholdingTaxSlipResource($slip->load(self::RESOURCE_RELATIONS)))->response()->setStatusCode(201);
    }

    public function update(UpdateWithholdingTaxSlipRequest $request, WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        $slip = $action->update($withholdingTaxSlip, $request->validated());

        return (new WithholdingTaxSlipResource($slip->load(self::RESOURCE_RELATIONS)))->response();
    }

    public function issue(WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($action->issue($withholdingTaxSlip)->load(self::RESOURCE_RELATIONS)))->response();
    }

    public function void(WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        return (new WithholdingTaxSlipResource($action->void($withholdingTaxSlip)->load(self::RESOURCE_RELATIONS)))->response();
    }

    public function destroy(WithholdingTaxSlip $withholdingTaxSlip, WithholdingTaxSlipAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($withholdingTaxSlip->branch_id, $this->resolveBranchScope(null));

        $action->delete($withholdingTaxSlip);

        return response()->json(null, 204);
    }

    /**
     * Dokumen perusahaan lain disembunyikan (404), bukan 403, agar keberadaannya tidak bocor.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    protected function payloadReferences(): array
    {
        return [
            'tax_rule_id' => TaxRule::class,
        ];
    }
}

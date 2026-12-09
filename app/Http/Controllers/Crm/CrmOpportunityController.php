<?php

namespace App\Http\Controllers\Crm;

use App\Actions\Crm\ConvertOpportunityToQuotationAction;
use App\Actions\Crm\TransitionCrmOpportunityStageAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\EntityStates\AssignPipelineAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ValidatesCrmPayload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\ConvertCrmOpportunityRequest;
use App\Http\Requests\Crm\SaveCrmOpportunityRequest;
use App\Http\Resources\Crm\CrmOpportunityResource;
use App\Models\Branch;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Peluang CRM (T2C-PR3, #1009). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang seragam: record atau cabang di luar cabang user -> 404 SEBELUM validasi
 * payload (tanpa oracle 422/403). Pelanggan & prospek lintas cabang dibalas 422 seragam untuk
 * pemanggil branch-scoped agar keberadaannya tidak bisa ditebak.
 */
class CrmOpportunityController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use ValidatesCrmPayload;

    private const OPPORTUNITY_DOCUMENT_TYPE = 'crm_opportunity';

    private const OPPORTUNITY_PREFIX = 'OPP';

    private const DEFAULT_CURRENCY = 'IDR';

    public function __construct(
        private readonly TransitionCrmOpportunityStageAction $transitionStage,
        private readonly ConvertOpportunityToQuotationAction $convertToQuotation,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly AssignPipelineAction $assignPipeline,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $search = $this->stringParam($request, 'search');
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $stage = $this->stringParam($request, 'stage');
        $status = $this->stringParam($request, 'status');

        $companyId = $this->activeCompanyId($request);

        $opportunities = CrmOpportunity::query()
            ->with(CrmOpportunity::RESOURCE_RELATIONS)
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->withCount('activities')
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $scopedBranchId))
            ->when($stage !== '', fn (Builder $q) => $q->where('stage', $stage))
            ->when($status !== '', fn (Builder $q) => $q->where('status', $status))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $sub) => $sub
                ->where('opportunity_number', 'like', $term)
                ->orWhere('title', 'like', $term)))
            ->orderByDesc('id')
            ->paginate($perPage);

        return CrmOpportunityResource::collection($opportunities)->response();
    }

    /**
     * Ringkasan per tahap. Keenam tahap selalu hadir berurutan, walau jumlahnya nol.
     */
    public function summary(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $companyId = $this->activeCompanyId($request);

        $opportunities = CrmOpportunity::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $scopedBranchId))
            ->get(['stage', 'status', 'expected_amount', 'probability']);

        // Penjumlahan dengan BCMath (scale 2) agar nominal tidak melalui float.
        $byStage = [];
        foreach (CrmOpportunity::STAGES as $stage) {
            $byStage[$stage] = ['stage' => $stage, 'count' => 0, 'total_expected_amount' => '0.00', 'weighted_expected_amount' => '0.00'];
        }

        $totals = [
            'open_count' => 0, 'open_expected_amount' => '0.00', 'open_weighted_amount' => '0.00',
            'won_count' => 0, 'won_amount' => '0.00',
            'lost_count' => 0,
        ];

        foreach ($opportunities as $opportunity) {
            $amount = (string) $opportunity->expected_amount;
            $weighted = bcdiv(bcmul($amount, (string) $opportunity->probability, 4), '100', 2);

            $byStage[$opportunity->stage]['count']++;
            $byStage[$opportunity->stage]['total_expected_amount'] = bcadd($byStage[$opportunity->stage]['total_expected_amount'], $amount, 2);
            $byStage[$opportunity->stage]['weighted_expected_amount'] = bcadd($byStage[$opportunity->stage]['weighted_expected_amount'], $weighted, 2);

            if ($opportunity->status === CrmOpportunity::STATUS_OPEN) {
                $totals['open_count']++;
                $totals['open_expected_amount'] = bcadd($totals['open_expected_amount'], $amount, 2);
                $totals['open_weighted_amount'] = bcadd($totals['open_weighted_amount'], $weighted, 2);
            } elseif ($opportunity->status === CrmOpportunity::STATUS_WON) {
                $totals['won_count']++;
                $totals['won_amount'] = bcadd($totals['won_amount'], $amount, 2);
            } elseif ($opportunity->status === CrmOpportunity::STATUS_LOST) {
                $totals['lost_count']++;
            }
        }

        return response()->json([
            'data' => [
                'stages' => array_values($byStage),
                'totals' => $totals,
            ],
        ]);
    }

    public function show(CrmOpportunity $opportunity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($opportunity->branch_id, $this->resolveBranchScope(null));

        return $this->present($opportunity);
    }

    /**
     * `branch_id` diperiksa sebelum validasi payload (404 seragam bila di luar cabang).
     */
    public function store(Request $request): JsonResponse
    {
        $requestedBranchId = $request->input('branch_id');

        // Hanya integer positif / string digit positif yang dicek cabangnya sebelum validasi (404).
        if ($this->isPositiveInt($requestedBranchId)) {
            $this->ensureRecordInAllowedBranch((int) $requestedBranchId, $this->resolveBranchScope(null));
        }

        $validated = $this->validateCrmPayload($request, SaveCrmOpportunityRequest::rulesFor(isCreate: true));
        $branchId = (int) $validated['branch_id'];

        $this->assertLinksInBranch($validated, $branchId);

        // company_id diturunkan dari cabang, bukan dari default DB (companies.id = 1 bisa tidak ada).
        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        $opportunity = TransactionRetrier::run(function () use ($validated, $branchId, $companyId, $request): CrmOpportunity {
            $number = $validated['opportunity_number'] ?? $this->numbers->execute(
                documentType: self::OPPORTUNITY_DOCUMENT_TYPE,
                prefix: self::OPPORTUNITY_PREFIX,
                branchId: $branchId,
                date: Carbon::now(),
                companyId: $companyId,
                existingModel: CrmOpportunity::class,
                numberColumn: 'opportunity_number',
            );

            $opportunity = CrmOpportunity::query()->create([
                ...$validated,
                'opportunity_number' => $number,
                'branch_id' => $branchId,
                'company_id' => $companyId,
                'stage' => CrmOpportunity::STAGE_QUALIFICATION,
                'status' => CrmOpportunity::STATUS_OPEN,
                'probability' => $validated['probability'] ?? CrmOpportunity::STAGE_PROBABILITIES[CrmOpportunity::STAGE_QUALIFICATION],
                'expected_amount' => $validated['expected_amount'] ?? '0.00',
                'currency' => $validated['currency'] ?? self::DEFAULT_CURRENCY,
                'created_by' => $request->user()?->id,
            ]);

            // Aman bila pipeline CRM belum di-seed (AssignPipelineAction mengembalikan null).
            $this->assignPipeline->execute($opportunity);

            return $opportunity;
        }, 'concurrency.conflict');

        return $this->present($opportunity, 201);
    }

    public function update(Request $request, CrmOpportunity $opportunity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($opportunity->branch_id, $this->resolveBranchScope(null));
        $this->guardOpen($opportunity);

        $validated = $this->validateCrmPayload($request, SaveCrmOpportunityRequest::rulesFor(isCreate: false));
        unset($validated['opportunity_number'], $validated['branch_id'], $validated['stage'], $validated['status']);

        $this->assertLinksInBranch($validated, $opportunity->branch_id);

        $opportunity->update($validated);

        return $this->present($opportunity);
    }

    public function destroy(CrmOpportunity $opportunity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($opportunity->branch_id, $this->resolveBranchScope(null));

        return DB::transaction(function () use ($opportunity): JsonResponse {
            /** @var CrmOpportunity $locked */
            $locked = CrmOpportunity::query()->whereKey($opportunity->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== CrmOpportunity::STATUS_OPEN || $locked->sales_quotation_id !== null || $locked->salesQuotations()->exists()) {
                throw ApiErrorException::translated(422, 'crm.opportunity_cannot_delete', 'crm.opportunity_cannot_delete');
            }

            $locked->activities()->delete();
            $locked->pipelineEntityState()->delete();

            return $this->destroyModel($locked);
        });
    }

    public function transition(Request $request, CrmOpportunity $opportunity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($opportunity->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validateCrmPayload($request, [
            'to_stage' => ['required', 'string', 'in:' . implode(',', CrmOpportunity::STAGES)],
            'lost_reason' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'probability' => ['nullable', 'integer', 'between:0,100'],
        ]);

        $updated = $this->transitionStage->execute(
            $opportunity,
            $validated['to_stage'],
            $validated['lost_reason'] ?? null,
            $validated['comment'] ?? null,
            $validated['probability'] ?? null,
        );

        return $this->present($updated);
    }

    public function convertToQuotation(Request $request, CrmOpportunity $opportunity): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($opportunity->branch_id, $this->resolveBranchScope(null));

        $payload = $this->validateCrmPayload($request, (new ConvertCrmOpportunityRequest)->rules());
        $this->assertValidUntilOnOrAfterQuotationDate($payload);

        $result = $this->convertToQuotation->execute(
            $opportunity,
            $payload,
            $request->user()?->id,
            $this->resolveBranchScope(null),
        );

        return response()->json([
            'data' => [
                'opportunity' => (new CrmOpportunityResource($result['opportunity']))->resolve(),
                'sales_quotation' => [
                    'id' => $result['sales_quotation']->id,
                    'ulid' => $result['sales_quotation']->ulid,
                    'quotation_number' => $result['sales_quotation']->quotation_number,
                    'status' => $result['sales_quotation']->status,
                ],
            ],
        ], 201);
    }

    /**
     * `valid_until` tidak boleh lebih awal dari tanggal efektif penawaran: `quotation_date` bila
     * dikirim, selain itu hari ini (default ConvertOpportunityToQuotationAction).
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertValidUntilOnOrAfterQuotationDate(array $payload): void
    {
        if (! isset($payload['valid_until'])) {
            return;
        }

        $quotationDate = $payload['quotation_date'] ?? Carbon::today()->toDateString();

        if (Carbon::parse((string) $payload['valid_until'])->lt(Carbon::parse((string) $quotationDate))) {
            throw ValidationException::withMessages([
                'valid_until' => __('Valid until must be on or after the quotation date.'),
            ]);
        }
    }

    /**
     * Peluang yang sudah tertutup (won/lost) terkunci dari edit (422).
     */
    private function guardOpen(CrmOpportunity $opportunity): void
    {
        if ($opportunity->status !== CrmOpportunity::STATUS_OPEN) {
            throw ApiErrorException::translated(422, 'crm.opportunity_closed', 'crm.opportunity_closed');
        }
    }

    /**
     * Pelanggan dan prospek yang dirujuk harus berada di cabang peluang.
     *
     * Pemanggil branch-scoped: ID tidak ada dan lintas-cabang dibalas sama (tanpa oracle).
     * Pemanggil unscoped: cabang berbeda dibalas `*_branch_mismatch`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertLinksInBranch(array $payload, int $branchId): void
    {
        $scoped = $this->resolveBranchScope(null) !== null;

        if (isset($payload['customer_id'])) {
            $customerBranch = Customer::query()->whereKey((int) $payload['customer_id'])->value('branch_id');
            $this->assertLinkBranch($customerBranch, $branchId, $scoped, 'crm.customer_not_found', 'crm.customer_branch_mismatch');
        }

        if (isset($payload['crm_lead_id'])) {
            $leadBranch = CrmLead::query()->whereKey((int) $payload['crm_lead_id'])->value('branch_id');
            $this->assertLinkBranch($leadBranch, $branchId, $scoped, 'crm.lead_not_found', 'crm.lead_branch_mismatch');
        }
    }

    private function assertLinkBranch(mixed $linkBranch, int $branchId, bool $scoped, string $notFoundCode, string $mismatchCode): void
    {
        if ($linkBranch === null) {
            throw ApiErrorException::translated(422, $notFoundCode, $notFoundCode);
        }

        if ((int) $linkBranch !== $branchId) {
            $code = $scoped ? $notFoundCode : $mismatchCode;

            throw ApiErrorException::translated(422, $code, $code);
        }
    }

    private function isPositiveInt(mixed $value): bool
    {
        return (is_int($value) && $value > 0)
            || (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1);
    }

    /**
     * Parameter string dari query. Array atau tipe lain dianggap kosong (mencegah 500).
     */
    private function stringParam(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function present(CrmOpportunity $opportunity, int $status = 200): JsonResponse
    {
        $opportunity->load(CrmOpportunity::RESOURCE_RELATIONS)->loadCount('activities');

        return (new CrmOpportunityResource($opportunity))->response()->setStatusCode($status);
    }
}

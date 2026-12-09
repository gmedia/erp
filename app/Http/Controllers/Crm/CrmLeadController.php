<?php

namespace App\Http\Controllers\Crm;

use App\Actions\Crm\ConvertLeadAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ValidatesCrmPayload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\ConvertCrmLeadRequest;
use App\Http\Requests\Crm\SaveCrmLeadRequest;
use App\Http\Resources\Crm\CrmLeadResource;
use App\Models\Branch;
use App\Models\CrmLead;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Prospek CRM (T2C-PR2, #999). URL publik memakai `ulid` (Rule 10).
 *
 * Otorisasi cabang seragam: record atau cabang di luar cabang user -> 404 SEBELUM validasi
 * payload (tanpa oracle 422/403). Lead yang sudah dikonversi tidak bisa diubah atau dihapus.
 */
class CrmLeadController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use ValidatesCrmPayload;

    private const LEAD_DOCUMENT_TYPE = 'crm_lead';

    private const LEAD_PREFIX = 'LEAD';

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);

        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $companyId = $this->activeCompanyId($request);

        $leads = CrmLead::query()
            ->with(CrmLead::RESOURCE_RELATIONS)
            ->tap(fn ($q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn ($q) => $q->where('branch_id', $scopedBranchId))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($q) => $q->where('status', (string) $request->input('status')))
            ->when(is_string($request->input('source')) && $request->input('source') !== '', fn ($q) => $q->where('source', (string) $request->input('source')))
            ->when(is_numeric($request->input('owner_id')), fn ($q) => $q->where('owner_id', (int) $request->input('owner_id')))
            ->when($search !== '', fn ($q) => $q->where(fn ($sub) => $sub
                ->where('lead_number', 'like', $term)
                ->orWhere('company_name', 'like', $term)
                ->orWhere('contact_name', 'like', $term)
                ->orWhere('email', 'like', $term)))
            ->orderByDesc('id')
            ->paginate($perPage);

        return CrmLeadResource::collection($leads)->response();
    }

    public function show(CrmLead $lead): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($lead->branch_id, $this->resolveBranchScope(null));

        return $this->present($lead);
    }

    /**
     * `branch_id` diperiksa sebelum validasi payload (404 seragam bila di luar cabang).
     */
    public function store(Request $request, GenerateDefaultDocumentNumberAction $numbers): JsonResponse
    {
        $requestedBranchId = $request->input('branch_id');

        // Hanya integer positif / string digit positif yang dicek cabangnya sebelum validasi (404).
        // Selain itu (null, "", "abc", array, boolean, 0, negatif) jatuh ke validasi -> 422.
        if (
            (is_int($requestedBranchId) && $requestedBranchId > 0)
            || (is_string($requestedBranchId) && ctype_digit($requestedBranchId) && (int) $requestedBranchId > 0)
        ) {
            $this->ensureRecordInAllowedBranch((int) $requestedBranchId, $this->resolveBranchScope(null));
        }

        $validated = $this->validateCrmPayload($request, SaveCrmLeadRequest::rulesFor(isCreate: true));
        $branchId = (int) $validated['branch_id'];

        // company_id diturunkan dari cabang, bukan dari default DB (companies.id = 1 bisa tidak ada).
        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        $lead = TransactionRetrier::run(function () use ($validated, $branchId, $companyId, $request, $numbers): CrmLead {
            $leadNumber = $validated['lead_number'] ?? $numbers->execute(
                documentType: self::LEAD_DOCUMENT_TYPE,
                prefix: self::LEAD_PREFIX,
                branchId: $branchId,
                date: Carbon::now(),
                companyId: $companyId,
                existingModel: CrmLead::class,
                numberColumn: 'lead_number',
            );

            return CrmLead::query()->create([
                ...$validated,
                'company_id' => $companyId,
                'lead_number' => $leadNumber,
                'status' => CrmLead::STATUS_NEW,
                'created_by' => $request->user()?->id,
            ]);
        }, 'concurrency.conflict');

        return $this->present($lead, 201);
    }

    public function update(Request $request, CrmLead $lead): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($lead->branch_id, $this->resolveBranchScope(null));
        $this->guardNotConverted($lead);

        $validated = $this->validateCrmPayload($request, SaveCrmLeadRequest::rulesFor(isCreate: false));
        unset($validated['branch_id'], $validated['lead_number']);

        $lead->update($validated);

        return $this->present($lead);
    }

    public function destroy(CrmLead $lead): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($lead->branch_id, $this->resolveBranchScope(null));
        $this->guardNotConverted($lead);

        return DB::transaction(function () use ($lead): JsonResponse {
            $lead->activities()->delete();

            return $this->destroyModel($lead);
        });
    }

    /**
     * Konversi lead. Cabang dicek sebelum validasi; aturan status ada di ConvertLeadAction.
     */
    public function convert(Request $request, CrmLead $lead, ConvertLeadAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($lead->branch_id, $this->resolveBranchScope(null));

        $payload = $this->validateCrmPayload($request, (new ConvertCrmLeadRequest)->rules());

        $converted = $action->execute(
            $lead,
            $payload,
            $request->user()?->id,
            $this->resolveBranchScope(null),
        );

        return $this->present($converted);
    }

    /**
     * Lead yang sudah dikonversi terkunci dari edit & hapus (422).
     */
    private function guardNotConverted(CrmLead $lead): void
    {
        if (
            $lead->status === CrmLead::STATUS_CONVERTED
            || $lead->converted_at !== null
            || $lead->converted_customer_id !== null
            || $lead->converted_opportunity_id !== null
        ) {
            throw ApiErrorException::translated(422, 'crm.lead_already_converted', 'crm.lead_already_converted');
        }
    }

    private function present(CrmLead $lead, int $status = 200): JsonResponse
    {
        $lead->load(CrmLead::RESOURCE_RELATIONS);

        return (new CrmLeadResource($lead))->response()->setStatusCode($status);
    }
}

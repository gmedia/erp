<?php

namespace App\Http\Controllers\Banking;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\BankReconciliationRules\SaveBankReconciliationRuleRequest;
use App\Http\Resources\BankReconciliationRules\BankReconciliationRuleResource;
use App\Models\BankReconciliationRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aturan auto-match rekonsiliasi bank (T5B-PR9, #1301).
 *
 * Endpoint CRUD `/api/bank-reconciliation-rules`. Aturan selalu terikat perusahaan
 * aktif (stempel server-side), dan record perusahaan lain ditolak middleware
 * `ResolvesCompanyScope` sebelum validasi/mutasi.
 */
class BankReconciliationRuleController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $search = $request->input('search');
        $bankAccountId = $request->input('bank_account_id');

        $rules = BankReconciliationRule::query()
            ->where('company_id', $companyId)
            ->with('bankAccount')
            ->when(
                $request->has('is_active') && $request->input('is_active') !== null && $request->input('is_active') !== '',
                fn ($query) => $query->where('is_active', $request->boolean('is_active'))
            )
            ->when(
                is_numeric($bankAccountId),
                fn ($query) => $query->where('bank_account_id', (int) $bankAccountId)
            )
            ->when(is_string($search) && $search !== '', function ($query) use ($search): void {
                $term = '%' . addcslashes($search, '%_\\') . '%';
                $query->where(fn ($inner) => $inner->where('name', 'like', $term)
                    ->orWhere('reference_pattern', 'like', $term)
                    ->orWhere('description_keyword', 'like', $term));
            })
            ->orderBy('priority')
            ->orderBy('id')
            ->paginate($perPage);

        return BankReconciliationRuleResource::collection($rules)->response();
    }

    public function show(BankReconciliationRule $bankReconciliationRule): JsonResponse
    {
        return (new BankReconciliationRuleResource($bankReconciliationRule->load('bankAccount')))->response();
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->normalize($request->validate(SaveBankReconciliationRuleRequest::rulesFor(true)));
        $this->stampActiveCompany($request, $validated);

        $rule = BankReconciliationRule::query()->create($validated);

        return (new BankReconciliationRuleResource($rule->refresh()->load('bankAccount')))
            ->response()
            ->setStatusCode(201);
    }

    public function update(Request $request, BankReconciliationRule $bankReconciliationRule): JsonResponse
    {
        $validated = $this->normalize($request->validate(SaveBankReconciliationRuleRequest::rulesFor(false)));

        $bankReconciliationRule->update($validated);

        return (new BankReconciliationRuleResource($bankReconciliationRule->refresh()->load('bankAccount')))->response();
    }

    public function destroy(BankReconciliationRule $bankReconciliationRule): JsonResponse
    {
        return $this->destroyModel($bankReconciliationRule);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Normalisasi input agar pembandingan selalu string decimal 2 angka di belakang koma
     * (BCMath), dan pola kosong disimpan sebagai null.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function normalize(array $validated): array
    {
        if (array_key_exists('amount_tolerance', $validated)) {
            $validated['amount_tolerance'] = bcadd((string) $validated['amount_tolerance'], '0', 2);
        }

        foreach (['reference_pattern', 'description_keyword'] as $key) {
            if (array_key_exists($key, $validated)) {
                $value = trim((string) $validated[$key]);
                $validated[$key] = $value === '' ? null : $value;
            }
        }

        return $validated;
    }
}

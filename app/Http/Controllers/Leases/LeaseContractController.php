<?php

namespace App\Http\Controllers\Leases;

use App\Actions\Leases\PostLeaseCommencementAction;
use App\Actions\Leases\PostLeasePeriodicAccrualAction;
use App\Actions\Leases\RemeasureLeaseContractAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Services\Leases\LeasePresentValueCalculator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * API kontrak sewa PSAK 73 / IFRS 16 (T9A-PR7, #1682).
 *
 * Seluruh record dibatasi ke perusahaan aktif (lintas perusahaan 403) dan cabang
 * pengguna. URL publik memakai ULID (Rule 10).
 */
class LeaseContractController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    private const MAX_TERM_MONTHS = 600;

    private const MAX_ANNUAL_IBR_PERCENT = 1000;

    private const PLAIN_DECIMAL_REGEX = 'regex:/\A\d+(?:\.\d+)?\z/';

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $query = LeaseContract::query();
        CompanyQueryScope::apply($query, $companyId);
        $query->when($branchId !== null, fn ($builder) => $builder->where('branch_id', $branchId));

        $status = $request->query('status');
        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        $search = $request->query('search');
        if (is_string($search) && trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $query->where(fn ($builder) => $builder
                ->where('contract_number', 'like', $term)
                ->orWhere('asset_description', 'like', $term));
        }

        return response()->json($query->orderByDesc('id')->paginate($perPage));
    }

    public function show(LeaseContract $leaseContract): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaseContract->branch_id);
        $leaseContract->load([
            'schedules' => fn ($query) => $query->orderBy('contract_version')->orderBy('period_number'),
            'scheduleJournals.journalEntry',
        ]);

        return response()->json(['data' => $leaseContract]);
    }

    public function preview(Request $request, LeasePresentValueCalculator $calculator): JsonResponse
    {
        $this->activeCompanyId($request);

        $validated = $request->validate([
            'term_months' => ['required', 'integer', 'min:1', 'max:' . self::MAX_TERM_MONTHS],
            'payment_timing' => ['nullable', 'in:' . implode(',', LeaseContract::PAYMENT_TIMINGS)],
            'monthly_payment_amount' => $this->decimalRules(['required']),
            'annual_ibr_percent' => $this->decimalRules(['required'], max: self::MAX_ANNUAL_IBR_PERCENT),
            'initial_direct_cost' => $this->decimalRules(['nullable']),
            'restoration_provision' => $this->decimalRules(['nullable']),
            'residual_guarantee' => $this->decimalRules(['nullable']),
            'exchange_rate' => $this->decimalRules(['nullable'], positive: true),
            'commencement_date' => ['required', 'date'],
            'is_short_term_exempt' => ['sometimes', 'boolean'],
            'is_low_value_exempt' => ['sometimes', 'boolean'],
        ]);

        $input = array_merge(
            $this->leaseDefaults(),
            array_filter($validated, fn ($value): bool => $value !== null),
        );

        return response()->json(['data' => $this->calculatePreview($calculator, $input)]);
    }

    public function store(Request $request, LeasePresentValueCalculator $calculator): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        $validated = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'contract_number' => [
                'required',
                'string',
                'max:60',
                Rule::unique('lease_contracts', 'contract_number')
                    ->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'lessor_supplier_id' => [
                'nullable',
                'integer',
                Rule::exists('suppliers', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'asset_description' => ['required', 'string', 'max:255'],
            'currency_code' => ['nullable', 'string', 'max:10'],
            'exchange_rate' => $this->decimalRules(['nullable'], positive: true),
            'commencement_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:commencement_date'],
            'term_months' => ['required', 'integer', 'min:1', 'max:' . self::MAX_TERM_MONTHS],
            'payment_timing' => ['nullable', 'in:' . implode(',', LeaseContract::PAYMENT_TIMINGS)],
            'monthly_payment_amount' => $this->decimalRules(['required']),
            'annual_ibr_percent' => $this->decimalRules(['required'], max: self::MAX_ANNUAL_IBR_PERCENT),
            'initial_direct_cost' => $this->decimalRules(['nullable']),
            'restoration_provision' => $this->decimalRules(['nullable']),
            'residual_guarantee' => $this->decimalRules(['nullable']),
            'is_short_term_exempt' => ['sometimes', 'boolean'],
            'is_low_value_exempt' => ['sometimes', 'boolean'],
            'tax_book_treatment' => ['nullable', 'in:' . implode(',', LeaseContract::TAX_BOOK_TREATMENTS)],
            'rou_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'accum_depr_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'liability_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'interest_expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'depreciation_expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'rent_clearing_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'restoration_provision_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'fiscal_rent_expense_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'notes' => ['nullable', 'string'],
        ]);

        $this->enforceBranchOnStore($validated);

        $payload = $this->leaseDefaults();
        foreach ($validated as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        $payload['company_id'] = $companyId;
        $payload['status'] = LeaseContract::STATUS_DRAFT;
        $payload['version'] = 1;
        $payload['created_by'] = $request->user()?->id;

        $preview = $this->calculatePreview($calculator, $payload);
        $payload['initial_liability_amount'] = $preview['initial_liability_amount'];
        $payload['initial_rou_amount'] = $preview['initial_rou_amount'];
        $payload['initial_liability_functional'] = $preview['initial_liability_functional'];
        $payload['initial_rou_functional'] = $preview['initial_rou_functional'];

        $contract = LeaseContract::query()->create($payload);

        return response()->json(['data' => $contract->refresh()], 201);
    }

    public function update(Request $request, LeaseContract $leaseContract, LeasePresentValueCalculator $calculator): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaseContract->branch_id);

        if ($leaseContract->status !== LeaseContract::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'lease.not_draft', 'lease.not_draft');
        }

        $companyId = $this->activeCompanyId($request);

        $validated = $request->validate([
            'branch_id' => ['sometimes', 'required', 'integer', 'exists:branches,id'],
            'contract_number' => [
                'sometimes',
                'required',
                'string',
                'max:60',
                Rule::unique('lease_contracts', 'contract_number')
                    ->ignore($leaseContract->id)
                    ->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'lessor_supplier_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('suppliers', 'id')->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'asset_description' => ['sometimes', 'required', 'string', 'max:255'],
            'currency_code' => ['sometimes', 'nullable', 'string', 'max:10'],
            'exchange_rate' => $this->decimalRules(['sometimes', 'nullable'], positive: true),
            'commencement_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'required', 'date'],
            'term_months' => ['sometimes', 'required', 'integer', 'min:1', 'max:' . self::MAX_TERM_MONTHS],
            'payment_timing' => ['sometimes', 'nullable', 'in:' . implode(',', LeaseContract::PAYMENT_TIMINGS)],
            'monthly_payment_amount' => $this->decimalRules(['sometimes', 'required']),
            'annual_ibr_percent' => $this->decimalRules(['sometimes', 'required'], max: self::MAX_ANNUAL_IBR_PERCENT),
            'initial_direct_cost' => $this->decimalRules(['sometimes', 'nullable']),
            'restoration_provision' => $this->decimalRules(['sometimes', 'nullable']),
            'residual_guarantee' => $this->decimalRules(['sometimes', 'nullable']),
            'is_short_term_exempt' => ['sometimes', 'boolean'],
            'is_low_value_exempt' => ['sometimes', 'boolean'],
            'tax_book_treatment' => ['sometimes', 'nullable', 'in:' . implode(',', LeaseContract::TAX_BOOK_TREATMENTS)],
            'rou_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'accum_depr_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'liability_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'interest_expense_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'depreciation_expense_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'rent_clearing_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'restoration_provision_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'fiscal_rent_expense_account_id' => ['sometimes', 'nullable', 'integer', 'exists:accounts,id'],
            'notes' => ['sometimes', 'nullable', 'string'],
        ]);

        $this->stripBranchIfScoped($validated);

        $payload = [];
        foreach ($validated as $key => $value) {
            if ($value !== null) {
                $payload[$key] = $value;
            }
        }

        $previewInput = array_merge([
            'term_months' => $leaseContract->term_months,
            'payment_timing' => $leaseContract->payment_timing,
            'monthly_payment_amount' => $leaseContract->monthly_payment_amount,
            'annual_ibr_percent' => $leaseContract->annual_ibr_percent,
            'initial_direct_cost' => $leaseContract->initial_direct_cost,
            'restoration_provision' => $leaseContract->restoration_provision,
            'residual_guarantee' => $leaseContract->residual_guarantee,
            'exchange_rate' => $leaseContract->exchange_rate,
            'commencement_date' => $leaseContract->commencement_date->toDateString(),
            'is_short_term_exempt' => (bool) $leaseContract->is_short_term_exempt,
            'is_low_value_exempt' => (bool) $leaseContract->is_low_value_exempt,
        ], $payload);

        $preview = $this->calculatePreview($calculator, $previewInput);
        $payload['initial_liability_amount'] = $preview['initial_liability_amount'];
        $payload['initial_rou_amount'] = $preview['initial_rou_amount'];
        $payload['initial_liability_functional'] = $preview['initial_liability_functional'];
        $payload['initial_rou_functional'] = $preview['initial_rou_functional'];

        $leaseContract->update($payload);

        return response()->json(['data' => $leaseContract->refresh()]);
    }

    public function destroy(LeaseContract $leaseContract): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaseContract->branch_id);

        if ($leaseContract->status !== LeaseContract::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'lease.not_draft', 'lease.not_draft');
        }

        return $this->destroyModel($leaseContract);
    }

    public function commence(LeaseContract $leaseContract, PostLeaseCommencementAction $action): JsonResponse
    {
        $this->abortUnlessBranchInScope($leaseContract->branch_id);
        $contract = $action->execute($leaseContract);
        $contract->load([
            'schedules' => fn ($query) => $query->orderBy('contract_version')->orderBy('period_number'),
            'scheduleJournals.journalEntry',
        ]);

        return response()->json(['data' => $contract]);
    }

    public function postSchedule(
        Request $request,
        LeaseContract $leaseContract,
        LeaseSchedule $leaseSchedule,
        PostLeasePeriodicAccrualAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($leaseContract->branch_id);

        if ((int) $leaseSchedule->lease_contract_id !== (int) $leaseContract->id) {
            abort(404);
        }

        $validated = $request->validate([
            'settlement_exchange_rate' => $this->decimalRules(['nullable'], positive: true),
            'fx_gain_loss_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'fx_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
        ]);

        $settlementRate = isset($validated['settlement_exchange_rate'])
            ? (string) $validated['settlement_exchange_rate']
            : null;
        $fxAccountId = $validated['fx_gain_loss_account_id'] ?? $validated['fx_account_id'] ?? null;

        $schedule = $action->execute(
            $leaseSchedule,
            $settlementRate,
            $fxAccountId !== null ? (int) $fxAccountId : null,
        );
        $schedule->load(['journals.journalEntry', 'contract']);

        return response()->json(['data' => $schedule]);
    }

    public function remeasure(
        Request $request,
        LeaseContract $leaseContract,
        RemeasureLeaseContractAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($leaseContract->branch_id);

        $validated = $request->validate([
            'new_monthly_payment_amount' => $this->decimalRules(['required']),
            'new_annual_ibr_percent' => $this->decimalRules(['required'], max: self::MAX_ANNUAL_IBR_PERCENT),
            'new_term_months' => ['required', 'integer', 'min:1', 'max:' . self::MAX_TERM_MONTHS],
            'remeasurement_date' => ['required', 'date'],
            'exchange_rate' => $this->decimalRules(['nullable'], positive: true),
        ]);

        $contract = $action->execute($leaseContract, $validated);
        $contract->load([
            'schedules' => fn ($query) => $query->orderBy('contract_version')->orderBy('period_number'),
            'scheduleJournals.journalEntry',
        ]);

        return response()->json(['data' => $contract]);
    }

    /**
     * @param  list<string>  $presence
     * @return list<string>
     */
    private function decimalRules(array $presence, bool $positive = false, ?int $max = null): array
    {
        $rules = [...$presence, 'numeric', $positive ? 'gt:0' : 'min:0', self::PLAIN_DECIMAL_REGEX];

        if ($max !== null) {
            $rules[] = 'max:' . $max;
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function leaseDefaults(): array
    {
        return [
            'currency_code' => 'IDR',
            'exchange_rate' => '1.000000',
            'payment_timing' => LeaseContract::TIMING_ARREARS,
            'initial_direct_cost' => '0.00',
            'restoration_provision' => '0.00',
            'residual_guarantee' => '0.00',
            'is_short_term_exempt' => false,
            'is_low_value_exempt' => false,
            'tax_book_treatment' => LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function calculatePreview(LeasePresentValueCalculator $calculator, array $input): array
    {
        return $calculator->calculate([
            'term_months' => $input['term_months'] ?? 0,
            'payment_timing' => $input['payment_timing'] ?? LeaseContract::TIMING_ARREARS,
            'monthly_payment_amount' => $input['monthly_payment_amount'] ?? '0',
            'annual_ibr_percent' => $input['annual_ibr_percent'] ?? '0',
            'initial_direct_cost' => $input['initial_direct_cost'] ?? '0.00',
            'restoration_provision' => $input['restoration_provision'] ?? '0.00',
            'residual_guarantee' => $input['residual_guarantee'] ?? '0.00',
            'exchange_rate' => $input['exchange_rate'] ?? '1.000000',
            'commencement_date' => $input['commencement_date'] ?? null,
            'is_short_term_exempt' => (bool) ($input['is_short_term_exempt'] ?? false),
            'is_low_value_exempt' => (bool) ($input['is_low_value_exempt'] ?? false),
        ]);
    }
}

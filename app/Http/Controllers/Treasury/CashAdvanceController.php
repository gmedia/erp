<?php

namespace App\Http\Controllers\Treasury;

use App\Actions\CashAdvances\CancelCashAdvanceAction;
use App\Actions\CashAdvances\CreateCashAdvanceAction;
use App\Actions\CashAdvances\DisburseCashAdvanceAction;
use App\Actions\CashAdvances\ReturnExcessCashAdvanceAction;
use App\Actions\CashAdvances\SubmitCashAdvanceAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SaveCashAdvanceRequest;
use App\Http\Resources\Treasury\CashAdvanceResource;
use App\Models\CashAdvance;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Accounting\PostableAccountRule;
use App\Support\Company\CompanyQueryScope;
use App\Support\Treasury\EmployeeBranchScope;
use App\Support\Treasury\TreasuryListFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Uang muka karyawan (T3B-PR2, #1049). Data dibatasi cabang; rute memakai ULID.
 *
 * Cakupan cabang diperiksa sebelum validasi FormRequest (anti-oracle 422 lintas cabang).
 */
class CashAdvanceController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = TreasuryListFilters::search($request);
        $term = TreasuryListFilters::likeTerm($search);
        $statuses = TreasuryListFilters::statuses($request);
        $employeeId = TreasuryListFilters::positiveId($request, 'employee_id');

        $companyId = $this->activeCompanyId($request);

        $advances = CashAdvance::query()
            ->with(CashAdvance::RESOURCE_RELATIONS)
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('advance_number', 'like', $term)
                ->orWhere('purpose', 'like', $term)
                ->orWhereHas('employee', fn ($employee) => $employee->where('name', 'like', $term))))
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->when($employeeId !== null, fn ($query) => $query->where('employee_id', $employeeId))
            ->orderByDesc('request_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return CashAdvanceResource::collection($advances)->response();
    }

    public function show(CashAdvance $cashAdvance): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));

        return $this->present($cashAdvance);
    }

    public function store(Request $request, CreateCashAdvanceAction $action): JsonResponse
    {
        $this->ensureEmployeeInAllowedBranch($request->input('employee_id'));
        $this->abortUnlessCompanyInScope($request, EmployeeBranchScope::currentCompanyIdOf($request->input('employee_id')));

        $validated = $request->validate(SaveCashAdvanceRequest::rulesFor(isCreate: true));

        return $this->present($action->execute($validated), 201);
    }

    public function update(Request $request, CashAdvance $cashAdvance, DocumentFxCalculator $fx): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));
        $this->guardDraft($cashAdvance);

        // Partial PUT: `currency: null` eksplisit dibuang agar tidak pernah menulis NULL ke kolom NOT NULL (B5).
        $input = $request->all();

        if (array_key_exists('currency', $input) && $input['currency'] === null) {
            unset($input['currency']);
        }

        $validated = validator($input, SaveCashAdvanceRequest::rulesFor(isCreate: false))->validate();

        // needed_date dibandingkan terhadap request_date efektif (payload atau nilai tersimpan) pada partial PUT (B5).
        $effectiveRequestDate = $validated['request_date'] ?? $cashAdvance->request_date->toDateString();
        // array_key_exists: `needed_date: null` eksplisit mengosongkan nilai lama; absen = pertahankan nilai tersimpan.
        $neededDate = array_key_exists('needed_date', $validated)
            ? $validated['needed_date']
            : $cashAdvance->needed_date?->toDateString();

        if ($neededDate !== null && $neededDate < $effectiveRequestDate) {
            throw ValidationException::withMessages([
                'needed_date' => [__('treasury.needed_date_before_request_date')],
            ]);
        }

        // Nilai dasar IDR selalu dihitung ulang dari kurs tersimpan (BCMath); payload tidak boleh mengirim base.
        $currency = strtoupper((string) ($validated['currency'] ?? $cashAdvance->currency));
        $amount = (string) ($validated['amount'] ?? $cashAdvance->amount);
        $requestDate = Carbon::parse((string) $effectiveRequestDate);

        // Kurs tersimpan hanya dipakai ulang bila mata uang tidak berubah DAN kurs tidak dikirim eksplisit `null`.
        // Mata uang berubah / kurs `null` => resolver (IDR = 1.000000, valas = kurs PSAK 10 efektif).
        $currencyChanged = $currency !== strtoupper((string) $cashAdvance->currency);
        $rateExplicitlyCleared = array_key_exists('exchange_rate', $validated) && $validated['exchange_rate'] === null;

        if (isset($validated['exchange_rate'])) {
            $explicitRate = (string) $validated['exchange_rate'];
        } elseif ($currencyChanged || $rateExplicitlyCleared) {
            $explicitRate = null;
        } else {
            $explicitRate = (string) $cashAdvance->exchange_rate;
        }

        // Kurs dan mata uang divalidasi ulang lewat resolver komersial (IDR wajib 1, kurs asing wajib positif) (B5).
        $rate = $fx->resolveCommercialRate(
            $currency,
            $requestDate,
            (int) $cashAdvance->branch_id,
            $cashAdvance->company_id,
            $explicitRate,
        );

        $cashAdvance->update([
            ...collect($validated)->except(['amount', 'exchange_rate', 'currency', 'needed_date'])->all(),
            'currency' => $currency,
            'needed_date' => $neededDate,
            'amount' => $amount,
            'exchange_rate' => $rate,
            'base_amount' => $fx->toBaseAmount($amount, $rate),
        ]);

        return $this->present($cashAdvance);
    }

    public function destroy(CashAdvance $cashAdvance): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));
        $this->guardDraft($cashAdvance);

        return $this->destroyModel($cashAdvance);
    }

    public function submit(CashAdvance $cashAdvance, SubmitCashAdvanceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($cashAdvance));
    }

    /**
     * Pencairan: payment_account_id divalidasi PostableAccountRule (bail di depan).
     */
    public function disburse(Request $request, CashAdvance $cashAdvance, DisburseCashAdvanceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate([
            'payment_account_id' => ['bail', 'required', 'integer', PostableAccountRule::make()],
        ]);

        return $this->present($action->execute($cashAdvance, (int) $validated['payment_account_id']));
    }

    /**
     * Pengembalian sisa tanpa klaim. Kurs R2 wajib eksplisit (plain decimal, tanpa notasi ilmiah).
     */
    public function returnExcess(Request $request, CashAdvance $cashAdvance, ReturnExcessCashAdvanceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'regex:/\A\d{1,13}(\.\d{1,2})?\z/'],
            'exchange_rate' => ['required', 'string', 'regex:/\A\d{1,12}(\.\d{1,6})?\z/'],
            'entry_date' => ['required', 'date_format:Y-m-d'],
        ]);

        return $this->present($action->execute(
            $cashAdvance,
            (string) $validated['amount'],
            (string) $validated['exchange_rate'],
            (string) $validated['entry_date'],
        ));
    }

    public function cancel(CashAdvance $cashAdvance, CancelCashAdvanceAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($cashAdvance->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($cashAdvance));
    }

    /**
     * Karyawan target harus berada di cabang yang diizinkan sebelum validasi (anti-oracle).
     */
    private function ensureEmployeeInAllowedBranch(mixed $employeeId): void
    {
        EmployeeBranchScope::ensureEmployeeInAllowedBranch(
            $employeeId,
            fn (?int $recordBranchId, ?int $allowedBranchId) => $this->ensureRecordInAllowedBranch($recordBranchId, $allowedBranchId),
            fn (): ?int => $this->resolveBranchScope(null),
        );
    }

    private function guardDraft(CashAdvance $advance): void
    {
        if ($advance->status !== CashAdvance::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
        }
    }

    private function present(CashAdvance $advance, int $status = 200): JsonResponse
    {
        $advance->load(CashAdvance::RESOURCE_RELATIONS);

        return (new CashAdvanceResource($advance))->response()->setStatusCode($status);
    }
}

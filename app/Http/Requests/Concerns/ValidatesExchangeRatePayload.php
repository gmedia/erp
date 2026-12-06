<?php

namespace App\Http\Requests\Concerns;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ExchangeRate;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Aturan payload kurs bersama untuk Store dan Update (T2A-PR2, #1004).
 *
 * Mencegah dua kurs ambigu pada tanggal yang sama dalam scope
 * (company, branch, from, to, rate_type), termasuk kurs global (branch null).
 */
trait ValidatesExchangeRatePayload
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function exchangeRatePayloadRules(bool $isCreate): array
    {
        $required = $isCreate ? 'required' : 'sometimes';

        return [
            'from_currency' => [$required, 'string', 'size:3', 'exists:currencies,code'],
            'to_currency' => ['sometimes', 'required', 'string', 'size:3', 'exists:currencies,code'],
            'rate_type' => [$required, 'string', Rule::in(ExchangeRate::RATE_TYPES)],
            'rate' => [$required, 'numeric', 'gt:0', 'regex:/^\d+(\.\d{1,6})?$/'],
            'effective_from' => [$required, 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'source' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Normalisasi kode mata uang ke huruf besar hanya bila berupa string.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    protected function normalizeExchangeRateCurrencies(array $fields): array
    {
        foreach (['from_currency', 'to_currency'] as $key) {
            if (isset($fields[$key]) && is_string($fields[$key])) {
                $fields[$key] = strtoupper(trim($fields[$key]));
            }
        }

        return $fields;
    }

    /**
     * Validasi lintas-field. Dipanggil dari hook after() dan hanya berjalan bila field dasar lulus,
     * sehingga tidak pernah melempar ValueError / 500 pada input yang sudah ditolak.
     *
     * @param  array<string, mixed>  $payload  Nilai efektif (payload digabung dengan data tersimpan).
     */
    protected function validateExchangeRateRules(Validator $validator, array $payload, ?int $ignoreId): void
    {
        $basicFields = ['from_currency', 'to_currency', 'effective_from', 'effective_to', 'rate_type', 'branch_id'];

        if ($validator->errors()->hasAny($basicFields)) {
            return;
        }

        if ($payload['from_currency'] === $payload['to_currency']) {
            $validator->errors()->add('to_currency', __('fx.same_currency'));

            return;
        }

        $start = Carbon::createFromFormat('Y-m-d', (string) $payload['effective_from']);
        $end = is_string($payload['effective_to'] ?? null)
            ? Carbon::createFromFormat('Y-m-d', $payload['effective_to'])
            : null;

        if ($end !== null && $end->lt($start)) {
            $validator->errors()->add('effective_to', __('fx.effective_to_before_from'));

            return;
        }

        $this->ensureNoOverlappingRate($validator, $payload, $start, $end, $ignoreId);
    }

    /**
     * FK-safe: cabang menurunkan perusahaannya; tanpa cabang memakai perusahaan pertama yang ada.
     */
    protected function resolveExchangeRateCompanyId(?int $branchId): ?int
    {
        if ($branchId !== null) {
            return Branch::query()->whereKey($branchId)->value('company_id');
        }

        return Company::query()->orderBy('id')->value('id');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function ensureNoOverlappingRate(
        Validator $validator,
        array $payload,
        Carbon $start,
        ?Carbon $end,
        ?int $ignoreId,
    ): void {
        $branchId = is_numeric($payload['branch_id'] ?? null) ? (int) $payload['branch_id'] : null;
        $companyId = $this->resolveExchangeRateCompanyId($branchId);
        $newEnd = $end?->toDateString() ?? '9999-12-31';

        $overlaps = ExchangeRate::query()
            ->where('from_currency', $payload['from_currency'])
            ->where('to_currency', $payload['to_currency'])
            ->where('rate_type', $payload['rate_type'])
            ->where(fn (Builder $query) => $companyId === null
                ? $query->whereNull('company_id')
                : $query->where('company_id', $companyId))
            ->where(fn (Builder $query) => $branchId === null
                ? $query->whereNull('branch_id')
                : $query->where('branch_id', $branchId))
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->where('effective_from', '<=', $newEnd)
            ->whereRaw('COALESCE(effective_to, ?) >= ?', ['9999-12-31', $start->toDateString()])
            ->exists();

        if ($overlaps) {
            $validator->errors()->add('effective_from', __('fx.rate_overlap'));
        }
    }
}

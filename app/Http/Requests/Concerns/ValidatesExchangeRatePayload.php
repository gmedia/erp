<?php

namespace App\Http\Requests\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\ExchangeRate;
use Closure;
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
        $required = $isCreate ? ['required'] : ['sometimes', 'required'];

        return [
            'from_currency' => [...$required, 'string', 'size:3', 'exists:currencies,code'],
            'to_currency' => ['sometimes', 'required', 'string', 'size:3', 'exists:currencies,code'],
            'rate_type' => [...$required, 'string', Rule::in(ExchangeRate::RATE_TYPES)],
            'rate' => [...$required, 'numeric', 'gt:0', 'regex:/^\d{1,12}(\.\d{1,6})?\z/'],
            'effective_from' => [...$required, 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d'],
            'source' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * Aturan `branch_id` bersama: hanya integer positif (string digit tanpa tanda/spasi) yang lolos
     * closure strict; `exists` dijalankan setelahnya.
     *
     * @return array<int, mixed>
     */
    protected function exchangeRateBranchIdRules(bool $nullable, bool $sometimes = false): array
    {
        return [
            ...($sometimes ? ['sometimes'] : []),
            $nullable ? 'nullable' : 'required',
            'bail',
            function (string $attribute, mixed $value, Closure $fail): void {
                if ($value !== null && $this->parsePositiveBranchId($value) === null) {
                    $fail(__('fx.branch_id_invalid'));
                }
            },
            'exists:branches,id',
        ];
    }

    /**
     * Parse `branch_id` secara ketat. Hanya integer positif atau string desimal positif tanpa
     * tanda, spasi, desimal, atau leading zero. Selain itu -> null.
     */
    protected function parsePositiveBranchId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Otorisasi `branch_id` yang diminta terhadap cabang user. Dipanggil dari authorize() (sebelum validasi).
     *
     * - Permintaan kosong/null (kurs global) -> 403 `fx.global_rate_forbidden`.
     * - Permintaan integer positif yang berbeda -> 404 seragam.
     * - Permintaan tak valid (`true`, `2.0`, `"+2"`, `0`, `-1`, `[1]`, `"abc"`) -> ditolak 422 oleh validasi,
     *   bukan dianggap cabang lain.
     */
    protected function authorizeRequestedBranchId(mixed $requested, int $allowedBranchId): void
    {
        if ($requested === null || $requested === '') {
            throw ApiErrorException::translated(403, 'fx.global_rate_forbidden', 'fx.global_rate_forbidden');
        }

        $parsed = $this->parsePositiveBranchId($requested);

        if ($parsed !== null && $parsed !== $allowedBranchId) {
            abort(404);
        }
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
        $basicFields = [
            'from_currency', 'to_currency', 'effective_from', 'effective_to', 'rate_type', 'branch_id',
        ];

        if ($validator->errors()->hasAny($basicFields)) {
            return;
        }

        if ($payload['from_currency'] === $payload['to_currency']) {
            $validator->errors()->add('to_currency', __('fx.same_currency'));

            return;
        }

        $start = Carbon::createFromFormat('!Y-m-d', (string) $payload['effective_from']);
        $end = is_string($payload['effective_to'] ?? null)
            ? Carbon::createFromFormat('!Y-m-d', $payload['effective_to'])
            : null;

        if ($end !== null && $end->lt($start)) {
            $validator->errors()->add('effective_to', __('fx.effective_to_before_from'));

            return;
        }

        $this->ensureNoOverlappingRate($validator, $payload, $start, $end, $ignoreId);
    }

    /**
     * FK-safe: cabang menurunkan perusahaannya; tanpa cabang memakai perusahaan aktif request / default.
     * Satu-satunya sumber aturan `company_id` untuk Store, Update, dan overlap check.
     */
    protected function resolveExchangeRateCompanyId(?int $branchId): ?int
    {
        if ($branchId !== null) {
            return Branch::query()->whereKey($branchId)->value('company_id');
        }

        return app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();
    }

    /**
     * @param  array<string, mixed>  $payload  Harus memuat `company_id` efektif.
     */
    private function ensureNoOverlappingRate(
        Validator $validator,
        array $payload,
        Carbon $start,
        ?Carbon $end,
        ?int $ignoreId,
    ): void {
        $branchId = $this->parsePositiveBranchId($payload['branch_id'] ?? null);
        $companyId = $payload['company_id'] ?? null;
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
            ->where(fn (Builder $query) => $query
                ->whereNull('effective_to')
                ->orWhere('effective_to', '>=', $start->toDateString()))
            ->exists();

        if ($overlaps) {
            $validator->errors()->add('effective_from', __('fx.rate_overlap'));
        }
    }
}

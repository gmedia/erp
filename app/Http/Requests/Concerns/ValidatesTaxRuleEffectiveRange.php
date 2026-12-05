<?php

namespace App\Http\Requests\Concerns;

use App\Models\TaxRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Support\Carbon;

/**
 * Validasi rentang tanggal efektif aturan pajak (blueprint §3.2 B):
 * - effective_to >= effective_from (memakai nilai model eksisting bila field tidak dikirim).
 * - Tidak boleh overlap dengan aturan aktif lain pada (tax_group_id, tax_type). Diri sendiri diabaikan.
 *
 * Trait ini hanya dipakai oleh request yang menyediakan `taxRuleForValidation()`:
 * null pada store, model yang sedang diubah pada update.
 */
trait ValidatesTaxRuleEffectiveRange
{
    abstract protected function taxRuleForValidation(): ?TaxRule;

    protected function validateTaxRuleEffectiveRange(Validator $validator): void
    {
        // Bila field dasar sudah gagal validasi, nilainya tidak aman dipakai untuk cek rentang/overlap.
        if ($validator->errors()->hasAny(['tax_group_id', 'tax_type', 'is_active', 'effective_from', 'effective_to'])) {
            return;
        }

        $existing = $this->taxRuleForValidation();

        $groupId = $this->input('tax_group_id', $existing?->tax_group_id);
        $taxType = $this->input('tax_type', $existing?->tax_type);
        $isActive = (bool) $this->input('is_active', $existing === null ? true : $existing->is_active);
        $from = $this->resolveDate('effective_from', $existing?->effective_from);
        $to = $this->resolveDate('effective_to', $existing?->effective_to);

        if ($from === null) {
            return;
        }

        if ($to !== null && $to->lt($from)) {
            $validator->errors()->add('effective_to', __('tax_rules.effective_range_invalid'));

            return;
        }

        if (! $isActive || $groupId === null || $taxType === null) {
            return;
        }

        if ($this->hasOverlappingActiveRule((int) $groupId, (string) $taxType, $from, $to, $existing?->id)) {
            $validator->errors()->add('effective_from', __('tax_rules.overlapping_period'));
        }
    }

    /**
     * Input tanggal yang dikirim menang; bila tidak dikirim, pakai nilai model (partial PUT).
     */
    private function resolveDate(string $key, mixed $fallback): ?Carbon
    {
        if ($this->has($key)) {
            $value = $this->input($key);

            if (! is_scalar($value)) {
                return null;
            }

            return $value === '' ? null : Carbon::parse((string) $value)->startOfDay();
        }

        return $fallback instanceof Carbon ? $fallback->copy()->startOfDay() : null;
    }

    /**
     * Dua rentang inklusif tumpang tindih bila awal A <= akhir B dan awal B <= akhir A.
     * `effective_to` null berarti tak terbatas.
     */
    private function hasOverlappingActiveRule(int $groupId, string $taxType, Carbon $from, ?Carbon $to, ?int $ignoreId): bool
    {
        return TaxRule::query()
            ->active()
            ->where('tax_group_id', $groupId)
            ->where('tax_type', $taxType)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where('effective_from', '<=', $to?->toDateString() ?? '9999-12-31')
            ->where(function ($query) use ($from): void {
                $query->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $from->toDateString());
            })
            ->exists();
    }
}

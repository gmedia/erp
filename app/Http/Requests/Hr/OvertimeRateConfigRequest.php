<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\OvertimeRateConfig;
use Illuminate\Validation\Rule;

/**
 * Validasi konfigurasi tarif lembur (store & update, T3A-PR3b #1044).
 *
 * Overlap 2D: rentang tanggal efektif dan rentang tier jam pada day_type yang sama
 * tidak boleh bertabrakan. Dicek di after() dengan short-circuit bila field dasar gagal.
 */
class OvertimeRateConfigRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'day_type' => ['required', 'string', Rule::in(OvertimeRateConfig::DAY_TYPES)],
            'hour_tier_from' => ['required', 'integer', 'min:1', 'max:12'],
            'hour_tier_to' => ['nullable', 'integer', 'min:1', 'max:12', 'gte:hour_tier_from'],
            'multiplier' => ['required', 'numeric', 'min:1', 'max:9999.99', 'regex:/^\d{1,4}(\.\d{1,2})?$/'],
            'hourly_divisor' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Dipanggil controller setelah validasi dasar lolos. Mengembalikan true bila tier
     * bertabrakan dengan konfigurasi aktif lain (overlap 2D: tanggal + tier jam).
     */
    public function hasOverlap(): bool
    {
        $ignoreId = $this->route('overtime_rate_config')?->getKey();

        return OvertimeRateConfig::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where('day_type', $this->string('day_type')->toString())
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $this->effectiveToOrFarFuture())
            ->where(function ($query): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $this->string('effective_from')->toString());
            })
            ->where('hour_tier_from', '<=', $this->tierUpperBound())
            ->where(function ($query): void {
                $query->whereNull('hour_tier_to')
                    ->orWhere('hour_tier_to', '>=', $this->integer('hour_tier_from'));
            })
            ->exists();
    }

    private function effectiveToOrFarFuture(): string
    {
        return $this->filled('effective_to') ? $this->string('effective_to')->toString() : '9999-12-31';
    }

    private function tierUpperBound(): int
    {
        return $this->filled('hour_tier_to') ? $this->integer('hour_tier_to') : 99;
    }
}

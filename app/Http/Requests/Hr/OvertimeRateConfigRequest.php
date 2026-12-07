<?php

namespace App\Http\Requests\Hr;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\OvertimeRateConfig;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validasi konfigurasi tarif lembur (store & update, T3A-PR3b #1044).
 *
 * - PUT/PATCH bersifat parsial: field wajib memakai `sometimes`; nilai tersimpan dipakai
 *   sebagai fallback di after() untuk cek rentang tier dan tanggal.
 * - Overlap 2D: rentang tanggal efektif dan rentang tier jam pada day_type yang sama
 *   tidak boleh bertabrakan (hasOverlap()).
 */
class OvertimeRateConfigRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('PUT') || $this->isMethod('PATCH') ? 'sometimes' : 'required';

        return [
            'day_type' => [$required, 'string', Rule::in(OvertimeRateConfig::DAY_TYPES)],
            'hour_tier_from' => [$required, 'integer', 'min:1', 'max:12'],
            'hour_tier_to' => ['nullable', 'integer', 'min:1', 'max:12'],
            'multiplier' => [$required, 'numeric', 'min:1', 'max:9999.99', 'regex:/^\d{1,4}(\.\d{1,2})?$/'],
            'hourly_divisor' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'effective_from' => [$required, 'date', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date', 'date_format:Y-m-d'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Rentang tier dan tanggal, memakai nilai tersimpan bila field tidak dikirim (PUT parsial).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $current = $this->route('overtime_rate_config');
                $from = $this->mergedValue('hour_tier_from', $current?->hour_tier_from);
                $to = $this->mergedValue('hour_tier_to', $current?->hour_tier_to);
                $effectiveFrom = $this->mergedDate('effective_from', $current?->effective_from);
                $effectiveTo = $this->mergedDate('effective_to', $current?->effective_to);

                if ($to !== null && $from !== null && (int) $to < (int) $from) {
                    $validator->errors()->add(
                        'hour_tier_to',
                        'hour_tier_to must be greater than or equal to hour_tier_from.',
                    );
                }

                if ($effectiveTo !== null && $effectiveFrom !== null && $effectiveTo < $effectiveFrom) {
                    $validator->errors()->add(
                        'effective_to',
                        'effective_to must be greater than or equal to effective_from.',
                    );
                }
            },
        ];
    }

    /**
     * Dipanggil controller setelah validasi dasar lolos. Mengembalikan true bila tier
     * bertabrakan dengan konfigurasi aktif lain (overlap 2D: tanggal + tier jam).
     */
    public function hasOverlap(): bool
    {
        $current = $this->route('overtime_rate_config');
        $ignoreId = $current?->getKey();

        $dayType = (string) $this->mergedValue('day_type', $current?->day_type);
        $from = (int) $this->mergedValue('hour_tier_from', $current?->hour_tier_from);
        $to = $this->mergedValue('hour_tier_to', $current?->hour_tier_to);
        $effectiveFrom = $this->mergedDate('effective_from', $current?->effective_from) ?? '1970-01-01';
        $effectiveTo = $this->mergedDate('effective_to', $current?->effective_to);
        // Default kolom is_active = true (store tanpa field ini dianggap aktif).
        $isActive = (bool) $this->mergedValue('is_active', $current === null ? true : $current->is_active);

        // Konfigurasi nonaktif tidak bersaing dengan jadwal aktif lain.
        if (! $isActive) {
            return false;
        }

        return OvertimeRateConfig::query()
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->where('day_type', $dayType)
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $effectiveTo ?? '9999-12-31')
            ->where(function ($query) use ($effectiveFrom): void {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $effectiveFrom);
            })
            ->where('hour_tier_from', '<=', $to !== null ? (int) $to : 99)
            ->where(function ($query) use ($from): void {
                $query->whereNull('hour_tier_to')
                    ->orWhere('hour_tier_to', '>=', $from);
            })
            ->exists();
    }

    private function mergedValue(string $key, mixed $stored): mixed
    {
        return $this->has($key) ? $this->input($key) : $stored;
    }

    private function mergedDate(string $key, mixed $stored): ?string
    {
        $value = $this->has($key) ? $this->input($key) : $stored;

        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->toDateString();
        }

        return Carbon::parse((string) $value)->toDateString();
    }
}

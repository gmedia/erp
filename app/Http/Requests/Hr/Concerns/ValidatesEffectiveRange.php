<?php

namespace App\Http\Requests\Hr\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Validasi rentang berlaku tarif PPh 21 / BPJS (T3A-PR4, #1037).
 *
 * - `effective_to` (bila ada) tidak boleh sebelum `effective_from`.
 * - Dua baris dengan kunci sama (mis. program BPJS, kategori TER) tidak boleh tumpang tindih
 *   rentangnya; baris yang sedang diubah dikecualikan dari pengecekan.
 */
trait ValidatesEffectiveRange
{
    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $scopeKeys  kolom pembeda baris (mis. ['program' => 'jkn'])
     * @return callable(Validator): void
     */
    protected function effectiveRangeRule(string $modelClass, array $scopeKeys, ?Model $current): callable
    {
        return function (Validator $validator) use ($modelClass, $scopeKeys, $current): void {
            $from = $this->input('effective_from');
            $to = $this->input('effective_to');

            if (! is_string($from) || $from === '') {
                return;
            }

            if (is_string($to) && $to !== '' && $to < $from) {
                $validator->errors()->add('effective_to', __('payroll.effective_to_before_from'));

                return;
            }

            $query = $modelClass::query();

            foreach ($scopeKeys as $column => $value) {
                $query->where($column, $value);
            }

            if ($current !== null) {
                $query->whereKeyNot($current->getKey());
            }

            // Dua rentang [a1,b1] dan [a2,b2] tumpang tindih bila a1 <= b2 dan b1 >= a2 (b null = tak terbatas).
            $hasUpperBound = is_string($to) && $to !== '';

            $overlap = $query
                ->where(function (Builder $inner) use ($from): void {
                    $inner->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $from);
                })
                ->when($hasUpperBound, fn (Builder $q) => $q->whereDate('effective_from', '<=', (string) $to))
                ->exists();

            if ($overlap) {
                $validator->errors()->add('effective_from', __('payroll.effective_range_overlap'));
            }
        };
    }
}

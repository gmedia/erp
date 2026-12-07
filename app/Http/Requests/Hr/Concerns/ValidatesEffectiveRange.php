<?php

namespace App\Http\Requests\Hr\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Validasi rentang berlaku tarif PPh 21 / BPJS (T3A-PR4, #1037).
 *
 * - `effective_to` (bila ada) tidak boleh sebelum `effective_from`.
 * - Dua baris dengan kunci sama (mis. program BPJS, kategori TER, global Pasal 17) tidak boleh
 *   tumpang tindih secara 2D: rentang tanggal berlaku DAN rentang nominal `(a, b]` sama-sama
 *   tumpang tindih. Lapisan yang berdampingan pada nominal (mis. `(0, 5400000]` dan
 *   `(5400000, 5650000]`) tetap diizinkan.
 * - Nilai yang tidak dikirim pada PUT parsial diambil dari baris tersimpan (`$current`), sehingga
 *   pembaruan sebagian tidak bisa melewati validasi rentang.
 * - Callback `after()` tidak berjalan bila aturan dasar sudah gagal (mencegah 500 dari nilai cacat).
 */
trait ValidatesEffectiveRange
{
    /**
     * @param  class-string<Model>  $modelClass
     * @param  array<string, mixed>  $scopeKeys  kolom pembeda baris (mis. ['program' => 'jkn'])
     * @param  string|null  $amountFromColumn  kolom batas bawah nominal (mis. 'gross_from'); null bila tidak ada
     * @param  string|null  $amountToColumn  kolom batas atas nominal (mis. 'gross_to'); null bila tidak ada
     * @return callable(Validator): void
     */
    protected function effectiveRangeRule(
        string $modelClass,
        array $scopeKeys,
        ?Model $current,
        ?string $amountFromColumn = null,
        ?string $amountToColumn = null,
    ): callable {
        return function (Validator $validator) use ($modelClass, $scopeKeys, $current, $amountFromColumn, $amountToColumn): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $from = $this->effectiveDateInput('effective_from', $current);
            $to = $this->effectiveDateInput('effective_to', $current);

            if ($from === null) {
                return;
            }

            if ($to !== null && $to < $from) {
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

            $amountBounds = $this->amountBounds($amountFromColumn, $amountToColumn, $current);

            $overlap = $query
                ->where(function (Builder $inner) use ($from): void {
                    $inner->whereNull('effective_to')
                        ->orWhereDate('effective_to', '>=', $from);
                })
                ->when($to !== null, fn (Builder $q) => $q->whereDate('effective_from', '<=', $to))
                ->when(
                    $amountBounds !== null && $amountFromColumn !== null && $amountToColumn !== null,
                    fn (Builder $q) => $this->applyAmountOverlap($q, $amountBounds, $amountFromColumn, $amountToColumn),
                )
                ->exists();

            if ($overlap) {
                $validator->errors()->add('effective_from', __('payroll.effective_range_overlap'));
            }
        };
    }

    /**
     * Nilai nominal terpadu (input atau baris tersimpan) untuk pembanding `to > from` di callback `after()`.
     */
    protected function amountValue(string $field, ?Model $current): ?string
    {
        return $this->amountInput($field, $current);
    }

    /**
     * Nilai tanggal efektif dari input; bila field tidak dikirim (PUT parsial) pakai nilai tersimpan.
     */
    private function effectiveDateInput(string $field, ?Model $current): ?string
    {
        if ($this->exists($field)) {
            $value = $this->input($field);

            return is_string($value) && $value !== '' ? $value : null;
        }

        $stored = $current?->getAttribute($field);

        if ($stored instanceof DateTimeInterface) {
            return $stored->format('Y-m-d');
        }

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    /**
     * Rentang nominal `(a, b]` dari input atau baris tersimpan. Mengembalikan null bila tidak berlaku.
     *
     * @return array{0: string, 1: string|null}|null
     */
    private function amountBounds(?string $fromColumn, ?string $toColumn, ?Model $current): ?array
    {
        if ($fromColumn === null || $toColumn === null) {
            return null;
        }

        $from = $this->amountInput($fromColumn, $current);

        if ($from === null) {
            return null;
        }

        // Batas atas kosong = +tak hingga.
        return [$from, $this->amountInput($toColumn, $current)];
    }

    /**
     * Nilai nominal sebagai string berskala 2. Null bila kosong/tidak valid (batas atas null = tak hingga).
     */
    private function amountInput(string $field, ?Model $current): ?string
    {
        if ($this->exists($field)) {
            $value = $this->input($field);
        } else {
            $value = $current?->getAttribute($field);
        }

        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        // Pembanding nominal memakai BCMath-friendly string berskala 2 (tanpa float di perbandingan).
        return bcadd((string) $value, '0', 2);
    }

    /**
     * Terapkan overlap nominal `(a1, b1]` vs `(a2, b2]` ke query baris lain (a2/b2 = kolom baris).
     *
     * Overlap bila (b2 IS NULL OR b2 > a1) AND (b1 IS NULL OR a2 < b1).
     *
     * @param  array{0: string, 1: string|null}  $bounds  [a1, b1] dari baris yang sedang divalidasi
     */
    private function applyAmountOverlap(Builder $query, array $bounds, string $fromColumn, string $toColumn): Builder
    {
        [$a1, $b1] = $bounds;

        return $query
            ->where(function (Builder $inner) use ($toColumn, $a1): void {
                $inner->whereNull($toColumn)
                    ->orWhere($toColumn, '>', $a1);
            })
            ->when($b1 !== null, fn (Builder $q) => $q->where($fromColumn, '<', $b1));
    }
}

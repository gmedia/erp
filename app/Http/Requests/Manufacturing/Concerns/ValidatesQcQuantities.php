<?php

namespace App\Http\Requests\Manufacturing\Concerns;

use App\Models\QcInspection;
use Illuminate\Validation\Validator;

/**
 * Invariant kuantitas inspeksi mutu (T6B-PR3, #1334) memakai nilai efektif:
 * payload bila dikirim, selain itu nilai tersimpan. Semua aritmetika BCMath.
 */
trait ValidatesQcQuantities
{
    protected function assertQuantityInvariant(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $current = $this->route('qcInspection');
        $current = $current instanceof QcInspection ? $current : null;

        $inspected = $this->effectiveDecimal('inspected_qty', $current);
        $passed = $this->effectiveDecimal('passed_qty', $current);
        $failed = $this->effectiveDecimal('failed_qty', $current);

        if (bccomp(bcadd($passed, $failed, 4), $inspected, 4) > 0) {
            $validator->errors()->add('passed_qty', __('qc_api.quantity_invariant_violated'));
        }
    }

    private function effectiveDecimal(string $key, ?QcInspection $current): string
    {
        $value = $this->input($key);

        if ($value === null || $value === '') {
            $value = $current?->getAttribute($key);
        }

        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || preg_match('/^\d{1,14}(\.\d{1,4})?$/', trim($value)) !== 1) {
            return '0.0000';
        }

        return bcadd(trim($value), '0', 4);
    }
}

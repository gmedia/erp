<?php

namespace App\Services\Tax;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Pemformat nilai bersama untuk generator XML dan CSV Coretax.
 *
 * Atribut dibaca dengan `data_get`, sehingga pemetaan template boleh berupa dot-path relasi
 * (mis. `replacedTaxInvoice.tax_invoice_number`, `taxRule.tax_type`). Relasi harus sudah
 * di-eager-load oleh resolver agar tidak memicu query per baris.
 */
final class CoretaxRecordValueFormatter
{
    /**
     * Nilai mentah sebuah atribut/dot-path record sebagai teks siap tulis.
     */
    public function text(Model $record, string $attribute): string
    {
        $value = data_get($record, $attribute);

        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Nilai header metadata batch (skalar, bool, atau tanggal) sebagai teks.
     */
    public function scalar(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        return is_scalar($value) ? (string) $value : '';
    }
}

<?php

namespace App\Http\Requests\Tax;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pola bersama dokumen pajak (Faktur Pajak & Bukti Potong PPh): otorisasi cabang, urutan
 * `after()` (format identitas dulu, lalu keunikan nomor), dan validasi NPWP/NIK/NITKU.
 *
 * Subclass menyediakan route key, kolom nomor, model, dan pesan unik lewat hook di bawah.
 */
abstract class AbstractTaxDocumentRequest extends AuthorizedFormRequest
{
    use ResolvesBranchScope;

    public function authorize(): bool
    {
        $document = $this->route($this->taxDocumentRouteKey());

        if ($document instanceof Model) {
            $allowedBranchId = $this->resolveBranchScope(null);

            // Dokumen cabang lain: 404 sebelum rules() berjalan (tidak membocorkan keberadaan).
            if ($allowedBranchId !== null && (int) $document->getAttribute('branch_id') !== $allowedBranchId) {
                throw new NotFoundHttpException;
            }
        }

        return true;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->validateTaxFormat($validator);

                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $this->validateNumberUniqueness($validator);
            },
        ];
    }

    /** Nama route parameter model dokumen, mis. `tax_invoice`. */
    abstract protected function taxDocumentRouteKey(): string;

    /** Nama kolom nomor dokumen, mis. `tax_invoice_number`. */
    abstract protected function numberField(): string;

    /** Kelas model dokumen untuk pengecekan keunikan. */
    abstract protected function documentModelClass(): string;

    /** Pesan validasi ketika nomor sudah dipakai. */
    abstract protected function numberTakenMessage(): string;

    /**
     * Nomor dokumen unik per scope (cabang, arah, dan kunci tambahan dari subclass).
     * Dicek di after() agar tidak pernah HTTP 500 akibat unique index saat input lain sudah gagal.
     */
    protected function validateNumberUniqueness(Validator $validator): void
    {
        $number = $this->numberForUniqueness();

        if (! is_string($number) || $number === '') {
            return;
        }

        $scope = $this->scopeForNumberUniqueness();

        if ($scope === null) {
            return;
        }

        $exists = $this->documentModelClass()::query()
            ->where('branch_id', $scope['branch_id'])
            ->where('direction', $scope['direction'])
            ->when(array_key_exists('replacement_sequence', $scope), fn ($query) => $query
                ->where('replacement_sequence', $scope['replacement_sequence'] ?? null))
            ->where($this->numberField(), $number)
            ->when($scope['ignore_id'] !== null, fn ($query) => $query->whereKeyNot($scope['ignore_id']))
            ->exists();

        if ($exists) {
            $validator->errors()->add($this->numberField(), $this->numberTakenMessage());
        }
    }

    /**
     * @return array{branch_id: int, direction: string, ignore_id: int|null, replacement_sequence?: int}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        return null;
    }

    /**
     * Nomor yang dicek: dari payload bila dikirim; bila tidak (PUT yang hanya mengubah direction),
     * pakai nomor tersimpan agar keunikan tetap diperiksa.
     */
    protected function numberForUniqueness(): mixed
    {
        if ($this->has($this->numberField())) {
            return $this->input($this->numberField());
        }

        $document = $this->route($this->taxDocumentRouteKey());

        return $document instanceof Model ? $document->getAttribute($this->numberField()) : null;
    }

    /**
     * Format digit identitas bila diisi: NPWP 16, NIK 16, NITKU 22 (batas panjang sama dengan regex).
     */
    protected function validateTaxFormat(Validator $validator): void
    {
        $checks = [
            'counterparty_npwp_16' => 16,
            'counterparty_nik' => 16,
            'counterparty_nitku_22' => 22,
        ];

        foreach ($checks as $field => $length) {
            $value = $this->input($field);

            if ($value === null || $value === '') {
                continue;
            }

            if (! is_string($value) || ! preg_match('/^\d{' . $length . '}$/', $value)) {
                $validator->errors()->add($field, __('tax_invoices.identity_digits', ['length' => $length]));
            }
        }
    }
}

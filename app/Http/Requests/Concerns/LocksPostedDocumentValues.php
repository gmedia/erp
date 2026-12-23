<?php

namespace App\Http\Requests\Concerns;

use DateTimeInterface;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;

/**
 * Mengunci item, alokasi, dan nilai dokumen yang sudah terposting (Issue #375).
 *
 * Dokumen terposting = punya journal_entry_id dan bukan draft. Dokumen yang sedang
 * menunggu persetujuan selisih 3-way match (`pending_match_approval`) juga dikunci
 * meski belum dijurnal agar nilai tidak dapat diubah setelah gerbang match dievaluasi.
 * Nilai yang berbeda dari tersimpan ditolak 422; payload identik tetap diterima.
 * Perubahan status (kirim ulang, batal/void) ditangani validasi transisi.
 */
trait LocksPostedDocumentValues
{
    /** Default nilai field kredit potong bila key tidak dikirim. */
    private const WITHHOLDING_DEFAULTS = [
        'withholding_amount' => 0,
        'withholding_tax_slip_id' => null,
    ];

    /** Tag proyek (T4C-PR3a, #1105): kunci yang dihilangkan dianggap null, sehingga tag tidak bisa dihapus lewat PUT. */
    private const PROJECT_TAG_FIELDS = ['project_id', 'project_task_id'];

    /** @return array<int, string> field nilai yang dibandingkan dengan data tersimpan */
    protected function lockedValueFields(): array
    {
        return ['total_amount', 'subtotal', 'grand_total', 'amount_paid', 'amount_received', 'amount_due'];
    }

    /** @return array<int, string> field koleksi (items/allocations) yang tidak boleh diubah */
    protected function lockedCollectionFields(): array
    {
        return ['items', 'allocations'];
    }

    /**
     * Header yang ikut posting (pihak, cabang, tahun fiskal, tanggal, mata uang, akun).
     * Nilai sama tetap diterima; yang berbeda ditolak 422.
     *
     * @return array<int, string>
     */
    protected function lockedHeaderFields(): array
    {
        return [
            'customer_id', 'supplier_id', 'branch_id', 'department_id', 'fiscal_year_id', 'currency',
            'customer_invoice_id', 'goods_receipt_id', 'purchase_order_id', 'payment_method',
            'invoice_date', 'bill_date', 'receipt_date', 'payment_date', 'supplier_invoice_date',
            'credit_note_date', 'due_date', 'bank_account_id', 'account_id', 'exchange_rate',
        ];
    }

    protected function validatePostedDocumentLock(Validator $validator, ?Model $document): void
    {
        if ($document === null) {
            return;
        }

        $status = $document->getAttribute('status');
        $isPendingMatchApproval = $status === 'pending_match_approval';

        if ($document->getAttribute('journal_entry_id') === null && ! $isPendingMatchApproval) {
            return;
        }

        if ($status === 'draft') {
            return;
        }

        foreach ($this->changedLockedFields($document, $this->lockedValueFields(), $this->lockedHeaderFields()) as $field) {
            $this->addPostedLockError($validator, $field);
        }
    }

    /**
     * Field yang dikirim dengan isi berbeda dari yang tersimpan, termasuk item/alokasi. Payload identik menghasilkan
     * daftar kosong.
     *
     * @param  array<int, string>  $valueFields
     * @param  array<int, string>  $headerFields
     * @return list<string>
     */
    protected function changedLockedFields(Model $document, array $valueFields, array $headerFields): array
    {
        $changed = [];

        foreach ($valueFields as $field) {
            if ($this->has($field) && ! $this->valueMatches($document, $field)) {
                $changed[] = $field;
            }
        }

        foreach ($headerFields as $field) {
            if ($this->has($field) && ! $this->headerMatches($document, $field)) {
                $changed[] = $field;
            }
        }

        foreach ($this->lockedCollectionFields() as $field) {
            if (! $this->has($field)) {
                continue;
            }

            $incoming = $this->input($field);

            if (! is_array($incoming) || ! $this->collectionMatches($document, $field, $incoming)) {
                $changed[] = $field;
            }
        }

        return $changed;
    }

    private function headerMatches(Model $document, string $field): bool
    {
        $stored = $document->getAttribute($field);
        $incoming = $this->input($field);

        if ($stored instanceof DateTimeInterface) {
            $stored = $stored->format('Y-m-d');
        }

        if (is_string($incoming) && preg_match('/^\d{4}-\d{2}-\d{2}/', $incoming) === 1) {
            $incoming = substr($incoming, 0, 10);
        }

        // Kurs dibandingkan pada 6 desimal: "1.5" dan "1.500000" dianggap sama.
        if ($field === 'exchange_rate') {
            // Notasi ilmiah ("1e5") lolos is_numeric() tetapi melempar ValueError di bccomp() (PHP 8.4).
            $pattern = '/\A\d{1,12}(\.\d{1,6})?\z/';
            $in = is_string($incoming) ? $incoming : (is_int($incoming) ? (string) $incoming : null);
            $st = is_string($stored) ? $stored : (is_int($stored) ? (string) $stored : null);

            return $in !== null && $st !== null
                && preg_match($pattern, $in) === 1
                && preg_match($pattern, $st) === 1
                && bccomp($in, $st, 6) === 0;
        }

        return $this->scalarEquals($incoming, $stored);
    }

    private function valueMatches(Model $document, string $field): bool
    {
        $incoming = $this->input($field);

        if (! is_numeric($incoming)) {
            return false;
        }

        return round((float) $incoming, 2) === round((float) $document->getAttribute($field), 2);
    }

    /**
     * Koleksi sama bila jumlah baris sama dan tiap baris (per posisi) identik
     * pada field yang memengaruhi nilai, akun, dan tujuan alokasi.
     *
     * @param  array<int, mixed>  $incoming
     */
    private function collectionMatches(Model $document, string $field, array $incoming): bool
    {
        $stored = $document->loadMissing($field)->getRelation($field)->values();

        if ($stored->count() !== count($incoming) || $incoming === []) {
            return false;
        }

        foreach ($incoming as $index => $row) {
            if (! is_array($row) || ! $this->rowMatches($stored[$index], $row)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function rowMatches(Model $storedRow, array $row): bool
    {
        foreach ($this->lockedRowFields() as $key) {
            // Kredit potong: default 0/null hanya bila baris tersimpan memang memiliki kolom tersebut
            // (ArReceipt/ApPayment allocation). Dokumen lain (CustomerInvoice, SupplierBill, CreditNote)
            // tidak punya kolom ini, sehingga tetap dilewati seperti sebelumnya.
            if (! array_key_exists($key, $row)) {
                if (array_key_exists($key, self::WITHHOLDING_DEFAULTS)
                    && array_key_exists($key, $storedRow->getAttributes())) {
                    $row[$key] = self::WITHHOLDING_DEFAULTS[$key];
                } elseif (in_array($key, self::PROJECT_TAG_FIELDS, true)
                    && array_key_exists($key, $storedRow->getAttributes())) {
                    $row[$key] = null;
                } else {
                    continue;
                }
            }

            if (! $this->scalarEquals($row[$key], $storedRow->getAttribute($key))) {
                return false;
            }
        }

        return true;
    }

    /** Field baris yang dikunci: nilai, akun, produk, pajak, diskon, dan tujuan alokasi. */
    private function lockedRowFields(): array
    {
        return [
            'account_id', 'product_id', 'unit_id', 'quantity', 'unit_price',
            'discount_percent', 'tax_percent', 'line_total', 'allocated_amount',
            'customer_invoice_id', 'supplier_bill_id', 'discount_given', 'discount_taken',
            'withholding_amount', 'withholding_tax_slip_id',
            'project_id', 'project_task_id',
        ];
    }

    private function scalarEquals(mixed $incoming, mixed $stored): bool
    {
        if (is_numeric($incoming) && is_numeric($stored)) {
            return round((float) $incoming, 4) === round((float) $stored, 4);
        }

        return (string) ($incoming ?? '') === (string) ($stored ?? '');
    }

    private function addPostedLockError(Validator $validator, string $field): void
    {
        $validator->errors()->add($field, __('posted_document.values_locked'));
    }
}

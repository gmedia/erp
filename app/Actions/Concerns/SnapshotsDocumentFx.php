<?php

namespace App\Actions\Concerns;

use App\Models\Branch;
use App\Services\Currency\DocumentFxSnapshotService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Snapshot kurs komersial dokumen saat sinkron item/alokasi (T2A-PR4, #1020).
 *
 * Kurs eksplisit dibaca dari atribut `exchange_rate` yang sudah tersimpan/terisi; kosong -> resolusi
 * PSAK 10. Konteks cabang & perusahaan diturunkan dari dokumen (sumber tunggal, bukan dari input).
 */
trait SnapshotsDocumentFx
{
    /**
     * Apakah PUT mengganti mata uang tanpa kurs eksplisit (B4). Dihitung SEBELUM update(), karena
     * setelah update() mata uang tersimpan sudah berubah dan perbandingannya tidak lagi berarti.
     *
     * @param  array<string, mixed>  $validated
     */
    public function currencyChangesWithoutRate(Model $document, array $validated): bool
    {
        return array_key_exists('currency', $validated)
            && ! array_key_exists('exchange_rate', $validated)
            && strtoupper((string) $validated['currency']) !== strtoupper((string) $document->getAttribute('currency'));
    }

    /**
     * Reset kurs di dalam transaksi SEBELUM items/allocations disinkron (Blocker #2c): ganti mata uang
     * bersama items/allocations tanpa exchange_rate harus memakai resolusi ulang, bukan kurs lama.
     * Dipanggil dari callback sync (setelah update() payload), sehingga forceFill tersimpan.
     *
     * @param  array<string, mixed>  $changes
     */
    public function resetRateBeforeSync(Model $document, array $changes, bool $currencyChanged): void
    {
        if (! $currencyChanged || array_key_exists('exchange_rate', $changes)) {
            return;
        }

        $this->clearRateForCurrencyChange($document, $changes, true);
        $document->save();
    }

    /**
     * @return array{exchange_rate: string, base_subtotal: string, base_tax_amount: string, base_grand_total: string}
     */
    protected function fxSnapshot(
        Model $document,
        float|string $subtotal,
        float|string $taxAmount,
        float|string $grandTotal,
        string $dateAttribute = 'invoice_date',
        ?string $currencyOverride = null,
    ): array {
        return app(DocumentFxSnapshotService::class)->invoiceTotals(
            $this->fxCurrency($document, $currencyOverride),
            $this->fxDocumentDate($document, $dateAttribute),
            $this->fxBranchId($document),
            $this->fxCompanyId($document),
            $this->fxExplicitRate($document, $currencyOverride),
            $this->fxNumeric($subtotal),
            $this->fxNumeric($taxAmount),
            $this->fxNumeric($grandTotal),
        );
    }

    /**
     * @return array{exchange_rate: string, base_amount: string}
     */
    protected function fxPaymentSnapshot(
        Model $document,
        float|string $amount,
        string $dateAttribute,
        ?string $currencyOverride = null,
    ): array {
        return app(DocumentFxSnapshotService::class)->paymentTotals(
            $this->fxCurrency($document, $currencyOverride),
            $this->fxDocumentDate($document, $dateAttribute),
            $this->fxBranchId($document),
            $this->fxCompanyId($document),
            $this->fxExplicitRate($document, $currencyOverride),
            $this->fxNumeric($amount),
        );
    }

    /**
     * Kebutuhan ulang snapshot pada PUT draft tanpa items/allocations (B4): mata uang, kurs, tanggal,
     * atau total berubah. Jika mata uang berubah tanpa kurs eksplisit, kurs lama tidak dipakai ulang
     * (IDR = 1, valas = resolve PSAK 10).
     *
     * @param  array<string, mixed>  $changes  atribut yang dikirim pada PUT
     * @return bool true bila snapshot perlu dihitung ulang oleh pemanggil
     */
    /**
     * Refresh snapshot pembayaran (AR receipt / AP payment) pada draft PUT tanpa allocations (B4).
     * Sumber tunggal untuk kedua action agar tidak menduplikasi alur reset kurs & snapshot.
     *
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $watchedAttributes
     */
    protected function refreshPaymentFxOnUpdate(
        Model $payment,
        array $changes,
        array $watchedAttributes,
        string $dateAttribute,
        bool $currencyChanged,
        bool $snapshottable,
    ): void {
        if (! $snapshottable || ! $this->prepareFxRefresh($changes, $watchedAttributes, $currencyChanged)) {
            return;
        }

        $this->clearRateForCurrencyChange($payment, $changes, $currencyChanged);

        $payment->update($this->fxPaymentSnapshot($payment, (float) $payment->getAttribute('total_amount'), $dateAttribute));
    }

    /**
     * Aturan tunggal reset kurs (B4): mata uang berganti tanpa kurs eksplisit -> kurs dikosongkan agar
     * snapshot menerapkan resolusi ulang (IDR = 1, valas = PSAK 10), bukan kurs mata uang lama.
     *
     * @param  array<string, mixed>  $changes
     */
    protected function clearRateForCurrencyChange(Model $document, array $changes, bool $currencyChanged): void
    {
        // Kolom exchange_rate NOT NULL (default 1): "kosong" = 1.000000, yang oleh fxExplicitRate()
        // diperlakukan sebagai tidak-eksplisit untuk valas sehingga resolusi PSAK 10 berlaku.
        if ($currencyChanged && ! array_key_exists('exchange_rate', $changes)) {
            $document->forceFill(['exchange_rate' => '1.000000']);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  list<string>  $watchedAttributes
     */
    protected function prepareFxRefresh(array $changes, array $watchedAttributes, bool $currencyChanged): bool
    {
        if ($currencyChanged) {
            return true;
        }

        foreach ($watchedAttributes as $attribute) {
            if (array_key_exists($attribute, $changes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ulang snapshot header invoice-like (subtotal/pajak/grand total) pada draft PUT tanpa items (B4).
     *
     * @param  array<string, mixed>  $changes
     */
    protected function refreshInvoiceLikeFx(Model $document, array $changes, string $dateAttribute, bool $currencyChanged): void
    {
        // Dokumen sudah dijurnal atau dibatalkan/void tidak boleh menyentuh snapshot base_* (Blocker #2d).
        if (! $this->shouldRefreshInvoiceLikeFx($document)) {
            return;
        }

        if (! $this->prepareFxRefresh($changes, ['grand_total', 'subtotal', 'tax_amount', 'exchange_rate', $dateAttribute], $currencyChanged)) {
            return;
        }

        $this->clearRateForCurrencyChange($document, $changes, $currencyChanged);

        $document->update($this->fxSnapshot(
            $document,
            (string) $document->getAttribute('subtotal'),
            (string) $document->getAttribute('tax_amount'),
            (string) $document->getAttribute('grand_total'),
            $dateAttribute,
        ));
    }

    /**
     * Snapshot header hanya untuk dokumen belum dijurnal dan tidak dibatalkan/void (Blocker #2d).
     * Dipakai bersama oleh invoice-like dan credit note agar aturan tidak diduplikasi.
     */
    protected function shouldRefreshInvoiceLikeFx(Model $document): bool
    {
        return $document->getAttribute('journal_entry_id') === null
            && ! in_array($document->getAttribute('status'), ['cancelled', 'void'], true);
    }

    /**
     * Snapshot hanya untuk dokumen yang masih dapat diedit: status posted/void/cancelled tidak
     * boleh mengubah kurs yang sudah dijurnal.
     *
     * @param  list<string>  $postedStatuses
     */
    protected function shouldSnapshotFx(?string $status, array $postedStatuses): bool
    {
        return ! in_array($status, [...$postedStatuses, 'cancelled', 'void'], true);
    }

    private function fxDocumentDate(Model $document, string $attribute): string
    {
        $value = $document->getAttribute($attribute);

        return $value instanceof Carbon ? $value->toDateString() : (string) $value;
    }

    private function fxBranchId(Model $document): ?int
    {
        $branchId = $document->getAttribute('branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    private function fxCompanyId(Model $document): ?int
    {
        $branchId = $this->fxBranchId($document);

        if ($branchId === null) {
            return null;
        }

        return Branch::query()->whereKey($branchId)->value('company_id');
    }

    /**
     * Kurs yang sudah di-snapshot saat simpan dipakai ulang agar total base tidak bergeser saat
     * item disinkron ulang. Kosong/nol (dokumen lama) -> resolusi PSAK 10.
     *
     * Default kolom `exchange_rate` = 1 tidak boleh dianggap kurs eksplisit untuk dokumen valas:
     * tanpa kurs dari klien, valas wajib memakai kurs komersial PSAK 10.
     */
    private function fxExplicitRate(Model $document, ?string $currencyOverride = null): ?string
    {
        $rate = $document->getAttribute('exchange_rate');

        if ($rate === null || (float) $rate <= 0) {
            return null;
        }

        $currency = $this->fxCurrency($document, $currencyOverride);

        if ($currency !== 'IDR' && bccomp((string) $rate, '1', 6) === 0) {
            return null;
        }

        return (string) $rate;
    }

    /**
     * Mata uang dokumen: override (mis. credit note mewarisi invoice) > atribut `currency` > IDR.
     */
    private function fxCurrency(Model $document, ?string $currencyOverride = null): string
    {
        return strtoupper((string) ($currencyOverride ?? $document->getAttribute('currency') ?? 'IDR'));
    }

    /**
     * Nilai numerik float diformat dengan presisi tetap agar tidak melewati cast `(string)` float mentah.
     */
    private function fxNumeric(float|string $value): string
    {
        return is_float($value) ? number_format($value, 6, '.', '') : $value;
    }
}

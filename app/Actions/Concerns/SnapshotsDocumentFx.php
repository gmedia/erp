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
     * @return array{exchange_rate: string, base_subtotal: string, base_tax_amount: string, base_grand_total: string}
     */
    protected function fxSnapshot(
        Model $document,
        float|string $subtotal,
        float|string $taxAmount,
        float|string $grandTotal,
        string $dateAttribute = 'invoice_date',
    ): array {
        return app(DocumentFxSnapshotService::class)->invoiceTotals(
            (string) ($document->getAttribute('currency') ?? 'IDR'),
            $this->fxDocumentDate($document, $dateAttribute),
            $this->fxBranchId($document),
            $this->fxCompanyId($document),
            $this->fxExplicitRate($document),
            (string) $subtotal,
            (string) $taxAmount,
            (string) $grandTotal,
        );
    }

    /**
     * @return array{exchange_rate: string, base_amount: string}
     */
    protected function fxPaymentSnapshot(Model $document, float|string $amount, string $dateAttribute): array
    {
        return app(DocumentFxSnapshotService::class)->paymentTotals(
            (string) ($document->getAttribute('currency') ?? 'IDR'),
            $this->fxDocumentDate($document, $dateAttribute),
            $this->fxBranchId($document),
            $this->fxCompanyId($document),
            $this->fxExplicitRate($document),
            (string) $amount,
        );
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
    private function fxExplicitRate(Model $document): ?string
    {
        $rate = $document->getAttribute('exchange_rate');

        if ($rate === null || (float) $rate <= 0) {
            return null;
        }

        $currency = strtoupper((string) ($document->getAttribute('currency') ?? 'IDR'));

        if ($currency !== 'IDR' && bccomp((string) $rate, '1', 6) === 0) {
            return null;
        }

        return (string) $rate;
    }
}

<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\WithholdingTaxSlip;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Baris ekspor Bukti Potong PPh Unifikasi dalam negeri untuk templat resmi DJP BPPU (#1948).
 *
 * Satu baris per bukti potong. Data wajib yang kosong menghentikan ekspor dengan pesan yang menyebut
 * bukti potong atau cabangnya; NPWP, kode objek pajak, dan dokumen dasar tidak pernah ditebak.
 */
class CoretaxBppuDataset
{
    /** Akhiran NITKU kantor pusat: NPWP/NIK 16 digit + enam nol, seperti contoh resmi DJP. */
    private const HEAD_OFFICE_SUFFIX = '000000';

    /** Kode berawalan 21 (PPh 21) milik BP21/BPMP dan 27 (PPh 26) milik BPNR pada contoh resmi DJP. */
    private const BPPU_TAX_OBJECT_CODE = '/\A(?!21|27)\d{2}-\d{3}-\d{2}\z/';

    private const MAX_NUMBERS_IN_MESSAGE = 5;

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records  bukti potong (WithholdingTaxSlip)
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(Collection $records): Collection
    {
        /** @var EloquentCollection<int, WithholdingTaxSlip> $slips */
        $slips = EloquentCollection::make($records->all());
        $slips->loadMissing(['branch', 'taxRule', 'supplierBill', 'apPaymentAllocations.supplierBill']);

        $this->assertComplete($slips);

        return $slips->toBase()->map(fn (WithholdingTaxSlip $slip): array => $this->row($slip))->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(WithholdingTaxSlip $slip): array
    {
        $recipientTin = $this->recipientTin($slip);
        $document = $this->document($slip);
        $taxBase = bcmul((string) $slip->dpp_amount, (string) $slip->tax_exchange_rate, 8);

        return [
            'tax_period_month' => $slip->tax_period_month,
            'tax_period_year' => $slip->tax_period_year,
            'counterpart_tin' => $recipientTin,
            'counterpart_idtku' => $slip->counterparty_nitku_22 ?: $recipientTin . self::HEAD_OFFICE_SUFFIX,
            'tax_object_code' => $this->taxObjectCode($slip),
            'tax_base' => $this->withoutTrailingZeros(BcMath::round($taxBase, 2)),
            'rate' => $this->withoutTrailingZeros((string) $slip->rate_percent_snapshot),
            'document_number' => $document['number'] ?? null,
            'document_date' => $document['date'] ?? null,
            'withholder_idtku' => $slip->branch?->nitku_22 ?: $slip->branch?->npwp_16 . self::HEAD_OFFICE_SUFFIX,
            'withholding_date' => $slip->slip_date,
        ];
    }

    /**
     * @param  EloquentCollection<int, WithholdingTaxSlip>  $slips
     *
     * @throws ApiErrorException 422 bila data wajib templat DJP belum lengkap
     */
    private function assertComplete(EloquentCollection $slips): void
    {
        $withoutBranchNpwp = $slips->first(fn (WithholdingTaxSlip $slip): bool => blank($slip->branch?->npwp_16));

        if ($withoutBranchNpwp !== null) {
            throw $this->incomplete('coretax_export.bppu_branch_npwp_missing', ['branch' => $withoutBranchNpwp->branch?->name]);
        }

        $checks = [
            'coretax_export.bppu_recipient_identity_missing' => fn (WithholdingTaxSlip $slip): bool => $this->recipientTin($slip) === '',
            'coretax_export.bppu_tax_object_code_missing' => fn (WithholdingTaxSlip $slip): bool => $this->taxObjectCode($slip) === '',
            'coretax_export.bppu_tax_object_code_invalid' => fn (WithholdingTaxSlip $slip): bool => preg_match(self::BPPU_TAX_OBJECT_CODE, $this->taxObjectCode($slip)) !== 1,
            'coretax_export.bppu_document_missing' => fn (WithholdingTaxSlip $slip): bool => $this->document($slip) === null,
            'coretax_export.bppu_date_before_period' => fn (WithholdingTaxSlip $slip): bool => $this->isDatedBeforePeriod($slip),
        ];

        foreach ($checks as $message => $isIncomplete) {
            $numbers = $slips->toBase()->filter($isIncomplete)->pluck('slip_number');

            if ($numbers->isNotEmpty()) {
                throw $this->incomplete($message, [
                    'numbers' => $numbers->take(self::MAX_NUMBERS_IN_MESSAGE)->implode(', '),
                    'count' => $numbers->count(),
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function incomplete(string $translationKey, array $replace): ApiErrorException
    {
        return ApiErrorException::translated(422, 'coretax_export.bppu_incomplete', $translationKey, $replace);
    }

    /**
     * DJP menerima NPWP 16 digit atau NIK pada elemen yang sama.
     */
    private function recipientTin(WithholdingTaxSlip $slip): string
    {
        return (string) ($slip->counterparty_npwp_16 ?: $slip->counterparty_nik);
    }

    private function taxObjectCode(WithholdingTaxSlip $slip): string
    {
        return trim((string) $slip->taxRule?->tax_object_code);
    }

    /**
     * Tagihan yang ditautkan ke bukti potong, atau tagihan yang dilunasi dengan bukti potong itu. Nomor
     * tagihan ERP dipakai hanya bila nomor faktur pemasok tidak dicatat.
     *
     * @return array{number: string, date: Carbon}|null
     */
    private function document(WithholdingTaxSlip $slip): ?array
    {
        $bill = $slip->supplierBill
            ?? $slip->apPaymentAllocations->firstWhere('ap_payment_id', $slip->ap_payment_id)?->supplierBill;

        if ($bill === null) {
            return null;
        }

        $supplierNumber = Str::squish((string) $bill->supplier_invoice_number);

        if ($supplierNumber !== '') {
            return ['number' => $supplierNumber, 'date' => $bill->supplier_invoice_date ?? $bill->bill_date];
        }

        $billNumber = Str::squish((string) $bill->bill_number);

        return $billNumber === '' ? null : ['number' => $billNumber, 'date' => $bill->bill_date];
    }

    /**
     * Coretax menolak tanggal pemotongan yang lebih awal dari masa pajaknya.
     */
    private function isDatedBeforePeriod(WithholdingTaxSlip $slip): bool
    {
        return $slip->slip_date->format('Y-m') < sprintf('%04d-%02d', $slip->tax_period_year, $slip->tax_period_month);
    }

    /**
     * Angka ditulis tanpa nol di belakang (mis. `100000000`, `0.5`) seperti contoh DJP.
     */
    private function withoutTrailingZeros(string $decimal): string
    {
        return rtrim(rtrim($decimal, '0'), '.');
    }
}

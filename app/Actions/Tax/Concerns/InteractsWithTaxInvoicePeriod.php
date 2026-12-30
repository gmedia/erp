<?php

namespace App\Actions\Tax\Concerns;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\Supplier;
use App\Models\TaxInvoice;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Helper bersama Faktur Pajak (T1A-PR4): penguncian periode, resolusi FiscalYear dari tax_date,
 * konversi Kurs Pajak KMK, dan snapshot identitas lawan transaksi.
 *
 * Dipakai oleh CreateTaxInvoiceAction, ReplaceTaxInvoiceAction, dan CreateNotaReturAction
 * agar logika ini tidak terduplikasi (SonarCloud duplication gate).
 */
trait InteractsWithTaxInvoicePeriod
{
    /**
     * Tolak 422 bila tax_date jatuh pada FiscalYear yang tidak open, atau periode monthly/annual
     * yang berstatus closed. FiscalYear dicek lebih dulu (selaras CreateJournalEntryAction).
     */
    protected function assertTaxDateOpen(Carbon $taxDate, ?int $branchId = null, ?int $companyId = null): void
    {
        $fiscalYear = $this->resolveFiscalYearFor($taxDate);

        if ($fiscalYear === null) {
            throw ValidationException::withMessages([
                'tax_date' => __('tax_invoices.fiscal_year_missing', ['date' => $taxDate->toDateString()]),
            ]);
        }

        if (! $fiscalYear->isOpen()) {
            throw ValidationException::withMessages([
                'tax_date' => __('tax_invoices.fiscal_year_closed', ['date' => $taxDate->toDateString()]),
            ]);
        }

        app(AssertPeriodOpenForPostingAction::class)->execute(
            $fiscalYear->id,
            $taxDate->toDateString(),
            $companyId ?? ($branchId !== null ? $this->companyIdForBranch($branchId) : null),
            $branchId,
        );
    }

    /**
     * Penguncian periode untuk dokumen yang sudah ada: tax_date DAN masa pajak eksplisit
     * (tax_period_year/month) harus sama-sama terbuka. Dengan begitu faktur bertanggal Maret
     * tetapi masa pajak April yang tertutup tetap ditolak.
     */
    protected function assertTaxInvoicePeriodOpen(TaxInvoice $taxInvoice): void
    {
        $this->assertTaxDateOpen($taxInvoice->tax_date, $taxInvoice->branch_id, $taxInvoice->company_id);

        $periodYear = (int) $taxInvoice->tax_period_year;
        $periodMonth = (int) $taxInvoice->tax_period_month;

        if ($periodYear === 0 || $periodMonth === 0) {
            return;
        }

        if ($periodYear !== (int) $taxInvoice->tax_date->year || $periodMonth !== (int) $taxInvoice->tax_date->month) {
            $this->assertTaxDateOpen(Carbon::create($periodYear, $periodMonth, 1), $taxInvoice->branch_id, $taxInvoice->company_id);
        }
    }

    /**
     * Masa pajak eksplisit dalam payload harus terbuka bila berbeda dengan bulan tanggal dokumen.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function assertPeriodOpenFor(array $payload, Carbon $taxDate, ?int $branchId = null, ?int $companyId = null): void
    {
        if (! isset($payload['tax_period_month'], $payload['tax_period_year'])) {
            return;
        }

        $this->assertExplicitPeriodOpen(
            $taxDate,
            (int) $payload['tax_period_year'],
            (int) $payload['tax_period_month'],
            $branchId,
            $companyId,
        );
    }

    /**
     * Masa pajak (tahun/bulan) yang sudah ditentukan harus terbuka bila berbeda dengan tanggal dokumen.
     */
    protected function assertExplicitPeriodOpen(Carbon $taxDate, int $periodYear, int $periodMonth, ?int $branchId = null, ?int $companyId = null): void
    {
        if ($periodYear === $taxDate->year && $periodMonth === $taxDate->month) {
            return;
        }

        $this->assertTaxDateOpen(Carbon::create($periodYear, $periodMonth, 1), $branchId, $companyId);
    }

    /**
     * Batas kumulatif Nota Retur (DPP, PPN, PPnBM) terhadap Faktur Pajak asal, memakai bcmath.
     * Nota Retur hanya untuk faktur keluaran dengan DPP > 0; `$excludeId` mengecualikan dokumen
     * yang sedang diedit agar tidak dihitung dua kali.
     */
    protected function assertNotaReturWithinOriginalCaps(
        TaxInvoice $original,
        string $dpp,
        string $ppn,
        string $ppnbm,
        ?int $excludeId = null,
    ): void {
        $returned = $this->activeNotaReturTotals($original, $excludeId);

        $dppTotal = bcadd($returned['dpp'], $dpp, 2);
        $ppnTotal = bcadd($returned['ppn'], $ppn, 2);
        $ppnbmTotal = bcadd($returned['ppnbm'], $ppnbm, 2);

        if (bccomp($dppTotal, (string) $original->dpp_idr, 2) > 0
            || bccomp($ppnTotal, (string) $original->ppn_idr, 2) > 0
            || bccomp($ppnbmTotal, (string) $original->ppnbm_idr, 2) > 0) {
            throw ValidationException::withMessages([
                'dpp_idr' => __('tax_invoices.nota_retur_exceeds_original'),
            ]);
        }
    }

    /**
     * Jumlah DPP, PPN, dan PPnBM seluruh Nota Retur aktif (tidak dibatalkan) atas satu Faktur Pajak asal.
     *
     * @return array{dpp: string, ppn: string, ppnbm: string}
     */
    protected function activeNotaReturTotals(TaxInvoice $original, ?int $excludeId = null): array
    {
        $activeReturns = TaxInvoice::query()
            ->where('replaced_tax_invoice_id', $original->getKey())
            ->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)
            ->where('status', '!=', TaxInvoice::STATUS_CANCELLED)
            ->when($excludeId !== null, fn ($query) => $query->whereKeyNot($excludeId));

        return [
            'dpp' => $this->sumOfColumn(clone $activeReturns, 'dpp_idr'),
            'ppn' => $this->sumOfColumn(clone $activeReturns, 'ppn_idr'),
            'ppnbm' => $this->sumOfColumn(clone $activeReturns, 'ppnbm_idr'),
        ];
    }

    /**
     * Atribut turunan dokumen pengganti/nota retur: identitas lawan, mata uang & kurs asal, serta
     * nilai baru dari payload. Dipakai bersama agar pembuatan dokumen tidak diduplikasi.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function derivedAttributesFromOriginal(TaxInvoice $locked, Carbon $taxDate, array $payload): array
    {
        return [
            'branch_id' => $locked->branch_id,
            'company_id' => $locked->company_id,
            'direction' => $locked->direction,
            'source_type' => $locked->source_type,
            'source_id' => $locked->source_id,
            'replaced_tax_invoice_id' => $locked->getKey(),
            'transaction_code' => $payload['transaction_code'] ?? $locked->transaction_code,
            'tax_date' => $taxDate->toDateString(),
            ...$this->taxPeriodFor($taxDate, $payload),
            'counterparty_name' => $locked->counterparty_name,
            'counterparty_npwp_16' => $locked->counterparty_npwp_16,
            'counterparty_nik' => $locked->counterparty_nik,
            'counterparty_nitku_22' => $locked->counterparty_nitku_22,
            'counterparty_address' => $locked->counterparty_address,
            'currency' => $locked->currency,
            'tax_exchange_rate' => (string) ($payload['tax_exchange_rate'] ?? $locked->tax_exchange_rate),
            'dpp_idr' => $payload['dpp_idr'],
            'ppn_idr' => $payload['ppn_idr'],
            'ppnbm_idr' => $payload['ppnbm_idr'] ?? 0,
            'status' => TaxInvoice::STATUS_DRAFT,
            'created_by' => $payload['created_by'] ?? null,
        ];
    }

    /**
     * FiscalYear yang rentang start_date..end_date-nya memuat tanggal pajak.
     */
    protected function resolveFiscalYearFor(Carbon $taxDate): ?FiscalYear
    {
        return FiscalYear::query()
            ->whereDate('start_date', '<=', $taxDate->toDateString())
            ->whereDate('end_date', '>=', $taxDate->toDateString())
            ->first();
    }

    /**
     * Kurs Pajak KMK dikonversi ke IDR: perkalian bcmath skala 8 (tanpa float), lalu pembulatan
     * half-up ke 2 desimal dengan aritmetika string. Kurs komersial PSAK 10 tidak dipakai di sini.
     */
    protected function toIdr(float|int|string $amount, float|int|string $taxExchangeRate): string
    {
        $product = bcmul($this->plainDecimal($amount), $this->plainDecimal($taxExchangeRate), 8);

        return $this->roundHalfUpDecimal($product);
    }

    /**
     * Ubah angka (termasuk notasi ilmiah seperti 1.0E-5) menjadi string desimal biasa yang aman
     * untuk bcmath. Tidak pernah menghasilkan notasi eksponensial.
     */
    protected function plainDecimal(float|int|string $value): string
    {
        $text = is_string($value) ? trim($value) : $this->formatFloatPlain((float) $value);

        if (! preg_match('/[eE]/', $text)) {
            return $text === '' ? '0' : $text;
        }

        [$mantissa, $exponent] = preg_split('/[eE]/', $text);
        $exponent = (int) $exponent;
        $negative = str_starts_with($mantissa, '-');
        $mantissa = ltrim($mantissa, '+-');
        [$intPart, $fracPart] = array_pad(explode('.', $mantissa, 2), 2, '');
        $digits = $intPart . $fracPart;
        $pointAt = strlen($intPart) + $exponent;

        if ($pointAt <= 0) {
            $plain = '0.' . str_repeat('0', -$pointAt) . $digits;
        } elseif ($pointAt >= strlen($digits)) {
            $plain = $digits . str_repeat('0', $pointAt - strlen($digits));
        } else {
            $plain = substr($digits, 0, $pointAt) . '.' . substr($digits, $pointAt);
        }

        return ($negative ? '-' : '') . ($plain === '' ? '0' : $plain);
    }

    /**
     * Pembulatan half-up (away from zero pada .5) ke 2 desimal, seluruhnya dengan string bcmath.
     */
    protected function roundHalfUpDecimal(string $value): string
    {
        $negative = str_starts_with($value, '-');
        $magnitude = bcadd(ltrim($value, '-'), '0.005', 3);
        $rounded = bcadd($magnitude, '0', 2);

        if ($negative && bccomp($rounded, '0', 2) !== 0) {
            return '-' . $rounded;
        }

        return $rounded;
    }

    /**
     * Snapshot identitas lawan transaksi dari Customer atau Supplier.
     *
     * @return array{counterparty_name: string, counterparty_npwp_16: ?string, counterparty_nik: ?string, counterparty_nitku_22: ?string, counterparty_address: ?string}
     */
    protected function counterpartySnapshot(Customer|Supplier $party): array
    {
        return [
            'counterparty_name' => (string) $party->name,
            'counterparty_npwp_16' => $party->npwp_16,
            'counterparty_nik' => $party->nik,
            'counterparty_nitku_22' => $party->nitku_22,
            'counterparty_address' => $party->tax_address ?? $party->address,
        ];
    }

    /**
     * Nomor periode pajak (bulan & tahun) dari payload bila dikirim, selain itu diturunkan dari tax_date.
     *
     * @param  array<string, mixed>  $payload
     * @return array{tax_period_month: int, tax_period_year: int}
     */
    protected function taxPeriodFor(Carbon $taxDate, array $payload = []): array
    {
        return [
            'tax_period_month' => (int) ($payload['tax_period_month'] ?? $taxDate->month),
            'tax_period_year' => (int) ($payload['tax_period_year'] ?? $taxDate->year),
        ];
    }

    /**
     * company_id FK-safe: cabang bila ada dan terisi, selain itu perusahaan aktif request / default
     * (`is_default` lalu id terkecil).
     * Tidak menebak id 1 bila `companies.id = 1` tidak ada; null bila tidak ada perusahaan sama sekali.
     */
    protected function companyIdForBranch(int $branchId): ?int
    {
        $companyId = Branch::query()->whereKey($branchId)->value('company_id')
            ?? app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();

        return $companyId !== null ? (int) $companyId : null;
    }

    /**
     * Kurs Pajak KMK bersama: nilai eksplisit divalidasi lewat DocumentFxCalculator; IDR = 1;
     * mata uang asing dari kurs tax_kmk pada tanggal dokumen (tanpa fallback ke PSAK 10).
     */
    protected function resolveKmkExchangeRate(
        ResolveExchangeRateAction $resolver,
        mixed $explicitRate,
        string $currency,
        Carbon $date,
        int $branchId,
    ): string {
        if ($explicitRate !== null && trim((string) $explicitRate) !== '') {
            return DocumentFxCalculator::validatedRateOrFail((string) $explicitRate, $currency, $date->toDateString());
        }

        if ($currency === Currency::BASE_IDR) {
            return '1.000000';
        }

        return $resolver->execute(
            $currency,
            Currency::BASE_IDR,
            ExchangeRate::TYPE_TAX_KMK,
            $date,
            $branchId,
            $this->companyIdForBranch($branchId),
        );
    }

    /**
     * Status yang boleh dijadikan dasar Faktur Pengganti atau Nota Retur.
     */
    protected function assertOriginalReplaceable(TaxInvoice $original): void
    {
        if ($original->document_kind === TaxInvoice::KIND_NOTA_RETUR) {
            throw ValidationException::withMessages([
                'tax_invoice' => __('tax_invoices.original_is_nota_retur'),
            ]);
        }

        if (in_array($original->status, [TaxInvoice::STATUS_REPLACED, TaxInvoice::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages([
                'tax_invoice' => __('tax_invoices.original_not_replaceable', ['status' => $original->status]),
            ]);
        }
    }

    /**
     * Jumlah kolom desimal sebagai string (tanpa float), 0 bila tidak ada baris.
     *
     * @param  Builder<TaxInvoice>  $query
     */
    private function sumOfColumn($query, string $column): string
    {
        return (string) $query->sum($column);
    }

    /**
     * Float ke string desimal tanpa eksponen, dengan presisi cukup untuk nilai rupiah & kurs.
     */
    private function formatFloatPlain(float $value): string
    {
        return rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.') ?: '0';
    }
}

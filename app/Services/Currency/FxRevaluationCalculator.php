<?php

namespace App\Services\Currency;

use App\Exceptions\ApiErrorException;
use App\Models\CustomerInvoice;
use App\Models\FxRevaluationLine;
use App\Models\SupplierBill;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Kalkulasi selisih kurs belum terealisasi periode-akhir (T2A-PR5, #1031). Stateless dan Octane-safe.
 *
 * - Hanya item moneter valas terbuka (currency != IDR, amount_due > 0) dengan tanggal dokumen <= tanggal revaluasi.
 * - Kurs penutup memakai kurs komersial PSAK 10 (tidak pernah tax_kmk); kurs belum ada -> 422 fx.rate_not_found.
 * - Seluruh aritmetika BCMath. Baris dengan selisih nol tidak dihasilkan.
 * - Total dijaga di bawah batas decimal(18,2) agar tidak pernah SQLSTATE 22003.
 */
class FxRevaluationCalculator
{
    /** Batas kolom base decimal(18,2) (historical_base_amount / revalued_base_amount). */
    public const MAX_BASE_MONEY = '9999999999999999.99';

    /** Batas kolom journal_entry_lines.debit/credit decimal(15,2). Selisih & total jurnal wajib di bawah ini. */
    public const MAX_JOURNAL_MONEY = '9999999999999.99';

    private const SCALE = 2;

    private const RATE_SCALE = 6;

    /** @var list<string> */
    private const INVOICE_STATUSES = ['sent', 'partially_paid', 'overdue'];

    /** @var list<string> */
    private const BILL_STATUSES = ['confirmed', 'partially_paid', 'overdue'];

    public function __construct(
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * @return array{
     *     lines: list<array<string, mixed>>,
     *     total_unrealized_gain: string,
     *     total_unrealized_loss: string,
     *     net_unrealized_fx: string,
     * }
     */
    public function calculate(Carbon|string $revaluationDate, ?int $branchId, ?int $companyId): array
    {
        $date = $revaluationDate instanceof Carbon
            ? $revaluationDate->toDateString()
            : (string) $revaluationDate;

        $lines = [];
        $closingRates = [];
        $gain = '0.00';
        $loss = '0.00';

        $documents = [
            [$this->openArInvoices($date, $branchId, $companyId), FxRevaluationLine::SOURCE_AR_INVOICE],
            [$this->openApBills($date, $branchId, $companyId), FxRevaluationLine::SOURCE_AP_BILL],
        ];

        foreach ($documents as [$items, $sourceType]) {
            foreach ($items as $document) {
                $line = $this->buildLine($document, $sourceType, $date, $branchId, $companyId, $closingRates);

                if ($line === null) {
                    continue;
                }

                $lines[] = $line;
                [$gain, $loss] = $this->accumulate($line['unrealized_fx_gain_loss'], $gain, $loss);
            }
        }

        return [
            'lines' => $lines,
            'total_unrealized_gain' => $gain,
            'total_unrealized_loss' => $loss,
            'net_unrealized_fx' => bcsub($gain, $loss, self::SCALE),
        ];
    }

    /**
     * @param  array<string, string>  $closingRates  cache kurs penutup per mata uang (satu lookup per mata uang)
     * @return array<string, mixed>|null
     */
    private function buildLine(
        CustomerInvoice|SupplierBill $document,
        string $sourceType,
        string $date,
        ?int $branchId,
        ?int $companyId,
        array &$closingRates,
    ): ?array {
        $currency = strtoupper((string) $document->currency);
        $openForeign = bcadd((string) $document->amount_due, '0', self::SCALE);
        $historicalRate = bcadd((string) $document->exchange_rate, '0', self::RATE_SCALE);

        if (bccomp($openForeign, '0', self::SCALE) <= 0) {
            return null;
        }

        if (! array_key_exists($currency, $closingRates)) {
            $closingRates[$currency] = $this->fx->resolveCommercialRate(
                $currency,
                $date,
                $branchId,
                $companyId,
            );
        }

        $closingRate = $closingRates[$currency];
        $historicalBase = $this->fx->toBaseAmount($openForeign, $historicalRate);
        $revaluedBase = $this->fx->toBaseAmount($openForeign, $closingRate);

        // Kolom base decimal(18,2): cek sebelum selisih dihitung agar tidak pernah SQLSTATE 22003.
        $this->assertWithin($historicalBase, self::MAX_BASE_MONEY);
        $this->assertWithin($revaluedBase, self::MAX_BASE_MONEY);

        $unrealized = $sourceType === FxRevaluationLine::SOURCE_AR_INVOICE
            ? bcsub($revaluedBase, $historicalBase, self::SCALE)
            : bcsub($historicalBase, $revaluedBase, self::SCALE);

        if (bccomp($unrealized, '0.00', self::SCALE) === 0) {
            return null;
        }

        $this->assertWithin($unrealized, self::MAX_JOURNAL_MONEY);

        return [
            'branch_id' => $document->branch_id,
            'source_type' => $sourceType,
            'source_id' => $document->id,
            'document_number' => $sourceType === FxRevaluationLine::SOURCE_AR_INVOICE
                ? (string) $document->invoice_number
                : (string) $document->bill_number,
            'partner_name' => $this->partnerName($document),
            'currency' => $currency,
            'open_foreign_amount' => $openForeign,
            'historical_rate' => $historicalRate,
            'closing_rate' => $closingRate,
            'historical_base_amount' => $historicalBase,
            'revalued_base_amount' => $revaluedBase,
            'unrealized_fx_gain_loss' => $unrealized,
        ];
    }

    private function partnerName(CustomerInvoice|SupplierBill $document): string
    {
        return $document instanceof CustomerInvoice
            ? $document->customer->name
            : $document->supplier->name;
    }

    /**
     * @return array{0: string, 1: string} [gain, loss] (keduanya non-negatif)
     */
    private function accumulate(string $unrealized, string $gain, string $loss): array
    {
        if (bccomp($unrealized, '0.00', self::SCALE) > 0) {
            $gain = bcadd($gain, $unrealized, self::SCALE);
        } else {
            $loss = bcadd($loss, ltrim($unrealized, '-'), self::SCALE);
        }

        // Total gain, loss, dan jumlah keduanya (dipakai sebagai total debit/kredit jurnal) dijaga
        // terhadap decimal(15,2) agar PostFxRevaluationAction tidak pernah overflow di kolom jurnal.
        $this->assertWithin($gain, self::MAX_JOURNAL_MONEY);
        $this->assertWithin($loss, self::MAX_JOURNAL_MONEY);
        $this->assertWithin(bcadd($gain, $loss, self::SCALE), self::MAX_JOURNAL_MONEY);

        return [$gain, $loss];
    }

    /**
     * @throws ApiErrorException 422 fx.revaluation_amount_overflow bila |$amount| melewati $max
     */
    private function assertWithin(string $amount, string $max): void
    {
        if (bccomp(ltrim($amount, '-'), $max, self::SCALE) > 0) {
            throw ApiErrorException::translated(422, 'fx.revaluation_amount_overflow', 'fx.revaluation_amount_overflow');
        }
    }

    /**
     * @return iterable<CustomerInvoice>
     */
    private function openArInvoices(string $date, ?int $branchId, ?int $companyId): iterable
    {
        return $this->openItems(
            CustomerInvoice::query()->with('customer:id,name')->tap(fn (Builder $scope) => CompanyQueryScope::apply($scope, $companyId)),
            self::INVOICE_STATUSES,
            'invoice_date',
            $date,
            $branchId,
        );
    }

    /**
     * @return iterable<SupplierBill>
     */
    private function openApBills(string $date, ?int $branchId, ?int $companyId): iterable
    {
        return $this->openItems(
            SupplierBill::query()->with('supplier:id,name')->tap(fn (Builder $scope) => CompanyQueryScope::apply($scope, $companyId)),
            self::BILL_STATUSES,
            'bill_date',
            $date,
            $branchId,
        );
    }

    /**
     * Item valas terbuka (query sudah dibatasi perusahaan aktif oleh pemanggil: run global tidak boleh lintas perusahaan, #1181), dibaca per chunk berurutan id (lazyById) agar memori rendah dan urutan stabil.
     *
     * @param  Builder<CustomerInvoice>|Builder<SupplierBill>  $query
     * @param  list<string>  $statuses
     * @return iterable<CustomerInvoice|SupplierBill>
     */
    private function openItems(
        Builder $query,
        array $statuses,
        string $dateColumn,
        string $date,
        ?int $branchId,
    ): iterable {
        return $query
            ->whereIn('status', $statuses)
            ->where('currency', '!=', 'IDR')
            ->where('amount_due', '>', 0)
            ->where($dateColumn, '<=', $date)
            ->when($branchId !== null, fn ($q) => $q->where('branch_id', $branchId))
            ->lazyById(200);
    }
}

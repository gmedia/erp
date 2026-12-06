<?php

namespace App\Actions\Wms;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Buat landed cost `draft` beserta baris biaya (T2B-PR7, #1015).
 *
 * Nomor `LC-YYYY-000001` diterbitkan on-demand (GenerateDefaultDocumentNumberAction) dengan sinkronisasi
 * counter agar tidak bentrok dengan nomor yang sudah ada. `company_id` diturunkan dari cabang
 * (FK-safe, tidak hardcode). Nilai base dihitung BCMath scale 2.
 */
class CreateLandedCostAction
{
    private const SCALE = 2;

    private const RATE_SCALE = 6;

    /** Batas aman `decimal(15,2)` downstream (stock_movements.unit_cost, journal lines). */
    private const MAX_DECIMAL_TOTAL = '999999999999.99';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly ResolveExchangeRateAction $exchangeRates,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(array $validated): LandedCost
    {
        return TransactionRetrier::run(function () use ($validated): LandedCost {
            $branch = Branch::query()->whereKey((int) $validated['branch_id'])->firstOrFail();
            $costDate = Carbon::parse((string) $validated['cost_date']);
            $currency = strtoupper((string) ($validated['currency'] ?? Currency::BASE_IDR));
            $rate = $this->resolveRate($validated, $currency, $costDate, $branch);
            $lines = $this->normalizeLines($validated['lines'] ?? [], $rate);

            $landedCost = LandedCost::query()->create([
                'landed_cost_number' => $this->numbers->execute(
                    documentType: 'landed_cost',
                    prefix: 'LC',
                    branchId: (int) $branch->id,
                    date: $costDate,
                    companyId: $branch->company_id,
                    existingModel: LandedCost::class,
                    numberColumn: 'landed_cost_number',
                ),
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'goods_receipt_id' => (int) $validated['goods_receipt_id'],
                'cost_date' => $costDate->toDateString(),
                'allocation_method' => (string) $validated['allocation_method'],
                'currency' => $currency,
                'exchange_rate' => $rate,
                'total_cost' => $this->sum($lines, 'amount'),
                'base_total_cost' => $this->sum($lines, 'base_amount'),
                'status' => LandedCost::STATUS_DRAFT,
                'notes' => $validated['notes'] ?? null,
                'created_by' => Auth::id(),
            ]);

            foreach ($lines as $line) {
                LandedCostLine::query()->create($line + ['landed_cost_id' => $landedCost->id]);
            }

            return $landedCost->load(LandedCost::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * Hitung `base_amount` per baris (amount x kurs, dibulatkan setengah ke atas ke scale 2).
     *
     * @param  array<int, array<string, mixed>>  $rawLines
     * @return list<array<string, mixed>>
     */
    public function normalizeLines(array $rawLines, string $rate): array
    {
        $normalized = [];
        $amountTotal = '0';
        $baseTotal = '0';

        foreach ($rawLines as $line) {
            $amount = bcadd((string) $line['amount'], '0', self::SCALE);
            $baseAmount = $this->roundHalfUp(bcmul($amount, $rate, self::RATE_SCALE));

            $amountTotal = bcadd($amountTotal, $amount, self::SCALE);
            $baseTotal = bcadd($baseTotal, $baseAmount, self::SCALE);

            $normalized[] = [
                'cost_type' => (string) $line['cost_type'],
                'description' => (string) $line['description'],
                'supplier_id' => isset($line['supplier_id']) ? (int) $line['supplier_id'] : null,
                'supplier_bill_id' => isset($line['supplier_bill_id']) ? (int) $line['supplier_bill_id'] : null,
                'credit_account_id' => (int) $line['credit_account_id'],
                'amount' => $amount,
                'base_amount' => $baseAmount,
            ];
        }

        // Defense-in-depth: kurs auto-resolved (ResolveExchangeRateAction) hanya diketahui di sini.
        if (bccomp($amountTotal, self::MAX_DECIMAL_TOTAL, self::SCALE) > 0
            || bccomp($baseTotal, self::MAX_DECIMAL_TOTAL, self::SCALE) > 0) {
            throw ValidationException::withMessages([
                'lines' => [__('wms.landed_cost_total_exceeds_limit')],
            ])->status(422);
        }

        return $normalized;
    }

    /**
     * Kurs yang dipakai: IDR selalu 1; mata uang asing memakai kurs yang dikirim, atau kurs komersial
     * PSAK 10 pada tanggal biaya bila tidak dikirim (ResolveExchangeRateAction, fail-closed).
     *
     * @param  array<string, mixed>  $validated
     */
    private function resolveRate(array $validated, string $currency, Carbon $costDate, Branch $branch): string
    {
        if ($currency === Currency::BASE_IDR) {
            return '1.000000';
        }

        if (isset($validated['exchange_rate'])) {
            return bcadd((string) $validated['exchange_rate'], '0', self::RATE_SCALE);
        }

        return $this->exchangeRates->execute(
            fromCurrency: $currency,
            toCurrency: Currency::BASE_IDR,
            date: $costDate,
            branchId: (int) $branch->id,
            companyId: $branch->company_id,
        );
    }

    /**
     * Pembulatan setengah ke atas ke scale 2 pada string BCMath (nilai non-negatif).
     */
    private function roundHalfUp(string $value): string
    {
        return bcadd($value, '0.005', self::SCALE);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function sum(array $lines, string $key): string
    {
        $total = '0';

        foreach ($lines as $line) {
            $total = bcadd($total, (string) $line[$key], self::SCALE);
        }

        return $total;
    }
}

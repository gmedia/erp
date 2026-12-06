<?php

namespace App\Actions\Wms;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\LandedCost;
use App\Models\LandedCostLine;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Ubah landed cost `draft` beserta baris biaya (T2B-PR7, #1015). Hanya draft yang boleh diubah.
 *
 * Baris biaya diganti seluruhnya (sinkron dengan payload). Kurs & nilai base dihitung ulang.
 */
class UpdateLandedCostAction
{
    public function __construct(
        private readonly CreateLandedCostAction $calculator,
        private readonly ResolveExchangeRateAction $exchangeRates,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(LandedCost $landedCost, array $validated): LandedCost
    {
        // Defense-in-depth: field identitas tidak pernah diubah walau lolos validasi.
        unset($validated['landed_cost_number'], $validated['branch_id'], $validated['goods_receipt_id'], $validated['status']);

        return TransactionRetrier::run(function () use ($landedCost, $validated): LandedCost {
            /** @var LandedCost $locked */
            $locked = LandedCost::query()->whereKey($landedCost->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== LandedCost::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'wms.landed_cost_not_draft', 'wms.landed_cost_not_draft');
            }

            $branch = Branch::query()->whereKey($locked->branch_id)->firstOrFail();
            $costDate = Carbon::parse((string) ($validated['cost_date'] ?? $locked->cost_date));
            $currency = strtoupper((string) ($validated['currency'] ?? $locked->currency ?? Currency::BASE_IDR));
            $rate = $this->resolveRate($validated, $currency, $costDate, $branch, $locked);

            $lines = array_key_exists('lines', $validated)
                ? $this->calculator->normalizeLines($validated['lines'], $rate)
                : $this->existingLines($locked, $rate);

            $locked->lines()->delete();

            foreach ($lines as $line) {
                LandedCostLine::query()->create($line + ['landed_cost_id' => $locked->id]);
            }

            $locked->forceFill([
                'cost_date' => $costDate->toDateString(),
                'allocation_method' => (string) ($validated['allocation_method'] ?? $locked->allocation_method),
                'currency' => $currency,
                'exchange_rate' => $rate,
                'total_cost' => $this->sum($lines, 'amount'),
                'base_total_cost' => $this->sum($lines, 'base_amount'),
                'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $locked->notes,
            ])->save();

            return $locked->refresh()->load(LandedCost::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * Kurs: IDR = 1; asing = kurs yang dikirim, atau kurs sebelumnya bila tidak dikirim dan mata uang sama.
     *
     * @param  array<string, mixed>  $validated
     */
    private function resolveRate(array $validated, string $currency, Carbon $costDate, Branch $branch, LandedCost $locked): string
    {
        if ($currency === Currency::BASE_IDR) {
            return '1.000000';
        }

        if (isset($validated['exchange_rate'])) {
            return bcadd((string) $validated['exchange_rate'], '0', 6);
        }

        if ($currency === $locked->currency) {
            return bcadd((string) $locked->exchange_rate, '0', 6);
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
     * Baris lama dihitung ulang dengan kurs baru (dipakai bila payload tidak mengirim `lines`).
     *
     * @return list<array<string, mixed>>
     */
    private function existingLines(LandedCost $locked, string $rate): array
    {
        $raw = $locked->lines->map(fn (LandedCostLine $line): array => [
            'cost_type' => $line->cost_type,
            'description' => $line->description,
            'supplier_id' => $line->supplier_id,
            'supplier_bill_id' => $line->supplier_bill_id,
            'credit_account_id' => $line->credit_account_id,
            'amount' => (string) $line->amount,
        ])->all();

        return $this->calculator->normalizeLines($raw, $rate);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function sum(array $lines, string $key): string
    {
        $total = '0';

        foreach ($lines as $line) {
            $total = bcadd($total, (string) $line[$key], 2);
        }

        return $total;
    }
}

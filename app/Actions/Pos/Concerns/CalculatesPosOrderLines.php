<?php

namespace App\Actions\Pos\Concerns;

use App\Models\Product;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Perhitungan baris pesanan POS native (T6C-POS-PR7, #1256) dengan BCMath murni — tanpa cast float.
 *
 * Konvensi diskon: diskon baris + diskon nota dialokasikan proporsional ke basis tiap baris sebelum
 * pajak dihitung, lalu dicatat sebagai baris debit akun diskon penjualan (41900) pada jurnal. Karena
 * itu pendapatan penjualan pada jurnal adalah `subtotal` (bruto sebelum diskon) dikurangi pajak yang
 * sudah melekat pada harga inklusif (lihat PostPosOrderJournalAction). DPP (`dpp_amount`) tetap basis
 * pajak setelah diskon, sesuai semantik kolom `pos_order_items.dpp_amount`.
 *
 * Tarif & pengali DPP berasal dari `tax_rules` efektif (TaxRuleLookupService). Produk ERP belum
 * menyimpan `tax_group_id`, sehingga grup PPN ditentukan dari grup PPN aktif perusahaan yang memiliki
 * aturan `ppn_output` efektif; tanpa grup/aturan, baris tidak dikenai pajak (bukan konstanta kode).
 */
trait CalculatesPosOrderLines
{
    /** Batas aman desimal: menolak notasi ilmiah (`1e5`) dan overflow kolom DECIMAL. */
    private const POS_DECIMAL_PATTERN = '/\A\d{1,13}(\.\d{1,4})?\z/';

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{
     *     lines: list<array<string, mixed>>,
     *     subtotal: string,
     *     discount_amount: string,
     *     dpp_amount: string,
     *     tax_amount: string,
     *     rounding_amount: string,
     *     grand_total: string
     * }
     */
    private function calculatePosOrderLines(
        array $rows,
        mixed $orderDiscountInput,
        Carbon $date,
        int $companyId,
        int $roundingStep,
    ): array {
        $productIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) $row['product_id'],
            $rows,
        )));

        $products = Product::query()
            ->whereIn('id', $productIds)
            ->visibleToCompany($companyId)
            ->get()
            ->keyBy('id');

        $rule = $this->resolvePosTaxRule($companyId, $date);

        $prepared = [];
        $subtotal = '0.00';
        $lineDiscountTotal = '0.00';
        $allocatable = '0.00';

        foreach ($rows as $index => $row) {
            $product = $products->get((int) $row['product_id']);

            if ($product === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => __('pos.product_not_found'),
                ]);
            }

            if ((string) $product->status !== 'active') {
                throw ValidationException::withMessages([
                    "items.{$index}.product_id" => __('pos.product_unavailable'),
                ]);
            }

            $quantity = $this->posDecimal($row['quantity'] ?? null, "items.{$index}.quantity");

            if (bccomp($quantity, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => __('pos.quantity_must_be_positive'),
                ]);
            }

            // Anti-IDOR/anti-500: satuan eksplisit wajib sama dengan satuan produk (FK aman, 422 bersih).
            $unitId = isset($row['unit_id']) && $row['unit_id'] !== ''
                ? (int) $row['unit_id']
                : (int) $product->unit_id;

            if ($unitId !== (int) $product->unit_id) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_id" => __('pos.unit_mismatch'),
                ]);
            }

            $sellingPrice = (string) ($product->selling_price ?? '');
            $unitPrice = isset($row['unit_price']) && $row['unit_price'] !== ''
                ? $this->posDecimal($row['unit_price'], "items.{$index}.unit_price")
                : BcMath::round($sellingPrice === '' ? '0' : $sellingPrice, 2);

            $lineDiscount = $this->posDecimal($row['discount_amount'] ?? '0', "items.{$index}.discount_amount");
            $gross = bcmul($quantity, $unitPrice, 2);

            if (bccomp($lineDiscount, $gross, 2) > 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.discount_amount" => __('pos.discount_exceeds_amount'),
                ]);
            }

            $base = bcsub($gross, $lineDiscount, 2);

            $prepared[] = [
                'product' => $product,
                'product_id' => (int) $product->id,
                'unit_id' => $unitId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount_amount' => $lineDiscount,
                'base' => $base,
                'scanned_serial_numbers' => $this->posSerialNumbers($row['scanned_serial_numbers'] ?? null, $index),
            ];

            $subtotal = bcadd($subtotal, $gross, 2);
            $lineDiscountTotal = bcadd($lineDiscountTotal, $lineDiscount, 2);
            $allocatable = bcadd($allocatable, $base, 2);
        }

        $orderDiscount = $this->posDecimal($orderDiscountInput ?? '0', 'discount_amount');

        if (bccomp($orderDiscount, '0', 2) < 0 || bccomp($orderDiscount, $allocatable, 2) > 0) {
            throw ValidationException::withMessages([
                'discount_amount' => __('pos.discount_exceeds_amount'),
            ]);
        }

        $orderShares = $this->allocateProportionally($orderDiscount, $prepared, $allocatable);

        $lines = [];
        $dppTotal = '0.00';
        $taxTotal = '0.00';
        $grandRaw = '0.00';

        foreach ($prepared as $index => $line) {
            $baseAfterOrderDiscount = bcsub($line['base'], $orderShares[$index], 2);

            [$dpp, $tax, $lineTotal] = $this->lineTaxAmounts($baseAfterOrderDiscount, $rule);

            $lines[] = [
                'product_id' => $line['product_id'],
                'unit_id' => $line['unit_id'],
                'quantity' => $line['quantity'],
                'allocated_quantity' => '0.00',
                'shortage_quantity' => '0.00',
                'unit_price' => $line['unit_price'],
                'discount_amount' => $line['discount_amount'],
                'tax_rule_id' => $rule?->id,
                'dpp_multiplier_snapshot' => $rule !== null ? (string) $rule->dpp_multiplier : null,
                'dpp_amount' => $dpp,
                'tax_amount' => $tax,
                'line_total' => $lineTotal,
                'unit_cost_snapshot' => '0.00',
                'scanned_serial_numbers' => $line['scanned_serial_numbers'],
                'lot_reconciliation_status' => $line['product']->requiresTracking()
                    ? 'allocated'
                    : 'not_applicable',
            ];

            $dppTotal = bcadd($dppTotal, $dpp, 2);
            $taxTotal = bcadd($taxTotal, $tax, 2);
            $grandRaw = bcadd($grandRaw, $lineTotal, 2);
        }

        [$rounding, $grandTotal] = $this->applyCashRounding($grandRaw, $roundingStep);

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_amount' => bcadd($lineDiscountTotal, $orderDiscount, 2),
            'dpp_amount' => $dppTotal,
            'tax_amount' => $taxTotal,
            'rounding_amount' => $rounding,
            'grand_total' => $grandTotal,
        ];
    }

    /**
     * Alokasi diskon nota proporsional terhadap basis tiap baris. Baris terakhir menyerap sisa
     * pembulatan; kelebihan yang melebihi basis baris terakhir digeser mundur agar tidak ada basis negatif.
     *
     * @param  list<array<string, mixed>>  $prepared
     * @return list<string>
     */
    private function allocateProportionally(string $orderDiscount, array $prepared, string $allocatable): array
    {
        $count = count($prepared);
        $shares = array_fill(0, $count, '0.00');

        if ($count === 0 || bccomp($orderDiscount, '0', 2) === 0) {
            return $shares;
        }

        $remaining = $orderDiscount;

        for ($index = 0; $index < $count - 1; $index++) {
            $share = bcdiv(bcmul($orderDiscount, $prepared[$index]['base'], 8), $allocatable, 2);

            if (bccomp($share, $prepared[$index]['base'], 2) > 0) {
                $share = $prepared[$index]['base'];
            }

            $shares[$index] = $share;
            $remaining = bcsub($remaining, $share, 2);
        }

        $shares[$count - 1] = $remaining;

        for ($index = $count - 1; $index >= 0; $index--) {
            if (bccomp($shares[$index], $prepared[$index]['base'], 2) <= 0) {
                break;
            }

            $overflow = bcsub($shares[$index], $prepared[$index]['base'], 2);
            $shares[$index] = $prepared[$index]['base'];

            if ($index > 0) {
                $shares[$index - 1] = bcadd($shares[$index - 1], $overflow, 2);
            }
        }

        return $shares;
    }

    /**
     * @return array{0: string, 1: string, 2: string} [dpp, pajak, total baris]
     */
    private function lineTaxAmounts(string $base, ?TaxRule $rule): array
    {
        if ($rule === null) {
            return [$base, '0.00', $base];
        }

        $ratePercent = $this->decimalOrZero($rule->rate_percent);
        $multiplier = $this->decimalOrZero($rule->dpp_multiplier);

        if ((bool) $rule->is_inclusive) {
            $effectiveRate = bcmul($ratePercent, $multiplier, 8);
            $tax = bcdiv(bcmul($base, $effectiveRate, 8), bcadd('100', $effectiveRate, 8), 2);

            return [bcsub($base, $tax, 2), $tax, $base];
        }

        $dpp = bcmul($base, $multiplier, 8);
        $tax = bcdiv(bcmul($dpp, $ratePercent, 8), '100', 2);

        return [BcMath::round($dpp, 2), $tax, bcadd($base, $tax, 2)];
    }

    /**
     * Pembulatan pecahan tunai ke kelipatan `pos_terminals.rounding_step` (0 = tanpa pembulatan).
     * `rounding_amount` bertanda: positif = dibulatkan naik (keuntungan), negatif = turun (kerugian).
     *
     * @return array{0: string, 1: string} [rounding, grand_total]
     */
    private function applyCashRounding(string $grandRaw, int $roundingStep): array
    {
        if ($roundingStep <= 0) {
            return ['0.00', $grandRaw];
        }

        $step = (string) $roundingStep;
        $units = BcMath::round(bcdiv($grandRaw, $step, 8), 0);
        $grandTotal = bcmul($units, $step, 2);

        return [bcsub($grandTotal, $grandRaw, 2), $grandTotal];
    }

    /**
     * @return list<string>|null
     */
    private function posSerialNumbers(mixed $value, int $index): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw ValidationException::withMessages([
                "items.{$index}.scanned_serial_numbers" => __('pos.scanned_serials_invalid'),
            ]);
        }

        return array_values(array_map(static fn ($serial): string => (string) $serial, $value));
    }

    /**
     * Nilai uang/kuantitas desimal tanpa float. Notasi ilmiah dan nilai negatif ditolak.
     */
    private function posDecimal(mixed $value, string $attribute): string
    {
        if (is_int($value)) {
            return bcadd((string) $value, '0', 2);
        }

        if (is_string($value) && preg_match(self::POS_DECIMAL_PATTERN, trim($value)) === 1) {
            return BcMath::round(trim($value), 2);
        }

        throw ValidationException::withMessages([
            $attribute => __('pos.invalid_decimal_amount', ['attribute' => $attribute]),
        ]);
    }

    /**
     * Nilai desimal aman untuk BCMath: string kosong/null menjadi `0` (PHP 8.4 melempar ValueError
     * bila fungsi BCMath menerima string kosong).
     */
    private function decimalOrZero(mixed $value): string
    {
        $string = trim((string) ($value ?? ''));

        return $string === '' ? '0' : $string;
    }

    /**
     * Grup PPN aktif perusahaan yang memiliki aturan penjualan efektif pada tanggal transaksi.
     */
    private function resolvePosTaxRule(int $companyId, Carbon $date): ?TaxRule
    {
        $lookup = app(TaxRuleLookupService::class);

        $groupIds = TaxGroup::query()
            ->where('is_active', true)
            ->where(fn ($query) => $query->where('company_id', $companyId)->orWhereNull('company_id'))
            ->where('tax_category', 'vat')
            ->orderBy('id')
            ->pluck('id');

        foreach ($groupIds as $groupId) {
            $rule = $lookup->activeRulesFor((int) $groupId, $date)
                ->reject(fn (TaxRule $candidate): bool => $candidate->is_withholding || $candidate->tax_type === 'ppn_input')
                ->sortBy(fn (TaxRule $candidate): int => $candidate->tax_type === 'ppn_output' ? 0 : 1)
                ->values()
                ->first();

            if ($rule !== null) {
                return $rule;
            }
        }

        return null;
    }
}

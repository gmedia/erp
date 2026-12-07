<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PayrollItem;
use App\Models\PayrollRun;
use App\Services\Hr\PayrollAmounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Baris ekspor Coretax Bukti Potong PPh 21 karyawan dari `payroll_items` (T3A-PR6, #1064).
 *
 * Satu baris per karyawan: bulanan = akumulasi item satu masa pajak; 1721-A1 = akumulasi Januari
 * sampai masa pajak batch (YTD). Hanya item dari run `approved|posted|paid` pada cabang batch.
 *
 * NIK/NPWP didekripsi lewat cast `SafeEncryptedString` HANYA di sini, dan hanya dipanggil setelah
 * gerbang izin `hr_payroll.export_coretax` + `hr_payroll.view_sensitive` lolos (lihat
 * {@see CoretaxPayrollAccessGate}). Nilai identitas tidak pernah ditulis ke log.
 *
 * Seluruh aritmetika BCMath (tanpa `(float)`). PPh 21 bersih negatif (lebih bayar Desember/terminasi)
 * dikeluarkan sebagai `pph21_overpaid` positif dengan `pph21_withheld` = 0.
 */
class CoretaxBupot21Dataset
{
    public const STATUS_WITHHELD = 'dipotong';

    public const STATUS_NIL = 'nihil';

    public const STATUS_OVERPAID = 'lebih_bayar';

    public function isBupot21(CoretaxExportBatch $batch): bool
    {
        return in_array($batch->export_type, CoretaxExportTemplate::BUPOT21_TYPES, true);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(CoretaxExportBatch $batch): Collection
    {
        $items = $this->itemsQuery($batch)
            ->with(['employee.hrProfile', 'run:id,period_year,period_month'])
            ->orderBy('employee_id')
            ->orderBy('id')
            ->get();

        return $items
            ->groupBy('employee_id')
            ->map(fn (Collection $group): array => $this->buildRow($group, $batch))
            ->values();
    }

    /**
     * Produksi: kunci item kandidat, baca ulang baris, lalu klaim atomik item yang belum diklaim batch lain.
     * Simulasi dan 1721-A1 (rekap YTD read-only) tidak mengklaim apa pun, sehingga ekspor bulanan
     * produksi untuk masa yang sama tetap bisa dijalankan.
     *
     * @param  callable(Collection<int, array<string, mixed>>): void  $assertGate
     * @return Collection<int, array<string, mixed>>
     */
    public function claim(CoretaxExportBatch $batch, callable $assertGate): Collection
    {
        return DB::transaction(function () use ($batch, $assertGate): Collection {
            if ($this->claimsItems($batch)) {
                $this->itemsQuery($batch)->select('payroll_items.id')->lockForUpdate()->pluck('payroll_items.id');
            }

            $rows = $this->rows($batch);
            $assertGate($rows);

            if ($this->claimsItems($batch) && $rows->isNotEmpty()) {
                PayrollItem::query()
                    ->whereIn('id', $this->itemIds($rows))
                    ->whereNull('coretax_export_batch_id')
                    ->update(['coretax_export_batch_id' => $batch->id]);
            }

            return $rows;
        });
    }

    /**
     * Tandai item yang diklaim batch ini sebagai exported (hanya produksi).
     */
    public function markExported(CoretaxExportBatch $batch): void
    {
        if (! $this->claimsItems($batch)) {
            return;
        }

        PayrollItem::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->update(['coretax_export_status' => PayrollItem::CORETAX_EXPORTED]);
    }

    /**
     * Lepas klaim item batch ini yang belum exported (dipanggil saat job gagal).
     */
    public function releaseClaims(CoretaxExportBatch $batch): void
    {
        if (! $this->claimsItems($batch)) {
            return;
        }

        PayrollItem::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->where('coretax_export_status', '!=', PayrollItem::CORETAX_EXPORTED)
            ->update(['coretax_export_batch_id' => null]);
    }

    /**
     * Total DPP (penghasilan kena pajak) dan pajak (PPh 21 dipotong) baris batch.
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $rows
     * @return array{dpp: string, tax: string}
     */
    public function totals(Collection $rows): array
    {
        $dpp = '0.00';
        $tax = '0.00';

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $dpp = PayrollAmounts::add($dpp, (string) $row['taxable_gross']);
            $tax = PayrollAmounts::add($tax, (string) $row['pph21_withheld']);
        }

        return ['dpp' => $dpp, 'tax' => $tax];
    }

    private function claimsItems(CoretaxExportBatch $batch): bool
    {
        // 1721-A1 adalah rekap YTD read-only: tidak boleh mengklaim item, kalau tidak ekspor bulanan
        // produksi untuk masa yang sama terkunci selamanya.
        return ! $batch->is_simulation && $batch->export_type !== CoretaxExportTemplate::TYPE_BUPOT21_A1_XML;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<int>
     */
    private function itemIds(Collection $rows): array
    {
        return $rows->pluck('payroll_item_ids')->flatten()->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Bulanan: hanya item yang belum diklaim batch produksi lain (simulasi boleh mengulang).
     * 1721-A1 adalah rekap tahunan yang memuat seluruh item YTD, termasuk yang sudah diklaim bulanan.
     *
     * @return Builder<PayrollItem>
     */
    private function itemsQuery(CoretaxExportBatch $batch): Builder
    {
        $annual = $batch->export_type === CoretaxExportTemplate::TYPE_BUPOT21_A1_XML;
        $simulation = (bool) $batch->is_simulation;

        return PayrollItem::query()
            ->whereHas('run', function (Builder $run) use ($batch, $annual): void {
                $run->where('branch_id', $batch->branch_id)
                    ->whereIn('status', PayrollRun::PAYABLE_STATUSES)
                    ->where('period_year', $batch->tax_period_year)
                    ->where('period_month', $annual ? '<=' : '=', $batch->tax_period_month);
            })
            ->when(! $annual && ! $simulation, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'));
    }

    /**
     * @param  Collection<int, PayrollItem>  $group  item satu karyawan
     * @return array<string, mixed>
     */
    private function buildRow(Collection $group, CoretaxExportBatch $batch): array
    {
        // Item terbaru menurut masa pajak (bukan id) agar run susulan bulan lama tidak menimpa snapshot Desember.
        $latest = $group
            ->sortBy(fn (PayrollItem $item): array => [(int) $item->run?->period_month, (int) $item->id])
            ->last();
        $employee = $latest->employee;
        $profile = $employee->hrProfile;

        $gross = '0.00';
        $taxable = '0.00';
        $allowance = '0.00';
        $jhtJp = '0.00';
        $pph21 = '0.00';

        foreach ($group as $item) {
            $attributes = $item->attributesToArray();
            $gross = PayrollAmounts::add($gross, (string) $item->gross_income);
            $taxable = PayrollAmounts::add($taxable, PayrollAmounts::taxableGross($attributes, includeGrossUp: true));
            $allowance = PayrollAmounts::add($allowance, (string) $item->gross_up_allowance);
            $jhtJp = PayrollAmounts::add($jhtJp, PayrollAmounts::employeeJhtJp($attributes));
            $pph21 = PayrollAmounts::add($pph21, (string) $item->pph21_amount);
        }

        $months = $group->map(fn (PayrollItem $item): int => (int) $item->run?->period_month);
        $comparison = bccomp($pph21, '0', PayrollAmounts::SCALE);

        return [
            'name' => (string) $employee->name,
            'nik' => (string) $profile?->nik_encrypted,
            'npwp' => (string) $profile?->npwp_16_encrypted,
            'ptkp_status' => (string) $latest->ptkp_status,
            'ter_category' => (string) ($latest->ter_category ?? ''),
            'tax_calculation_method' => (string) $latest->tax_calculation_method,
            'period_month' => $batch->tax_period_month,
            'period_year' => $batch->tax_period_year,
            'period_start_month' => (int) $months->min(),
            'period_end_month' => (int) $months->max(),
            'gross_income' => $gross,
            'taxable_gross' => $taxable,
            'tax_allowance' => $allowance,
            'employee_jht_jp' => $jhtJp,
            'pph21_withheld' => PayrollAmounts::maxZero($pph21),
            'pph21_overpaid' => $comparison === -1 ? ltrim($pph21, '-') : '0.00',
            'pph21_status' => match ($comparison) {
                1 => self::STATUS_WITHHELD,
                -1 => self::STATUS_OVERPAID,
                default => self::STATUS_NIL,
            },
            'payroll_item_ids' => $group->pluck('id')->map(fn ($id): int => (int) $id)->all(),
        ];
    }
}

<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PosOrder;
use App\Models\TaxRule;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Baris ekspor PPN Digunggung untuk templat resmi DJP `RetailInvoiceBulk` (#1948).
 *
 * Sumbernya agregat {@see CoretaxDigunggungDataset} yang sudah dikurangi retur. Satu baris adalah total
 * penjualan satu aturan pajak pada satu masa, dipisah antara barang dan jasa karena `GoodServiceOpt` hanya
 * menerima satu nilai. Total sebulan dipilih karena retur atas penjualan masa lalu tidak punya transaksi
 * asal di berkas yang sama, dan DJP tidak menjelaskan cara menulis baris bernilai negatif. Contoh data di
 * templat Excel DJP memakai total harian, sehingga pilihan ini perlu disetujui konsultan pajak.
 *
 * Nominal ditulis dalam rupiah utuh, mengikuti pembulatan DPP nilai lain dan PPN di templat Excel DJP v1.2.
 */
class CoretaxRetailInvoiceDataset
{
    private const MAX_CODES_IN_MESSAGE = 5;

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records  agregat per aturan pajak
     * @return Collection<int, array<string, mixed>>
     */
    public function rows(CoretaxExportBatch $batch, CoretaxExportTemplate $template, Collection $records): Collection
    {
        /** @var Collection<int, array<string, mixed>> $groups */
        $groups = $records->toBase();

        // Hanya simulasi yang sampai di sini tanpa penjualan; produksi sudah ditolak gerbangnya.
        if ($groups->isEmpty()) {
            return new Collection;
        }

        $this->assertReportable($batch, $groups);

        $conversion = (array) ($template->mapping_config['vat_rate_conversion'] ?? []);
        $orderNumbers = $this->orderNumbers($groups);

        $rows = $groups
            ->flatMap(fn (array $group): array => $this->groupRows($group, $conversion, $orderNumbers))
            ->values();

        if ($rows->isEmpty()) {
            throw $this->incomplete('coretax_export.digunggung_nothing_to_report', []);
        }

        return $rows;
    }

    /**
     * Baris barang (`A`) lalu jasa (`B`). Baris yang habis dikurangi retur tidak ditulis.
     *
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>  $conversion
     * @param  Collection<int, string>  $orderNumbers
     * @return list<array<string, mixed>>
     */
    private function groupRows(array $group, array $conversion, Collection $orderNumbers): array
    {
        $lines = $group['retail_lines'];
        ksort($lines);
        $rows = [];

        foreach ($lines as $goodService => $line) {
            $sellingPrice = BcMath::round($line['selling_price'], 0);

            if (bccomp($sellingPrice, '0', 0) === 0) {
                continue;
            }

            $numbers = array_unique([$orderNumbers[$line['first_order_id']], $orderNumbers[$line['last_order_id']]]);

            $rows[] = [
                'good_service' => $goodService,
                'serial_no' => implode(' - ', $numbers),
                'transaction_date' => Carbon::parse($line['last_sale_at']),
                'selling_price' => $sellingPrice,
                'other_tax_base' => BcMath::round($this->otherTaxBase($sellingPrice, $group, $conversion), 0),
                'vat' => BcMath::round($line['vat'], 0),
            ];
        }

        return $rows;
    }

    /**
     * DPP nilai lain: 11/12 harga jual untuk aturan 11% atau aturan yang pengalinya 11/12, selain itu harga
     * jual dikali pengali aturannya. DJP meminta nilai yang sama dengan harga jual bila tidak ada.
     *
     * Pecahannya dihitung ulang karena pengali tersimpan sudah dibulatkan delapan desimal (0.91666667),
     * yang meleset beberapa rupiah pada omzet miliaran.
     *
     * @param  array<string, mixed>  $group
     * @param  array<string, mixed>  $conversion
     */
    private function otherTaxBase(string $sellingPrice, array $group, array $conversion): string
    {
        $multiplier = (string) $group['dpp_multiplier_snapshot'];

        if ($conversion !== []) {
            $numerator = (string) $conversion['dpp_numerator'];
            $denominator = (string) $conversion['dpp_denominator'];
            $isStoredFraction = bccomp($multiplier, BcMath::round(bcdiv($numerator, $denominator, 10), 8), 8) === 0;
            $isUnconvertedRate = bccomp($multiplier, '1', 8) === 0
                && bccomp((string) $group['rate_percent_snapshot'], (string) $conversion['from_rate'], 4) === 0;

            if ($isStoredFraction || $isUnconvertedRate) {
                return bcdiv(bcmul($sellingPrice, $numerator, 4), $denominator, 8);
            }
        }

        return bcmul($sellingPrice, $multiplier, 8);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $groups
     *
     * @throws ApiErrorException 422 bila NPWP cabang kosong atau penjualannya bukan TrxCode `Normal`
     */
    private function assertReportable(CoretaxExportBatch $batch, Collection $groups): void
    {
        if (blank($batch->branch->npwp_16)) {
            throw $this->incomplete('coretax_export.digunggung_branch_npwp_missing', ['branch' => $batch->branch->name]);
        }

        if ($groups->contains(fn (array $group): bool => (int) $group['tax_rule_id'] === 0)) {
            throw $this->incomplete('coretax_export.digunggung_tax_rule_missing', []);
        }

        $unsupported = $groups->filter(fn (array $group): bool => $group['tax_type'] !== 'ppn_output'
            || bccomp((string) $group['rate_percent_snapshot'], '0', 4) !== 1);

        if ($unsupported->isNotEmpty()) {
            $codes = TaxRule::query()->whereIn('id', $unsupported->pluck('tax_rule_id'))->orderBy('code')->pluck('code');

            throw $this->incomplete('coretax_export.digunggung_tax_rule_unsupported', [
                'codes' => $codes->take(self::MAX_CODES_IN_MESSAGE)->implode(', '),
                'count' => $codes->count(),
            ]);
        }
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $groups
     * @return Collection<int, string> id pesanan => nomor pesanan
     */
    private function orderNumbers(Collection $groups): Collection
    {
        $lines = $groups->flatMap(fn (array $group): array => array_values($group['retail_lines']));

        return PosOrder::query()
            ->whereIn('id', $lines->pluck('first_order_id')->merge($lines->pluck('last_order_id'))->unique())
            ->pluck('order_number', 'id');
    }

    /**
     * @param  array<string, mixed>  $replace
     */
    private function incomplete(string $translationKey, array $replace): ApiErrorException
    {
        return ApiErrorException::translated(422, 'coretax_export.digunggung_incomplete', $translationKey, $replace);
    }
}

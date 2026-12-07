<?php

namespace App\Exports;

use App\Exports\Concerns\ExportsNumberFormats;
use App\Exports\Concerns\WritesTextCells;
use App\Services\Treasury\CashFlowForecastService;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Ekspor proyeksi arus kas (T3B-PR3, #1047): satu baris per periode, plus ringkasan saldo.
 * Nilai uang tetap string BCMath; konversi angka hanya terjadi saat penulisan sel.
 */
class CashFlowForecastExport implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings
{
    use ExportsNumberFormats;
    use WritesTextCells;

    /**
     * @param  array<string, mixed>  $forecast  Hasil {@see CashFlowForecastService::forecast()}.
     */
    public function __construct(
        private array $forecast,
    ) {}

    public function collection(): Collection
    {
        $rows = collect($this->forecast['buckets'])->map(fn (array $bucket): array => [
            $bucket['label'],
            $bucket['period_start'],
            $bucket['period_end'],
            $this->numericValue($bucket['opening_balance']),
            $this->numericValue($bucket['inflows']),
            $this->numericValue($bucket['outflows']),
            $this->numericValue($bucket['net_cash_flow']),
            $this->numericValue($bucket['closing_balance']),
            $bucket['is_shortfall'] ? 'Ya' : 'Tidak',
        ]);

        return $rows;
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return ['Periode', 'Mulai', 'Selesai', 'Saldo Awal', 'Penerimaan', 'Pengeluaran', 'Arus Bersih', 'Saldo Akhir', 'Shortfall'];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return $this->buildColumnFormats($this->headings());
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return ['Saldo Awal', 'Penerimaan', 'Pengeluaran', 'Arus Bersih', 'Saldo Akhir'];
    }
}

<?php

namespace App\Jobs;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\TaxInvoice;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Membangkitkan berkas batch ekspor Coretax (XML/CSV) di antrean (blueprint T1A §5.4).
 *
 * Stateless untuk Octane: hanya `$batchId` yang diserialisasi, dataset dibaca ulang saat
 * handle(). Berkas ditulis ke disk ekspor (object storage/MinIO), bukan disk lokal container.
 * Gerbang U6 ditegakkan ulang di sini (defense-in-depth).
 */
class GenerateCoretaxExportBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $batchId) {}

    public function handle(CoretaxBatchDatasetResolver $resolver, CoretaxXmlExporter $xml, CoretaxCsvExporter $csv): void
    {
        $batch = DB::transaction(function (): ?CoretaxExportBatch {
            $locked = CoretaxExportBatch::query()->lockForUpdate()->find($this->batchId);

            if ($locked === null || $locked->status !== CoretaxExportBatch::STATUS_QUEUED) {
                return null;
            }

            $locked->forceFill(['status' => CoretaxExportBatch::STATUS_PROCESSING])->save();

            return $locked;
        });

        if ($batch === null) {
            return;
        }

        $template = CoretaxExportTemplate::query()->findOrFail($batch->coretax_export_template_id);
        $records = $resolver->resolve($batch);

        // Gerbang U6 dicek ulang di sini: persetujuan bisa dicabut saat batch masih antre.
        $resolver->assertGate($batch, $template, $records);

        $isXml = $this->isXmlType((string) $batch->export_type);
        $content = $isXml
            ? $xml->render($template, $records, $this->header($batch, $template))
            : $csv->render($template, $records);

        $extension = $isXml ? 'xml' : 'csv';
        $storagePath = sprintf(
            'coretax-exports/%04d/%02d/%s.%s',
            $batch->tax_period_year,
            $batch->tax_period_month,
            $batch->batch_number,
            $extension,
        );

        // Disk dibaca dari batch (bukan konfigurasi saat ini) agar unduhan selalu membaca lokasi yang sama.
        Storage::disk($batch->storage_disk)->put($storagePath, $content);

        $this->finalize($batch, $records, $storagePath, hash('sha256', $content));
    }

    /**
     * Gagal: tandai batch failed dengan pesan aman (tanpa stack trace sensitif).
     */
    public function failed(?Throwable $exception): void
    {
        CoretaxExportBatch::query()
            ->whereKey($this->batchId)
            ->update([
                'status' => CoretaxExportBatch::STATUS_FAILED,
                'error_message' => $this->safeErrorMessage($exception),
            ]);

        Log::warning('Ekspor Coretax gagal.', ['batch_id' => $this->batchId]);
    }

    /**
     * Catat keberhasilan batch dan (hanya produksi) tandai record sebagai exported. Record yang
     * sudah ter-assign ke batch lain tidak ditimpa: update memakai whereNull dengan lock.
     *
     * @param  Collection<int, Model>  $records
     */
    private function finalize(CoretaxExportBatch $batch, Collection $records, string $storagePath, string $checksum): void
    {
        DB::transaction(function () use ($batch, $records, $storagePath, $checksum): void {
            $totals = $this->totals($records);

            $batch->forceFill([
                'status' => CoretaxExportBatch::STATUS_COMPLETED,
                'record_count' => $records->count(),
                'total_dpp_idr' => $totals['dpp'],
                'total_tax_idr' => $totals['tax'],
                'storage_path' => $storagePath,
                'checksum_sha256' => $checksum,
                'completed_at' => Carbon::now(),
                'error_message' => null,
            ])->save();

            if ($batch->is_simulation || $records->isEmpty()) {
                return;
            }

            $ids = $records->pluck('id')->all();
            $modelClass = $records->first() instanceof WithholdingTaxSlip ? WithholdingTaxSlip::class : TaxInvoice::class;

            $modelClass::query()
                ->whereIn('id', $ids)
                ->whereNull('coretax_export_batch_id')
                ->lockForUpdate()
                ->update([
                    'status' => $modelClass === WithholdingTaxSlip::class ? WithholdingTaxSlip::STATUS_EXPORTED : TaxInvoice::STATUS_EXPORTED,
                    'coretax_export_batch_id' => $batch->id,
                ]);
        });
    }

    /**
     * @param  Collection<int, Model>  $records
     * @return array{dpp: string, tax: string}
     */
    private function totals(Collection $records): array
    {
        $dpp = '0.00';
        $tax = '0.00';

        foreach ($records as $record) {
            if ($record instanceof TaxInvoice) {
                $dpp = bcadd($dpp, (string) $record->dpp_idr, 2);
                $tax = bcadd($tax, (string) $record->ppn_idr, 2);
            } elseif ($record instanceof WithholdingTaxSlip) {
                $dpp = bcadd($dpp, (string) $record->dpp_amount, 2);
                $tax = bcadd($tax, (string) $record->withholding_amount_idr, 2);
            }
        }

        return ['dpp' => $dpp, 'tax' => $tax];
    }

    /**
     * Metadata header batch untuk XML (periode, NPWP/NITKU cabang, mode simulasi).
     *
     * @return array<string, mixed>
     */
    private function header(CoretaxExportBatch $batch, CoretaxExportTemplate $template): array
    {
        $branch = Branch::query()->find($batch->branch_id);

        return [
            'schema_version' => $template->schema_version,
            'tax_period_month' => $batch->tax_period_month,
            'tax_period_year' => $batch->tax_period_year,
            'branch_npwp' => $branch?->npwp_16,
            'branch_nitku' => $branch?->nitku_22,
            'is_simulation' => $batch->is_simulation,
        ];
    }

    private function isXmlType(string $exportType): bool
    {
        return str_ends_with($exportType, '_xml');
    }

    /**
     * Pesan error yang aman: kesalahan gerbang memakai teks terlokalisasi; lainnya generik.
     */
    private function safeErrorMessage(?Throwable $exception): string
    {
        if ($exception instanceof ApiErrorException) {
            return $exception->getMessage();
        }

        return 'Pembuatan berkas ekspor gagal. Hubungi administrator.';
    }
}

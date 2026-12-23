<?php

namespace App\Jobs;

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxBupot21Dataset;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxDigunggungDataset;
use App\Services\Tax\CoretaxPayrollAccessGate;
use App\Services\Tax\CoretaxXmlExporter;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use App\Support\ExportStorage;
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

        // Produksi: klaim record eligible atomik sebelum render agar dua batch bertumpuk tidak
        // mengekspor record yang sama. Simulasi tidak mengklaim apa pun.
        // Gerbang U6 dicek ulang: persetujuan bisa dicabut saat batch masih antre. Produksi
        // menjalankannya di dalam klaim (claimRecords) agar pengecekan dan klaim atomik.
        // Bukti Potong PPh 21: pemohon wajib masih memegang izin payroll sensitif saat job berjalan.
        $this->assertPayrollAccess($batch);

        if ($batch->is_simulation) {
            $records = $resolver->resolve($batch);
            $resolver->assertGate($batch, $template, $records);
        } elseif ($this->isPayrollBatch($batch)) {
            $records = app(CoretaxBupot21Dataset::class)->claim(
                $batch,
                fn (Collection $rows) => $resolver->assertGate($batch, $template, $rows),
            );
        } elseif ($this->isDigunggungBatch($batch)) {
            $records = app(CoretaxDigunggungDataset::class)->claim(
                $batch,
                fn (Collection $rows) => $resolver->assertGate($batch, $template, $rows),
            );
        } else {
            $records = $this->claimRecords($batch, $resolver, $template);
        }

        $isXml = $this->isXmlType((string) $batch->export_type);
        $content = $isXml
            ? $xml->render($template, $resolver->exportRows($batch, $template, $records), $this->header($batch, $template))
            : $csv->render($template, $records);

        if ($isXml) {
            $this->assertXmlSchemaValid($batch, $template, $content);
        }

        $extension = $isXml ? 'xml' : 'csv';
        $storagePath = sprintf(
            'coretax-exports/%04d/%02d/%s.%s',
            $batch->tax_period_year,
            $batch->tax_period_month,
            $batch->batch_number,
            $extension,
        );

        // Berkas Coretax memuat data pajak sensitif: selalu ditulis ke disk privat (bukan `public`
        // yang dapat dibuka via /storage tanpa autentikasi). Nama disk disimpan di batch sehingga
        // endpoint unduhan membaca lokasi yang sama.
        $diskName = ExportStorage::privateDiskName();
        Storage::disk($diskName)->put($storagePath, $content);

        try {
            $this->finalize($batch, $records, $storagePath, hash('sha256', $content), $diskName);
        } catch (Throwable $exception) {
            // Berkas yatim dihapus agar tidak ada unduhan tanpa catatan batch yang selesai.
            Storage::disk($diskName)->delete($storagePath);

            throw $exception;
        }
    }

    /**
     * Gagal: lepas klaim record yang belum exported lalu tandai batch failed (pesan aman).
     */
    public function failed(?Throwable $exception): void
    {
        $batch = CoretaxExportBatch::query()->find($this->batchId);

        if ($batch !== null && ! $batch->is_simulation) {
            if ($this->isPayrollBatch($batch)) {
                app(CoretaxBupot21Dataset::class)->releaseClaims($batch);
            } elseif ($this->isDigunggungBatch($batch)) {
                app(CoretaxDigunggungDataset::class)->releaseClaims($batch);
            } else {
                $this->releaseClaims($batch);
            }
        }

        CoretaxExportBatch::query()
            ->whereKey($this->batchId)
            ->update([
                'status' => CoretaxExportBatch::STATUS_FAILED,
                'error_message' => $this->safeErrorMessage($exception),
            ]);

        Log::warning('Ekspor Coretax gagal.', ['batch_id' => $this->batchId]);
    }

    /**
     * Kunci baris eligible yang belum diklaim, jalankan ulang gerbang, lalu klaim atomik.
     * Klaim tetap berstatus siap sampai finalize() menandai exported.
     *
     * @return Collection<int, covariant Model|array<string, mixed>>
     */
    private function claimRecords(CoretaxExportBatch $batch, CoretaxBatchDatasetResolver $resolver, CoretaxExportTemplate $template): Collection
    {
        return DB::transaction(function () use ($batch, $resolver, $template): Collection {
            $records = $resolver->resolve($batch);
            $modelClass = $this->recordModelClass($batch);

            // Kunci baris kandidat lalu baca ulang: hanya yang masih tanpa klaim dan berstatus eligible yang lolos.
            $ids = $records->pluck('id')->all();
            $locked = $ids === []
                ? collect()
                : $modelClass::query()
                    ->whereIn('id', $ids)
                    ->whereNull('coretax_export_batch_id')
                    ->whereIn('status', $this->eligibleStatuses($batch))
                    ->lockForUpdate()
                    ->pluck('id');

            $records = $records->filter(fn (Model $record): bool => $locked->contains($record->getKey()))->values();

            $resolver->assertGate($batch, $template, $records);

            if ($records->isNotEmpty()) {
                $modelClass::query()
                    ->whereIn('id', $records->pluck('id')->all())
                    ->whereNull('coretax_export_batch_id')
                    ->update(['coretax_export_batch_id' => $batch->id]);
            }

            return $records;
        });
    }

    /**
     * Lepas klaim record batch ini yang belum berstatus exported (dipanggil saat gagal).
     */
    private function releaseClaims(CoretaxExportBatch $batch): void
    {
        $modelClass = $this->recordModelClass($batch);

        $modelClass::query()
            ->where('coretax_export_batch_id', $batch->id)
            ->where('status', '!=', $this->exportedStatus($batch))
            ->update(['coretax_export_batch_id' => null]);
    }

    /**
     * Catat keberhasilan batch dan (hanya produksi) tandai record sebagai exported. Hanya record dengan
     * where("coretax_export_batch_id", $batch->id) yang ditandai; klaim batch lain tidak pernah ditimpa.
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     */
    private function finalize(CoretaxExportBatch $batch, Collection $records, string $storagePath, string $checksum, string $diskName): void
    {
        DB::transaction(function () use ($batch, $records, $storagePath, $checksum, $diskName): void {
            $totals = $this->totals($records);

            $batch->forceFill([
                'status' => CoretaxExportBatch::STATUS_COMPLETED,
                'record_count' => $records->count(),
                'total_dpp_idr' => $totals['dpp'],
                'total_tax_idr' => $totals['tax'],
                'storage_disk' => $diskName,
                'storage_path' => $storagePath,
                'checksum_sha256' => $checksum,
                'consultant_signoff_ref' => $batch->is_simulation ? null : $this->consultantSignoffRef($batch),
                'completed_at' => Carbon::now(),
                'error_message' => null,
            ])->save();

            if ($batch->is_simulation || $records->isEmpty()) {
                return;
            }

            if ($this->isPayrollBatch($batch)) {
                app(CoretaxBupot21Dataset::class)->markExported($batch);

                return;
            }

            if ($this->isDigunggungBatch($batch)) {
                app(CoretaxDigunggungDataset::class)->markExported($batch);

                return;
            }

            $modelClass = $this->recordModelClass($batch);

            $modelClass::query()
                ->whereIn('id', $records->pluck('id')->all())
                ->where('coretax_export_batch_id', $batch->id)
                ->update([
                    'status' => $this->exportedStatus($batch),
                ]);
        });
    }

    private function recordModelClass(CoretaxExportBatch $batch): string
    {
        return $this->isWithholdingBatch($batch) ? WithholdingTaxSlip::class : TaxInvoice::class;
    }

    private function exportedStatus(CoretaxExportBatch $batch): string
    {
        return $this->isWithholdingBatch($batch) ? WithholdingTaxSlip::STATUS_EXPORTED : TaxInvoice::STATUS_EXPORTED;
    }

    /**
     * Status eligible produksi, selaras dengan CoretaxBatchDatasetResolver (simulasi tidak mengklaim).
     *
     * @return list<string>
     */
    private function eligibleStatuses(CoretaxExportBatch $batch): array
    {
        return $this->isWithholdingBatch($batch)
            ? [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED]
            : [TaxInvoice::STATUS_READY_TO_EXPORT];
    }

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     */
    private function isPayrollRows(Collection $records): bool
    {
        return $records->isNotEmpty() && is_array($records->first());
    }

    /**
     * Baris agregasi Digunggung dikenali dari kunci netto DPP/PPN-nya (bukan baris payroll).
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     */
    private function isDigunggungRows(Collection $records): bool
    {
        $first = $records->first();

        return is_array($first) && array_key_exists('net_dpp', $first) && array_key_exists('net_vat', $first);
    }

    private function isDigunggungBatch(CoretaxExportBatch $batch): bool
    {
        return CoretaxDigunggungDataset::isDigunggungType((string) $batch->export_type);
    }

    private function isPayrollBatch(CoretaxExportBatch $batch): bool
    {
        return CoretaxPayrollAccessGate::isPayrollType($batch->export_type);
    }

    /**
     * @throws ApiErrorException 403 bila pemohon tidak lagi berhak mengekspor data payroll sensitif
     */
    private function assertPayrollAccess(CoretaxExportBatch $batch): void
    {
        if (! $this->isPayrollBatch($batch)) {
            return;
        }

        $requester = $batch->requested_by === null ? null : User::query()->find($batch->requested_by);

        app(CoretaxPayrollAccessGate::class)->authorize($requester, $batch->export_type);
    }

    private function isWithholdingBatch(CoretaxExportBatch $batch): bool
    {
        return in_array($batch->export_type, [
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV,
        ], true);
    }

    private function consultantSignoffRef(CoretaxExportBatch $batch): ?string
    {
        return CoretaxExportTemplate::query()
            ->whereKey($batch->coretax_export_template_id)
            ->value('consultant_license_ref');
    }

    /**
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     * @return array{dpp: string, tax: string}
     */
    private function totals(Collection $records): array
    {
        if ($this->isDigunggungRows($records)) {
            return app(CoretaxDigunggungDataset::class)->totals($records);
        }

        if ($this->isPayrollRows($records)) {
            return app(CoretaxBupot21Dataset::class)->totals($records);
        }

        $dpp = '0.00';
        $tax = '0.00';

        foreach ($records as $record) {
            if ($record instanceof TaxInvoice) {
                $dpp = bcadd($dpp, (string) $record->dpp_idr, 2);
                $tax = bcadd($tax, bcadd((string) $record->ppn_idr, (string) $record->ppnbm_idr, 2), 2);
            } elseif ($record instanceof WithholdingTaxSlip) {
                // DPP slip dalam mata uang transaksi; dikonversi ke IDR memakai Kurs Pajak KMK.
                $dpp = bcadd($dpp, bcmul((string) $record->dpp_amount, (string) $record->tax_exchange_rate, 2), 2);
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
     * Validasi XML hasil render terhadap acuan struktur Coretax sebelum berkas disimpan.
     *
     * Tipe CSV atau template dengan namespace kustom di luar peta kanonik menghasilkan
     * `applicable = false` dan lolos apa adanya. Pelanggaran skema dilempar sebagai
     * ApiErrorException agar failed() menulis pesan terlokalisasi yang sudah disanitasi.
     */
    private function assertXmlSchemaValid(CoretaxExportBatch $batch, CoretaxExportTemplate $template, string $xmlContent): void
    {
        $result = app(CoretaxXmlSchemaValidator::class)->validate(
            $xmlContent,
            (string) $batch->export_type,
            $template->xml_namespace,
        );

        if (! $result['applicable'] || $result['valid']) {
            return;
        }

        $summary = $result['errors'][0]['message'] ?? 'XML failed Coretax schema validation.';

        throw ApiErrorException::translated(
            422,
            'coretax_export.xml_schema_invalid',
            'coretax_export.xml_schema_invalid',
            ['summary' => $summary],
        );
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

<?php

namespace App\Actions\Tax;

use App\Contracts\Pjap\PjapSubmissionDriver;
use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PjapConfig;
use App\Models\PjapSubmission;
use App\Models\TaxInvoice;
use App\Models\WithholdingTaxSlip;
use App\Services\Pjap\Drivers\GenericHttpsPjapSubmissionDriver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Kirim satu batch ekspor Coretax yang SUDAH lolos gerbang U6 ke PJAP (T5B-PR11, #1303).
 *
 * Gerbang U6 wajib dan tidak bisa dilewati: batch harus selesai diproses, bukan simulasi,
 * templatnya disetujui konsultan pajak, jejak signoff konsultan tercatat, dan seluruh dokumen
 * konstituen sudah diekspor. PJAP nonaktif/tanpa konfigurasi = 422 `tax.pjap_disabled`;
 * ekspor XML/CSV mandiri tetap berfungsi penuh tanpa adapter ini.
 *
 * Maker-checker internal tidak berlaku di sini: persetujuan U6 adalah jejak konsultan eksternal
 * pada templat (bukan approval request internal), sehingga kontrolnya adalah izin aksi
 * `coretax_export.create` + gerbang templat/dokumen di bawah.
 */
class SubmitCoretaxBatchToPjapAction
{
    /**
     * Driver bawaan. Adapter pihak ketiga dapat didaftarkan lewat `config('pjap.drivers')`
     * tanpa mengubah inti ERP.
     *
     * @var array<string, class-string<PjapSubmissionDriver>>
     */
    private const BUILT_IN_DRIVERS = [
        PjapConfig::DRIVER_GENERIC_HTTPS => GenericHttpsPjapSubmissionDriver::class,
    ];

    /**
     * @return array<string, class-string<PjapSubmissionDriver>>
     */
    public static function drivers(): array
    {
        return array_merge(self::BUILT_IN_DRIVERS, (array) config('pjap.drivers', []));
    }

    public function execute(CoretaxExportBatch $batch, int $companyId, int $userId): PjapSubmission
    {
        $config = PjapConfig::query()->where('company_id', $companyId)->first();

        if ($config === null || ! $config->is_active) {
            throw ApiErrorException::translated(422, 'tax.pjap_disabled', 'tax.pjap_disabled');
        }

        $this->assertBatchInCompany($batch, $companyId);
        $this->assertU6Gate($batch);

        $idempotencyKey = $this->idempotencyKey($batch);
        $existing = PjapSubmission::query()
            ->where('company_id', $companyId)
            ->where('coretax_export_batch_id', $batch->id)
            ->first();

        if ($existing !== null && in_array($existing->status, PjapSubmission::IDEMPOTENT_STATUSES, true)) {
            return $existing;
        }

        $driver = $this->driver($config);

        $submission = $this->markPending($batch, $config, $companyId, $userId, $idempotencyKey, $existing);

        try {
            $result = $driver->submit($config, $batch, $idempotencyKey);
        } catch (Throwable $exception) {
            report($exception);
            $result = [
                'status' => PjapSubmission::STATUS_FAILED,
                'external_reference' => null,
                'response_code' => null,
                'response_summary' => 'driver_error: ' . $exception->getMessage(),
            ];
        }

        $submission->forceFill([
            'status' => $this->normalizeStatus($result['status']),
            'external_reference' => $result['external_reference'] ?? null,
            'response_code' => $result['response_code'] ?? null,
            'response_summary' => $result['response_summary'] ?? null,
            'submitted_at' => $submission->submitted_at ?? now(),
        ])->save();

        return $submission->refresh();
    }

    /**
     * Batch milik perusahaan lain ditolak 404 (anti-IDOR), selaras CompanyQueryScope.
     */
    private function assertBatchInCompany(CoretaxExportBatch $batch, int $companyId): void
    {
        $query = CoretaxExportBatch::query()->whereKey($batch->getKey());
        CompanyQueryScope::apply($query, $companyId);

        if (! $query->exists()) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Gerbang U6: batch siap ekspor produksi + persetujuan konsultan + dokumen sudah diekspor.
     */
    private function assertU6Gate(CoretaxExportBatch $batch): void
    {
        if ($batch->status !== CoretaxExportBatch::STATUS_COMPLETED || $batch->is_simulation) {
            $this->failU6();
        }

        $template = CoretaxExportTemplate::query()->find($batch->coretax_export_template_id);

        if ($template === null || ! $template->is_active || ! $template->isConsultantApproved()) {
            $this->failU6();
        }

        if (trim((string) $batch->consultant_signoff_ref) === '') {
            $this->failU6();
        }

        if ((int) $batch->record_count < 1) {
            $this->failU6();
        }

        if ($this->hasUnapprovedConstituentDocuments($batch)) {
            $this->failU6();
        }
    }

    /**
     * Batch agregat (Digunggung/PPh 21 payroll) tidak punya baris dokumen individual; sisanya
     * wajib seluruhnya berstatus exported/reported (draft/ready/failed = belum siap kirim).
     */
    private function hasUnapprovedConstituentDocuments(CoretaxExportBatch $batch): bool
    {
        if (in_array($batch->export_type, [...CoretaxExportTemplate::DIGUNGGUNG_TYPES, ...CoretaxExportTemplate::BUPOT21_TYPES], true)) {
            return false;
        }

        $allowedStatuses = [TaxInvoice::STATUS_EXPORTED, TaxInvoice::STATUS_REPORTED];
        $invoices = $batch->taxInvoices();
        $slips = $batch->withholdingTaxSlips();

        if (! $invoices->exists() && ! $slips->exists()) {
            return true;
        }

        return $invoices->whereNotIn('status', $allowedStatuses)->exists()
            || $slips->whereNotIn('status', [WithholdingTaxSlip::STATUS_EXPORTED])->exists();
    }

    private function normalizeStatus(mixed $status): string
    {
        return in_array($status, [
            PjapSubmission::STATUS_SUBMITTED,
            PjapSubmission::STATUS_ACCEPTED,
            PjapSubmission::STATUS_REJECTED,
            PjapSubmission::STATUS_FAILED,
        ], true) ? (string) $status : PjapSubmission::STATUS_FAILED;
    }

    /**
     * Baris `pending` dibuat/diperbarui sebelum panggilan jaringan agar percobaan tercatat walau
     * proses terputus. Baris yang sudah terkirim tidak pernah dikirim ulang (idempoten).
     */
    private function markPending(
        CoretaxExportBatch $batch,
        PjapConfig $config,
        int $companyId,
        int $userId,
        string $idempotencyKey,
        ?PjapSubmission $existing,
    ): PjapSubmission {
        return DB::transaction(function () use ($batch, $config, $companyId, $userId, $idempotencyKey, $existing): PjapSubmission {
            if ($existing === null) {
                return PjapSubmission::query()->create([
                    'company_id' => $companyId,
                    'coretax_export_batch_id' => $batch->id,
                    'driver' => $config->driver,
                    'idempotency_key' => $idempotencyKey,
                    'status' => PjapSubmission::STATUS_PENDING,
                    'submitted_by_user_id' => $userId,
                    'submitted_at' => now(),
                ]);
            }

            $existing->forceFill([
                'driver' => $config->driver,
                'status' => PjapSubmission::STATUS_PENDING,
                'external_reference' => null,
                'response_code' => null,
                'response_summary' => null,
                'submitted_by_user_id' => $userId,
                'submitted_at' => now(),
            ])->save();

            return $existing->refresh();
        });
    }

    private function driver(PjapConfig $config): PjapSubmissionDriver
    {
        $class = self::drivers()[$config->driver] ?? null;

        if ($class === null) {
            throw ApiErrorException::translated(422, 'tax.pjap_driver_not_registered', 'tax.pjap_driver_not_registered');
        }

        $driver = app($class);

        if (! $driver instanceof PjapSubmissionDriver) {
            throw new LogicException("PJAP submission driver [{$config->driver}] must implement " . PjapSubmissionDriver::class . '.');
        }

        return $driver;
    }

    private function idempotencyKey(CoretaxExportBatch $batch): string
    {
        return 'coretax-batch:' . $batch->ulid;
    }

    private function failU6(): never
    {
        throw ApiErrorException::translated(422, 'tax.u6_review_required', 'tax.u6_review_required');
    }
}

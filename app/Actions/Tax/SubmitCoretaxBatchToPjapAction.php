<?php

namespace App\Actions\Tax;

use App\Contracts\Pjap\PjapSubmissionDriver;
use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PjapConfig;
use App\Models\PjapSubmission;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use App\Services\Pjap\Drivers\GenericHttpsPjapSubmissionDriver;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Support\Collection;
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

        // Tolak endpoint tidak aman SEBELUM baris `pending` dibuat agar percobaan SSRF tidak
        // meninggalkan jejak submission. Driver mengulang guard ini tepat sebelum kirim.
        $endpoint = trim((string) $config->endpoint_url);

        if ($endpoint !== '') {
            app(WebhookUrlValidator::class)->validate($endpoint);
        }

        $this->assertBatchInCompany($batch, $companyId);
        $idempotencyKey = $this->idempotencyKey($batch);
        $driver = $this->driver($config);

        // Kunci batch sebelum mengecek/membuat submission agar dua request paralel tidak mengirim
        // dua kali (submission `pending` juga idempoten, jadi request kedua mendapat baris yang sama).
        [$submission, $alreadySubmitted, $locked] = DB::transaction(function () use (
            $batch,
            $config,
            $companyId,
            $userId,
            $idempotencyKey,
        ): array {
            $locked = CoretaxExportBatch::query()->whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

            $this->assertBatchInCompany($locked, $companyId);
            $this->assertU6Gate($locked);

            $existing = PjapSubmission::query()
                ->where('company_id', $companyId)
                ->where('coretax_export_batch_id', $locked->id)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && in_array($existing->status, PjapSubmission::IDEMPOTENT_STATUSES, true)) {
                return [$existing, true, $locked];
            }

            return [$this->markPending($locked, $config, $companyId, $userId, $idempotencyKey, $existing), false, $locked];
        });

        if ($alreadySubmitted) {
            return $submission;
        }

        try {
            // Kirim dengan batch yang sudah dikunci (bukan instance stale dari pemanggil).
            $result = $driver->submit($config, $locked, $idempotencyKey);
        } catch (ApiErrorException $exception) {
            // SSRF guard dkk. harus tetap tampil sebagai 422, bukan disamarkan menjadi status failed.
            // Namun baris submission WAJIB ditandai `failed` lebih dulu: `pending` idempoten akan
            // mengunci batch selamanya (retry setelah endpoint diperbaiki tidak akan pernah mengirim).
            $this->markSubmissionFailed($submission, $exception->errorCode, $exception->getMessage());

            throw $exception;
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

        // Defense-in-depth: persetujuan U6 bisa dicabut setelah batch selesai. Periksa ulang TaxRule
        // seluruh dokumen konstituen (termasuk agregat Digunggung) tepat sebelum kirim.
        $this->assertConstituentTaxRulesApproved($batch);
    }

    /**
     * Pastikan seluruh TaxRule yang dirujuk dokumen konstituen batch masih disetujui konsultan.
     * Bukti Potong PPh 21 payroll tidak memakai TaxRule (dihitung dari payroll), jadi dilewati.
     */
    private function assertConstituentTaxRulesApproved(CoretaxExportBatch $batch): void
    {
        if (in_array($batch->export_type, CoretaxExportTemplate::BUPOT21_TYPES, true)) {
            return;
        }

        $ruleIds = $this->constituentTaxRuleIds($batch);

        if ($ruleIds->isEmpty() || $ruleIds->contains(static fn (int $id): bool => $id <= 0)) {
            $this->failU6();
        }

        $unique = $ruleIds->unique()->values();

        $approvedCount = TaxRule::query()
            ->whereIn('id', $unique->all())
            ->whereNotNull('consultant_approved_at')
            ->count();

        if ($approvedCount !== $unique->count()) {
            $this->failU6();
        }
    }

    /**
     * @return Collection<int, int>
     */
    private function constituentTaxRuleIds(CoretaxExportBatch $batch): Collection
    {
        $type = (string) $batch->export_type;

        if (in_array($type, CoretaxExportTemplate::DIGUNGGUNG_TYPES, true)) {
            return $this->digunggungTaxRuleIds($batch);
        }

        if (in_array($type, [
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV,
        ], true)) {
            return WithholdingTaxSlip::query()
                ->where('coretax_export_batch_id', $batch->id)
                ->pluck('tax_rule_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values();
        }

        return $this->invoiceTaxRuleIds($batch);
    }

    /**
     * Faktur/nota retur konstituen batch memakai TaxDocumentLine cabang yang sama; nota retur tanpa
     * rincian sendiri mewarisi rincian faktur asal (selaras CoretaxBatchDatasetResolver).
     *
     * @return Collection<int, int>
     */
    private function invoiceTaxRuleIds(CoretaxExportBatch $batch): Collection
    {
        $invoices = TaxInvoice::query()
            ->with('replacedTaxInvoice')
            ->where('coretax_export_batch_id', $batch->id)
            ->get();

        $ruleIds = collect();

        foreach ($invoices as $invoice) {
            $ids = $this->invoiceLineTaxRuleIds($invoice);

            if ($ids->isEmpty() && $invoice->document_kind === TaxInvoice::KIND_NOTA_RETUR) {
                $replaced = $invoice->replacedTaxInvoice;

                if ($replaced instanceof TaxInvoice) {
                    $ids = $this->invoiceLineTaxRuleIds($replaced);
                }
            }

            // Faktur tanpa rincian ber-TaxRule = fail-closed.
            if ($ids->isEmpty()) {
                return collect([0]);
            }

            $ruleIds = $ruleIds->merge($ids);
        }

        return $ruleIds
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * @return Collection<int, int>
     */
    private function invoiceLineTaxRuleIds(TaxInvoice $invoice): Collection
    {
        return TaxDocumentLine::query()
            ->where('branch_id', $invoice->branch_id)
            ->where('taxable_type', (string) $invoice->source_type)
            ->where('taxable_id', (int) $invoice->source_id)
            ->where('is_withholding', false)
            ->pluck('tax_rule_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * Baris agregat Digunggung merujuk TaxRule lewat item pesanan POS; refund memakai TaxRule dari
     * item pesanan asal. Batch yang tidak punya pesanan/refund konstituen = fail-closed.
     *
     * Filter harus SELARAS dengan `CoretaxDigunggungDataset`: item 0.00 non-pajak (mis.
     * `tax_rule_id = null` pada item tanpa DPP/PPN) tidak pernah masuk agregat, jadi tidak boleh
     * membuat batch valid gagal dengan `422 tax.u6_review_required`. Refund header-only (tanpa
     * `PosRefundItem`) mewarisi aturan dari item pesanan asal seperti alokasi proporsional dataset.
     *
     * @return Collection<int, int>
     */
    private function digunggungTaxRuleIds(CoretaxExportBatch $batch): Collection
    {
        $orderRuleIds = PosOrderItem::query()
            ->whereIn('pos_order_id', PosOrder::query()
                ->where('coretax_export_batch_id', $batch->id)
                ->select('id'))
            ->where(fn ($query) => $query
                ->where('dpp_amount', '>', 0)
                ->orWhere('tax_amount', '>', 0))
            ->pluck('tax_rule_id')
            ->map(static fn ($id): int => (int) $id);

        $refundRuleIds = collect();

        $refunds = PosRefund::query()
            ->with(['order.items:id,pos_order_id,tax_rule_id,dpp_amount', 'items.orderItem:id,tax_rule_id'])
            ->where('coretax_export_batch_id', $batch->id)
            ->get();

        foreach ($refunds as $refund) {
            if ($refund->items->isNotEmpty()) {
                foreach ($refund->items as $item) {
                    $ruleId = (int) ($item->orderItem?->tax_rule_id ?? 0);
                    $dpp = (string) ($item->dpp_amount ?? '0');
                    $tax = (string) ($item->tax_amount ?? '0');

                    // Samakan dengan CoretaxDigunggungDataset::refundAllocations: buang hanya item
                    // retur 0.00 tanpa aturan; nonzero / ber-atribut tetap diperiksa (fail-closed).
                    if ($ruleId <= 0 && bccomp($dpp, '0.00', 2) <= 0 && bccomp($tax, '0.00', 2) <= 0) {
                        continue;
                    }

                    $refundRuleIds->push($ruleId);
                }

                continue;
            }

            // Retur header-only: aturan diambil dari item pesanan asal yang punya DPP positif.
            foreach ($refund->order?->items ?? [] as $item) {
                if (bccomp((string) ($item->dpp_amount ?? '0'), '0.00', 2) <= 0) {
                    continue;
                }

                $refundRuleIds->push((int) ($item->tax_rule_id ?? 0));
            }
        }

        return $orderRuleIds
            ->merge($refundRuleIds)
            ->unique()
            ->values();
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

    /**
     * Tandai submission `failed` saat driver melempar sebelum/ketika mengirim (mis. guard SSRF
     * send-time / DNS-rebinding). Tanpa ini baris tetap `pending` — yang termasuk status idempoten —
     * sehingga retry setelah admin memperbaiki endpoint akan dilewati dan batch terkunci selamanya.
     * Kolom `response_code`/`response_summary`/`submitted_at` dipakai karena skema tidak punya
     * `error_message`/`failed_at`.
     */
    private function markSubmissionFailed(PjapSubmission $submission, ?string $code, ?string $message): void
    {
        DB::transaction(function () use ($submission, $code, $message): void {
            $submission->forceFill([
                'status' => PjapSubmission::STATUS_FAILED,
                'response_code' => $code,
                'response_summary' => $message,
                'submitted_at' => $submission->submitted_at ?? now(),
            ])->save();
        });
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

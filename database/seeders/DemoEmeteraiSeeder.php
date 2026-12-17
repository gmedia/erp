<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CustomerInvoice;
use App\Models\DocumentStamp;
use App\Models\EmeteraiConfig;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\User;
use App\Support\ExportStorage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Data demo e-Meterai (T7B2-PR5, #1624).
 *
 * - Konfigurasi konektor perusahaan utama di-upsert nonaktif (`disabled`, `is_active = false`)
 *   dengan ambang wajib Rp5.000.000 dan bea meterai Rp10.000.
 * - Empat jejak `DocumentStamp` (draft, stamped, failed, voided) ditempelkan ke dokumen
 *   yang sudah ada (faktur pelanggan, pesanan pembelian, pesanan penjualan). Tidak ada
 *   faktur, tagihan, pesanan, atau jurnal baru sehingga invarian data demo tetap terjaga.
 * - Idempoten lewat kunci idempotensi deterministik dan berkas PDF kecil di disk privat.
 */
class DemoEmeteraiSeeder extends Seeder
{
    private const THRESHOLD_IDR = '5000000.0000';

    private const DUTY_IDR = '10000.0000';

    private const STAMPED_SERIAL = 'SN-EMTR-2026-000184';

    private const VOIDED_SERIAL = 'SN-EMTR-2026-000157';

    public function run(): void
    {
        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first();
        $branch = Branch::query()
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->orderBy('id')
            ->first()
            ?? Branch::query()->orderBy('id')->first();

        if ($company === null || $branch === null) {
            return;
        }

        $adminId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        DB::transaction(function () use ($company, $branch, $adminId): void {
            EmeteraiConfig::query()->updateOrCreate(
                ['company_id' => $company->id],
                [
                    'driver' => EmeteraiConfig::DRIVER_DISABLED,
                    'threshold_amount_idr' => self::THRESHOLD_IDR,
                    'stamp_duty_amount_idr' => self::DUTY_IDR,
                    'auto_post_journal' => false,
                    'is_active' => false,
                ],
            );

            $documents = $this->selectDocuments((int) $company->id, (int) $branch->id);
            $diskName = ExportStorage::privateDiskName();
            $storage = Storage::disk($diskName);

            foreach ($documents as $stage => $document) {
                if ($document === null) {
                    continue;
                }

                $this->upsertStamp(
                    $stage,
                    $document,
                    (int) $company->id,
                    (int) $branch->id,
                    $adminId === null ? null : (int) $adminId,
                    $diskName,
                    $storage,
                );
            }
        });
    }

    /**
     * @return array{draft: CustomerInvoice|null, stamped: CustomerInvoice|null, failed: PurchaseOrder|null, voided: SalesOrder|null}
     */
    private function selectDocuments(int $companyId, int $branchId): array
    {
        $invoiceQuery = fn () => CustomerInvoice::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->whereIn('status', ['sent', 'partially_paid', 'overdue', 'paid'])
            ->orderByDesc('id');

        $stamped = $invoiceQuery()
            ->whereRaw('grand_total * exchange_rate > ?', [self::THRESHOLD_IDR])
            ->first()
            ?? $invoiceQuery()->first();

        $draft = $invoiceQuery()
            ->when($stamped !== null, fn ($query) => $query->where('id', '!=', $stamped->id))
            ->whereRaw('grand_total * exchange_rate <= ?', [self::THRESHOLD_IDR])
            ->first()
            ?? $invoiceQuery()
                ->when($stamped !== null, fn ($query) => $query->where('id', '!=', $stamped->id))
                ->first();

        $failedQuery = fn () => PurchaseOrder::query()
            ->where('company_id', $companyId)
            ->whereHas('warehouse', fn ($query) => $query->where('branch_id', $branchId))
            ->orderByDesc('id');

        $failed = $failedQuery()
            ->whereRaw('grand_total * exchange_rate > ?', [self::THRESHOLD_IDR])
            ->first()
            ?? $failedQuery()->first();

        $voided = SalesOrder::query()
            ->where('company_id', $companyId)
            ->where('branch_id', $branchId)
            ->where('status', 'cancelled')
            ->orderByDesc('id')
            ->first()
            ?? SalesOrder::query()
                ->where('company_id', $companyId)
                ->where('branch_id', $branchId)
                ->orderByDesc('id')
                ->first();

        return [
            'draft' => $draft,
            'stamped' => $stamped,
            'failed' => $failed,
            'voided' => $voided,
        ];
    }

    private function upsertStamp(
        string $stage,
        Model $document,
        int $companyId,
        int $branchId,
        ?int $adminId,
        string $diskName,
        Filesystem $storage,
    ): void {
        $isStampedStage = in_array($stage, [DocumentStamp::STATUS_STAMPED, DocumentStamp::STATUS_VOIDED], true);
        $number = $this->documentNumber($document);
        $date = Carbon::parse($this->documentDate($document));
        $nominal = $this->nominalIdr($document);
        $sourcePath = sprintf('emeterai/demo/%d/%s-source.pdf', $companyId, $stage);
        $stampedPath = sprintf('emeterai/demo/%d/%s-stamped.pdf', $companyId, $stage);
        $sourceBytes = $this->pdfBytes('source');
        $stampedBytes = $this->pdfBytes('stamped');

        if (! $storage->exists($sourcePath)) {
            $storage->put($sourcePath, $sourceBytes);
        }

        if ($isStampedStage && ! $storage->exists($stampedPath)) {
            $storage->put($stampedPath, $stampedBytes);
        }

        $serial = match ($stage) {
            DocumentStamp::STATUS_STAMPED => self::STAMPED_SERIAL,
            DocumentStamp::STATUS_VOIDED => self::VOIDED_SERIAL,
            default => null,
        };

        DocumentStamp::query()->updateOrCreate(
            ['idempotency_key' => sprintf('demo-emeterai-%d-%s', $companyId, $stage)],
            [
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'stampable_type' => $document::class,
                'stampable_id' => (int) $document->getKey(),
                'document_number' => $number,
                'document_date' => $date->toDateString(),
                'nominal_amount_idr' => $nominal,
                'stamp_duty_amount_idr' => self::DUTY_IDR,
                'is_mandatory_by_threshold' => bccomp($nominal, self::THRESHOLD_IDR, 4) > 0,
                'status' => $stage,
                'accounting_status' => DocumentStamp::ACCOUNTING_NOT_APPLICABLE,
                'serial_number' => $serial,
                'provider_reference' => $serial !== null ? 'PERURI-EMTR-' . substr($serial, 8) : null,
                'source_pdf_disk' => $diskName,
                'source_pdf_path' => $sourcePath,
                'source_pdf_sha256' => hash('sha256', $sourceBytes),
                'stamped_pdf_disk' => $isStampedStage ? $diskName : null,
                'stamped_pdf_path' => $isStampedStage ? $stampedPath : null,
                'stamped_pdf_sha256' => $isStampedStage ? hash('sha256', $stampedBytes) : null,
                'response_code' => match ($stage) {
                    DocumentStamp::STATUS_STAMPED, DocumentStamp::STATUS_VOIDED => '00',
                    DocumentStamp::STATUS_FAILED => '503',
                    default => null,
                },
                'error_message' => $stage === DocumentStamp::STATUS_FAILED
                    ? 'Gateway e-Meterai tidak merespons dalam batas waktu.'
                    : null,
                'stamped_by_user_id' => $isStampedStage ? $adminId : null,
                'stamped_at' => $isStampedStage ? $date->copy()->addDay()->setTime(9, 30) : null,
                'voided_at' => $stage === DocumentStamp::STATUS_VOIDED ? $date->copy()->addDays(2)->setTime(10, 15) : null,
                'void_reason' => $stage === DocumentStamp::STATUS_VOIDED
                    ? 'Pembatalan dokumen karena pembatalan pesanan pelanggan.'
                    : null,
            ],
        );
    }

    private function documentNumber(Model $document): string
    {
        return match (true) {
            $document instanceof CustomerInvoice => (string) $document->invoice_number,
            $document instanceof PurchaseOrder => (string) $document->po_number,
            $document instanceof SalesOrder => (string) $document->order_number,
            default => 'DOC-' . $document->getKey(),
        };
    }

    private function documentDate(Model $document): string
    {
        $date = match (true) {
            $document instanceof CustomerInvoice => $document->invoice_date,
            $document instanceof PurchaseOrder, $document instanceof SalesOrder => $document->order_date,
            default => now(),
        };

        return Carbon::parse($date)->toDateString();
    }

    private function nominalIdr(Model $document): string
    {
        $rate = trim((string) ($document->getAttribute('exchange_rate') ?? '1'));

        return bcmul((string) $document->getAttribute('grand_total'), $rate !== '' ? $rate : '1', 4);
    }

    private function pdfBytes(string $kind): string
    {
        return "%PDF-1.7\n% e-Meterai {$kind} document\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    }
}

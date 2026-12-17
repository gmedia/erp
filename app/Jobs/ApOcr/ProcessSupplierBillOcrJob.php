<?php

namespace App\Jobs\ApOcr;

use App\Exceptions\ApiErrorException;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBillOcrJob;
use App\Services\ApOcr\ApOcrDocumentBombGuard;
use App\Services\ApOcr\ApOcrManager;
use App\Services\ApOcr\OcrExtractionSanitizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Job antrean ekstraksi AP OCR (T8A-PR3b, #1650).
 *
 * Alur fail-closed:
 * 1. Guard bom dokumen membaca berkas dari disk privat sebelum decode;
 * 2. Driver OCR mengekstrak dan sanitizer membuang field tidak tepercaya;
 * 3. Pencocokan pemasok/PO murni PHP dan dibatasi `company_id` (serta cabang PO);
 * 4. Kegagalan domain selalu menandai baris `failed` + `processed_at` agar tidak
 *    ada job yang tertahan di `queued`/`processing`.
 */
class ProcessSupplierBillOcrJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 90;

    public function __construct(public readonly int $ocrJobId) {}

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('ap-ocr-job:' . $this->ocrJobId)];
    }

    public function handle(
        ApOcrDocumentBombGuard $guard,
        ApOcrManager $manager,
        OcrExtractionSanitizer $sanitizer,
    ): void {
        $job = SupplierBillOcrJob::query()->find($this->ocrJobId);

        if ($job === null || in_array($job->status, ['completed', 'applied'], true)) {
            return;
        }

        $job->update([
            'status' => SupplierBillOcrJob::STATUS_PROCESSING,
            'error_code' => null,
            'error_message' => null,
        ]);

        try {
            $bytes = $guard->readSafeSource($job->source_disk, $job->source_path, $job->source_mime_type);
            $payload = $manager->driver($job->driver)->extract(
                $bytes,
                $job->source_mime_type,
                $job->source_original_name,
            );
            $payload = $sanitizer->sanitize($payload);
            $matchedSupplierId = $this->matchSupplier((int) $job->company_id, $payload);
            $poHint = $this->matchPurchaseOrder((int) $job->company_id, (int) $job->branch_id, $matchedSupplierId, $payload);

            if ($poHint !== null) {
                $payload['matched_purchase_order_id'] = $poHint['id'];
                $payload['po_number'] = $poHint['po_number'];
            }

            $job->update([
                'status' => 'completed',
                'extracted_payload_json' => $payload,
                'matched_supplier_id' => $matchedSupplierId,
                'confidence_score' => $this->confidenceScore($payload),
                'processed_at' => now(),
                'error_code' => null,
                'error_message' => null,
            ]);
        } catch (ApiErrorException $exception) {
            $this->markFailed($job, $exception->errorCode, $exception->getMessage());
        } catch (Throwable $exception) {
            Log::warning('ap_ocr.job_failed', [
                'ocr_job_id' => $job->id,
                'exception' => $exception::class,
            ]);

            $this->markFailed($job, 'ap_ocr.processing_failed', __('ap_ocr.processing_failed'));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function matchSupplier(int $companyId, array $payload): ?int
    {
        $suppliers = Supplier::query()
            ->where('company_id', $companyId)
            ->get(['id', 'name', 'npwp_16', 'nitku_22', 'pkp_number']);

        if ($suppliers->isEmpty()) {
            return null;
        }

        $taxDigits = $this->digitsOnly($payload['supplier_tax_id'] ?? $payload['npwp_hint'] ?? null);

        if (strlen($taxDigits) >= 10) {
            $taxMatches = $suppliers->filter(function (Supplier $supplier) use ($taxDigits): bool {
                foreach (['npwp_16', 'nitku_22', 'supplier_tax_id'] as $attribute) {
                    if ($this->digitsOnly($supplier->getAttribute($attribute)) === $taxDigits) {
                        return true;
                    }
                }

                return false;
            });

            if ($taxMatches->count() === 1) {
                return (int) $taxMatches->first()->id;
            }

            if ($taxMatches->count() > 1) {
                return null;
            }
        }

        $code = trim((string) ($payload['supplier_code'] ?? ''));

        if ($code !== '') {
            $codeMatches = $suppliers->filter(
                static fn (Supplier $supplier): bool => strcasecmp(
                    trim((string) $supplier->getAttribute('supplier_code')),
                    $code,
                ) === 0,
            );

            return $codeMatches->count() === 1 ? (int) $codeMatches->first()->id : null;
        }

        $name = trim((string) ($payload['vendor_name'] ?? ''));

        if ($name === '') {
            return null;
        }

        $nameMatches = $suppliers->filter(
            static fn (Supplier $supplier): bool => trim((string) $supplier->name) === $name,
        );

        return $nameMatches->count() === 1 ? (int) $nameMatches->first()->id : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{id: int, po_number: string}|null
     */
    private function matchPurchaseOrder(int $companyId, int $branchId, ?int $supplierId, array $payload): ?array
    {
        $poNumber = trim((string) ($payload['po_number'] ?? $payload['purchase_order_number'] ?? ''));

        if ($poNumber === '') {
            return null;
        }

        $query = PurchaseOrder::query()
            ->where('company_id', $companyId)
            ->where('po_number', $poNumber)
            ->whereIn('status', ['confirmed', 'partially_received'])
            ->whereHas('warehouse', static fn ($warehouse) => $warehouse->where('branch_id', $branchId));

        if ($supplierId !== null) {
            $query->where('supplier_id', $supplierId);
        }

        $matches = $query->get(['id', 'po_number']);

        if ($matches->count() !== 1) {
            return null;
        }

        $purchaseOrder = $matches->first();

        return [
            'id' => (int) $purchaseOrder->id,
            'po_number' => (string) $purchaseOrder->po_number,
        ];
    }

    private function digitsOnly(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return preg_replace('/\D+/', '', (string) $value) ?? '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function confidenceScore(array $payload): string
    {
        $fields = [
            'vendor_name',
            'npwp_hint',
            'supplier_invoice_number',
            'invoice_date',
            'due_date',
            'currency',
            'subtotal',
            'tax_amount',
            'total',
        ];
        $filled = 0;

        foreach ($fields as $field) {
            $value = $payload[$field] ?? null;

            if ($value !== null && $value !== '') {
                $filled++;
            }
        }

        if (! empty($payload['line_items'])) {
            $filled++;
        }

        return bcdiv((string) $filled, '10', 4);
    }

    private function markFailed(SupplierBillOcrJob $job, string $errorCode, string $errorMessage): void
    {
        $job->update([
            'status' => SupplierBillOcrJob::STATUS_FAILED,
            'error_code' => Str::limit($errorCode, 80, ''),
            'error_message' => Str::limit($errorMessage, 500, ''),
            'processed_at' => now(),
        ]);
    }
}

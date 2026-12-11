<?php

namespace App\Http\Controllers;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\ApDisbursementBatches\StoreApDisbursementBatchRequest;
use App\Http\Resources\ApDisbursementBatches\ApDisbursementBatchResource;
use App\Models\ApDisbursementBatch;
use App\Models\ApDisbursementBatchItem;
use App\Models\ApPayment;
use App\Services\Banking\BankDisbursementExportManager;
use App\Support\Database\TransactionRetrier;
use App\Support\ExportStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ekspor instruksi pembayaran massal AP ke bank (Bank Host-to-Host, T5B-PR10 #1302).
 *
 * Alur maker-checker: maker membuat batch `draft` dari ApPayment `confirmed` yang seragam
 * (perusahaan, mata uang, akun bank sumber) -> checker lain menyetujui (`approved`) ->
 * ekspor menghasilkan berkas instruksi di disk privat + checksum SHA-256 (`exported`).
 * Self-approval ditolak 403 `banking.h2h_self_approval_forbidden` (segregation of duties).
 */
class ApDisbursementBatchController extends Controller
{
    use ResolvesCompanyScope;

    public function store(
        StoreApDisbursementBatchRequest $request,
        GenerateDefaultDocumentNumberAction $numbers,
        BankDisbursementExportManager $manager,
    ): JsonResponse {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $preparedByUserId = (int) $request->user()->id;
        $sourceBankAccountId = (int) $validated['source_bank_account_id'];
        $driverKey = (string) ($validated['export_driver'] ?? ApDisbursementBatch::DRIVER_STANDARD_CORPORATE_CSV);

        if (! $manager->has($driverKey)) {
            throw ApiErrorException::translated(
                422,
                'banking.h2h_driver_not_registered',
                'banking.h2h_driver_not_registered',
                ['driver' => $driverKey],
            );
        }

        $itemsByPaymentId = collect($validated['items'])
            ->keyBy(fn (array $item): int => (int) $item['ap_payment_id']);
        $paymentIds = $itemsByPaymentId->keys()->map(fn ($id): int => (int) $id)->values()->all();

        $batch = TransactionRetrier::run(function () use (
            $companyId,
            $driverKey,
            $itemsByPaymentId,
            $numbers,
            $paymentIds,
            $preparedByUserId,
            $sourceBankAccountId,
        ): ApDisbursementBatch {
            // Kunci baris pembayaran agar dua pembuatan batch paralel tidak memasukkan pembayaran yang sama.
            $payments = ApPayment::query()
                ->whereIn('id', $paymentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($payments->count() !== count($paymentIds)) {
                throw ValidationException::withMessages(['items' => __('banking.h2h_payment_not_found')]);
            }

            $defaultCompanyId = $this->companyScopeResolver()->defaultCompanyId();
            $currency = null;
            $totalAmount = '0.00';

            foreach ($payments as $payment) {
                $paymentCompanyId = $payment->company_id !== null
                    ? (int) $payment->company_id
                    : (int) $defaultCompanyId;

                if ($paymentCompanyId !== $companyId) {
                    throw ValidationException::withMessages(['items' => __('banking.h2h_payment_company_mismatch')]);
                }

                if ($payment->status !== 'confirmed') {
                    throw ValidationException::withMessages(['items' => __('banking.h2h_payment_not_confirmed')]);
                }

                if ((int) $payment->bank_account_id !== $sourceBankAccountId) {
                    throw ValidationException::withMessages(['items' => __('banking.h2h_payment_account_mismatch')]);
                }

                $paymentCurrency = strtoupper((string) $payment->currency);

                if ($currency === null) {
                    $currency = $paymentCurrency;
                } elseif ($paymentCurrency !== $currency) {
                    throw ValidationException::withMessages(['items' => __('banking.h2h_payment_currency_mismatch')]);
                }

                $amount = $this->normalizeAmount($payment->total_amount);

                if (bccomp($amount, '0', 2) !== 1) {
                    throw ValidationException::withMessages(['items' => __('banking.h2h_payment_amount_invalid')]);
                }

                $totalAmount = bcadd($totalAmount, $amount, 2);
            }

            $alreadyBatched = ApDisbursementBatchItem::query()
                ->whereIn('ap_payment_id', $paymentIds)
                ->whereHas('batch', fn ($query) => $query->whereIn('status', ApDisbursementBatch::ACTIVE_STATUSES))
                ->pluck('ap_payment_id')
                ->all();

            if ($alreadyBatched !== []) {
                throw ValidationException::withMessages(['items' => __('banking.h2h_payment_already_batched')]);
            }

            $batch = ApDisbursementBatch::query()->create([
                'company_id' => $companyId,
                'batch_number' => $numbers->execute(
                    documentType: 'ap_disbursement_batch',
                    prefix: 'H2H',
                    branchId: null,
                    date: Carbon::now(),
                    companyId: $companyId,
                ),
                'source_bank_account_id' => $sourceBankAccountId,
                'export_driver' => $driverKey,
                'currency' => $currency ?? 'IDR',
                'payments_count' => $payments->count(),
                'total_amount' => $totalAmount,
                'status' => ApDisbursementBatch::STATUS_DRAFT,
                'prepared_by_user_id' => $preparedByUserId,
            ]);

            foreach ($payments as $payment) {
                $payload = $itemsByPaymentId->get($payment->id);

                $batch->items()->create([
                    'ap_payment_id' => $payment->id,
                    'beneficiary_name' => (string) $payload['beneficiary_name'],
                    'beneficiary_bank_code' => $payload['beneficiary_bank_code'] ?? null,
                    'beneficiary_account_number' => (string) $payload['beneficiary_account_number'],
                    'amount' => $this->normalizeAmount($payment->total_amount),
                    'reference_note' => $payload['reference_note'] ?? null,
                ]);
            }

            return $batch;
        });

        return (new ApDisbursementBatchResource($batch->load(['items', 'sourceBankAccount'])))
            ->response()
            ->setStatusCode(201);
    }

    public function approve(Request $request, ApDisbursementBatch $apDisbursementBatch): JsonResponse
    {
        $approverId = (int) $request->user()->id;

        $batch = DB::transaction(function () use ($apDisbursementBatch, $approverId): ApDisbursementBatch {
            $batch = ApDisbursementBatch::query()
                ->whereKey($apDisbursementBatch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($batch->status !== ApDisbursementBatch::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'banking.h2h_batch_not_draft', 'banking.h2h_batch_not_draft');
            }

            // Maker-checker: pembuat batch tidak boleh menyetujui batch-nya sendiri.
            if ((int) $batch->prepared_by_user_id === $approverId) {
                throw ApiErrorException::translated(
                    403,
                    'banking.h2h_self_approval_forbidden',
                    'banking.h2h_self_approval_forbidden',
                );
            }

            $batch->forceFill([
                'status' => ApDisbursementBatch::STATUS_APPROVED,
                'approved_by_user_id' => $approverId,
                'approved_at' => now(),
            ])->save();

            return $batch;
        });

        return (new ApDisbursementBatchResource($batch->load(['items', 'sourceBankAccount'])))->response();
    }

    public function export(
        ApDisbursementBatch $apDisbursementBatch,
        BankDisbursementExportManager $manager,
    ): JsonResponse {
        $driver = $manager->driver($apDisbursementBatch->export_driver);

        $batch = DB::transaction(function () use ($apDisbursementBatch, $driver): ApDisbursementBatch {
            $batch = ApDisbursementBatch::query()
                ->whereKey($apDisbursementBatch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($batch->status !== ApDisbursementBatch::STATUS_APPROVED) {
                throw ApiErrorException::translated(422, 'banking.h2h_batch_not_approved', 'banking.h2h_batch_not_approved');
            }

            $batch->load(['items.apPayment']);

            $content = $driver->build($batch, $batch->items);
            $sha256 = hash('sha256', $content);
            $folder = trim((string) config('bank-disbursements.storage_folder', 'bank-disbursements'), '/');
            $path = $folder . '/' . $batch->company_id . '/' . $batch->batch_number . '.' . $driver->fileExtension();

            // Berkas instruksi berisi rekening & nominal sensitif: hanya disk privat.
            Storage::disk(ExportStorage::privateDiskName())->put($path, $content);

            $batch->forceFill([
                'status' => ApDisbursementBatch::STATUS_EXPORTED,
                'file_path' => $path,
                'file_sha256' => $sha256,
                'exported_at' => now(),
            ])->save();

            return $batch;
        });

        return (new ApDisbursementBatchResource($batch->load(['items', 'sourceBankAccount'])))->response();
    }

    public function download(
        ApDisbursementBatch $apDisbursementBatch,
        BankDisbursementExportManager $manager,
    ): StreamedResponse {
        if (
            $apDisbursementBatch->status !== ApDisbursementBatch::STATUS_EXPORTED
            || $apDisbursementBatch->file_path === null
        ) {
            throw ApiErrorException::translated(422, 'banking.h2h_batch_not_exported', 'banking.h2h_batch_not_exported');
        }

        $disk = Storage::disk(ExportStorage::privateDiskName());

        if (! $disk->exists($apDisbursementBatch->file_path)) {
            throw ApiErrorException::translated(422, 'banking.h2h_file_missing', 'banking.h2h_file_missing');
        }

        $extension = 'csv';
        $mimeType = 'text/csv';

        if ($manager->has($apDisbursementBatch->export_driver)) {
            $driver = $manager->driver($apDisbursementBatch->export_driver);
            $extension = $driver->fileExtension();
            $mimeType = $driver->mimeType();
        }

        $safeName = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $apDisbursementBatch->batch_number);
        $path = $apDisbursementBatch->file_path;

        return response()->streamDownload(
            function () use ($disk, $path): void {
                $stream = $disk->readStream($path);

                if (! is_resource($stream)) {
                    return;
                }

                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            $safeName . '.' . $extension,
            [
                'Content-Type' => $mimeType,
                'X-Checksum-SHA256' => (string) $apDisbursementBatch->file_sha256,
            ],
            'attachment',
        );
    }

    public function cancel(ApDisbursementBatch $apDisbursementBatch): JsonResponse
    {
        $batch = DB::transaction(function () use ($apDisbursementBatch): ApDisbursementBatch {
            $batch = ApDisbursementBatch::query()
                ->whereKey($apDisbursementBatch->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($batch->status, [ApDisbursementBatch::STATUS_DRAFT, ApDisbursementBatch::STATUS_APPROVED], true)) {
                throw ApiErrorException::translated(
                    422,
                    'banking.h2h_batch_not_cancellable',
                    'banking.h2h_batch_not_cancellable',
                );
            }

            // Status cancelled otomatis melepas ApPayment untuk dibatch ulang.
            $batch->forceFill(['status' => ApDisbursementBatch::STATUS_CANCELLED])->save();

            return $batch;
        });

        return (new ApDisbursementBatchResource($batch->load(['items', 'sourceBankAccount'])))->response();
    }

    /**
     * Batch perusahaan lain selalu 404 (anti-IDOR ULID), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Normalisasi nominal dengan BCMath murni (tanpa cast float).
     * PHP 8.4: nilai `''` (string kosong) dijaga eksplisit sebelum bcadd.
     */
    private function normalizeAmount(mixed $value): string
    {
        $amount = $value === null ? '' : (string) $value;

        return bcadd($amount === '' ? '0' : $amount, '0', 2);
    }
}

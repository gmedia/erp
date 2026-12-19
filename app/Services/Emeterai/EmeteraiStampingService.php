<?php

namespace App\Services\Emeterai;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\CustomerInvoice;
use App\Models\DocumentStamp;
use App\Models\DocumentStampJournal;
use App\Models\EmeteraiConfig;
use App\Models\FiscalYear;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Services\Webhooks\ValidatedWebhookTarget;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Mesin e-Meterai fail-closed (UU Bea Meterai No. 10/2020, T7B2-PR4, #1623).
 *
 * - Ambang wajib meterai Pasal 3(2)(g): nominal IDR > threshold (strict `>`), termasuk konversi
 *   valas via `exchange_rate`; pemeteraian sukarela di bawah ambang tetap diizinkan.
 * - Konektor default nonaktif. Sebelum panggilan HTTPS berbayar, akun prepaid/expense dan
 *   periode fiskal divalidasi lebih dulu agar kuota Rp10.000 tidak terbuang saat posting gagal.
 * - PDF sumber dan PDF hasil meterai melewati `PdfStampSanitizer` (struktur, ukuran, token aktif).
 * - Jurnal GL statutori hanya dicatat bila `auto_post_journal` aktif dan ditautkan lewat
 *   `document_stamp_journals` (`book_code = STATUTORY`, tanpa FK jurnal tunggal di dokumen).
 */
class EmeteraiStampingService
{
    public const PURPOSE = 'emeterai_source_pdf';

    /**
     * @var array<string, class-string<Model>>
     */
    public const STAMPABLE_TYPES = [
        'customer_invoice' => CustomerInvoice::class,
        'purchase_order' => PurchaseOrder::class,
        'sales_order' => SalesOrder::class,
        'ar_receipt' => ArReceipt::class,
    ];

    private const DEFAULT_THRESHOLD_IDR = '5000000.0000';

    public function __construct(
        private readonly PromoteChunkedUploadAction $promoteUpload,
        private readonly WebhookUrlValidator $urlValidator,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ReverseDocumentJournalAction $reverseDocumentJournal,
        private readonly AssertPeriodOpenForPostingAction $assertPeriodOpen,
        private readonly PdfStampSanitizer $sanitizer,
    ) {}

    public function configFor(int $companyId): ?EmeteraiConfig
    {
        return EmeteraiConfig::query()->where('company_id', $companyId)->first();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateConfig(int $companyId, array $data): EmeteraiConfig
    {
        return DB::transaction(function () use ($companyId, $data): EmeteraiConfig {
            $config = EmeteraiConfig::query()
                ->where('company_id', $companyId)
                ->lockForUpdate()
                ->first()
                ?? new EmeteraiConfig(['company_id' => $companyId]);

            $driver = array_key_exists('driver', $data)
                ? (string) $data['driver']
                : (string) ($config->driver ?? EmeteraiConfig::DRIVER_DISABLED);
            $endpoint = array_key_exists('endpoint_url', $data)
                ? trim((string) ($data['endpoint_url'] ?? ''))
                : trim((string) ($config->endpoint_url ?? ''));
            $isActive = array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : (bool) ($config->is_active ?? false);

            if ($driver === EmeteraiConfig::DRIVER_GENERIC_HTTPS && $isActive && $endpoint === '') {
                throw ApiErrorException::translated(422, 'emeterai.endpoint_missing', 'emeterai.endpoint_missing');
            }

            if ($endpoint !== '') {
                $this->urlValidator->validate($endpoint);
            }

            $config->fill([
                'driver' => $driver,
                'endpoint_url' => $endpoint !== '' ? $endpoint : null,
                'client_id' => array_key_exists('client_id', $data)
                    ? $this->nullableString($data['client_id'])
                    : $config->client_id,
                'threshold_amount_idr' => array_key_exists('threshold_amount_idr', $data)
                    ? bcadd((string) $data['threshold_amount_idr'], '0', 4)
                    : ($config->threshold_amount_idr ?? self::DEFAULT_THRESHOLD_IDR),
                'stamp_duty_amount_idr' => array_key_exists('stamp_duty_amount_idr', $data)
                    ? bcadd((string) $data['stamp_duty_amount_idr'], '0', 4)
                    : ($config->stamp_duty_amount_idr ?? '10000.0000'),
                'auto_post_journal' => array_key_exists('auto_post_journal', $data)
                    ? (bool) $data['auto_post_journal']
                    : (bool) ($config->auto_post_journal ?? false),
                'prepaid_account_id' => array_key_exists('prepaid_account_id', $data)
                    ? $this->nullableInt($data['prepaid_account_id'])
                    : $config->prepaid_account_id,
                'expense_account_id' => array_key_exists('expense_account_id', $data)
                    ? $this->nullableInt($data['expense_account_id'])
                    : $config->expense_account_id,
                'is_active' => $isActive,
            ]);

            if (array_key_exists('api_key', $data) && is_string($data['api_key']) && trim($data['api_key']) !== '') {
                $config->api_key_encrypted = trim($data['api_key']);
            }

            $config->save();

            return $config->refresh();
        });
    }

    /**
     * Daftar dokumen belum dimeterai beserta flag wajib-meterai berdasarkan ambang Pasal 3(2)(g).
     *
     * @return list<array<string, mixed>>
     */
    public function eligibleDocuments(int $companyId, ?int $branchId, ?string $type = null): array
    {
        $threshold = (string) ($this->configFor($companyId)->threshold_amount_idr ?? self::DEFAULT_THRESHOLD_IDR);
        $types = self::STAMPABLE_TYPES;

        if ($type !== null && trim($type) !== '') {
            $class = $this->normalizeStampableType($type);

            if ($class === null) {
                throw ApiErrorException::translated(422, 'emeterai.document_ineligible', 'emeterai.document_ineligible');
            }

            $types = array_filter($types, static fn (string $candidate): bool => $candidate === $class);
        }

        $items = [];

        foreach ($types as $key => $class) {
            $query = $class::query()->orderByDesc('id');
            CompanyQueryScope::applyColumn($query, $query->getModel()->qualifyColumn('company_id'), $companyId);

            if ($branchId !== null) {
                if ($class === PurchaseOrder::class) {
                    $query->whereHas('warehouse', fn ($warehouse) => $warehouse->where('branch_id', $branchId));
                } else {
                    $query->where('branch_id', $branchId);
                }
            }

            $query->whereNotIn('id', DocumentStamp::query()
                ->select('stampable_id')
                ->where('company_id', $companyId)
                ->where('stampable_type', $class)
                ->whereIn('status', [DocumentStamp::STATUS_DRAFT, DocumentStamp::STATUS_STAMPED]));

            foreach ($query->limit(100)->get() as $document) {
                $nominalIdr = $this->nominalIdr($document);

                $items[] = [
                    'document_type' => $key,
                    'stampable_type' => $class,
                    'stampable_id' => (int) $document->getKey(),
                    'ulid' => $document->getAttribute('ulid'),
                    'document_number' => $this->documentNumber($document),
                    'document_date' => $this->documentDate($document),
                    'nominal_amount_idr' => $nominalIdr,
                    'is_mandatory_by_threshold' => bccomp($nominalIdr, $threshold, 4) > 0,
                ];
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function stamp(array $data, int $companyId, ?int $allowedBranchId, ?int $actorId): DocumentStamp
    {
        $config = $this->requireEnabledConfig($companyId);

        $clientKey = isset($data['idempotency_key']) && is_string($data['idempotency_key']) && trim($data['idempotency_key']) !== ''
            ? trim($data['idempotency_key'])
            : null;

        if ($clientKey !== null) {
            $existing = DocumentStamp::query()->where('idempotency_key', $clientKey)->first();

            if ($existing !== null) {
                if ((int) $existing->company_id !== $companyId) {
                    throw ApiErrorException::translated(422, 'emeterai.idempotency_conflict', 'emeterai.idempotency_conflict');
                }

                if ($allowedBranchId !== null && (int) $existing->branch_id !== $allowedBranchId) {
                    throw new NotFoundHttpException;
                }

                return $existing->load('journals.journalEntry');
            }
        }

        $type = $this->normalizeStampableType((string) ($data['stampable_type'] ?? ''));

        if ($type === null) {
            throw ApiErrorException::translated(422, 'emeterai.document_ineligible', 'emeterai.document_ineligible');
        }

        $document = $type::query()->whereKey((int) ($data['stampable_id'] ?? 0))->first();

        if ($document === null || $this->documentCompanyId($document) !== $companyId) {
            throw ApiErrorException::translated(422, 'emeterai.document_ineligible', 'emeterai.document_ineligible');
        }

        $branchId = $this->documentBranchId($document);

        if ($branchId === null) {
            throw ApiErrorException::translated(422, 'emeterai.branch_required', 'emeterai.branch_required');
        }

        if ($allowedBranchId !== null && $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }

        $requestedBranchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

        if ($requestedBranchId !== null && $requestedBranchId !== $branchId) {
            throw ApiErrorException::translated(422, 'emeterai.document_ineligible', 'emeterai.document_ineligible');
        }

        $documentDate = $this->documentDate($document);
        $endpoint = trim((string) ($config->endpoint_url ?? ''));

        if ($endpoint === '') {
            throw ApiErrorException::translated(422, 'emeterai.endpoint_missing', 'emeterai.endpoint_missing');
        }

        // Pre-flight sebelum panggilan berbayar: akun & periode harus valid agar kuota
        // Rp10.000 tidak terpakai saat posting jurnal pasti gagal.
        if ((bool) $config->auto_post_journal) {
            $this->assertAccountingPreflight($config, $documentDate, $companyId, $branchId);
        }

        // Guard SSRF + DNS rebinding diulang tepat sebelum panggilan keluar.
        $target = $this->urlValidator->validate($endpoint);

        $idempotencyKey = $clientKey ?? (string) Str::ulid();
        $sourceDisk = PromoteChunkedUploadAction::diskFor(self::PURPOSE);

        /** @var array{stamp: DocumentStamp, source: string, document: Model} $promoted */
        $promoted = DB::transaction(function () use ($data, $config, $document, $type, $allowedBranchId, $companyId, $idempotencyKey, $sourceDisk): array {
            /** @var Model|null $lockedDocument */
            $lockedDocument = $type::query()->whereKey((int) $document->getKey())->lockForUpdate()->first();

            if ($lockedDocument === null || $this->documentCompanyId($lockedDocument) !== $companyId) {
                throw ApiErrorException::translated(422, 'emeterai.document_ineligible', 'emeterai.document_ineligible');
            }

            $lockedBranchId = $this->documentBranchId($lockedDocument);

            if ($lockedBranchId === null) {
                throw ApiErrorException::translated(422, 'emeterai.branch_required', 'emeterai.branch_required');
            }

            if ($allowedBranchId !== null && $lockedBranchId !== $allowedBranchId) {
                throw new NotFoundHttpException;
            }

            $alreadyStamped = DocumentStamp::query()
                ->where('company_id', $companyId)
                ->where('stampable_type', $type)
                ->where('stampable_id', (int) $lockedDocument->getKey())
                ->whereIn('status', [DocumentStamp::STATUS_DRAFT, DocumentStamp::STATUS_STAMPED])
                ->exists();

            if ($alreadyStamped) {
                throw ApiErrorException::translated(422, 'emeterai.document_ineligible', 'emeterai.document_ineligible');
            }

            $lockedDate = $this->documentDate($lockedDocument);
            $lockedNominal = $this->nominalIdr($lockedDocument);
            $lockedMandatory = bccomp($lockedNominal, (string) $config->threshold_amount_idr, 4) > 0;

            $sourcePath = $this->promoteUpload->execute((string) ($data['upload_id'] ?? ''), self::PURPOSE);
            $sourceContent = Storage::disk($sourceDisk)->get($sourcePath);

            if (! is_string($sourceContent)) {
                throw ApiErrorException::translated(422, 'emeterai.unsafe_pdf_content', 'emeterai.unsafe_pdf_content');
            }

            $this->sanitizer->assertSafeSourcePdf($sourceContent);

            $stamp = DocumentStamp::query()->create([
                'company_id' => $companyId,
                'branch_id' => $lockedBranchId,
                'stampable_type' => $type,
                'stampable_id' => (int) $lockedDocument->getKey(),
                'document_number' => Str::limit($this->documentNumber($lockedDocument), 80, ''),
                'document_date' => $lockedDate,
                'nominal_amount_idr' => $lockedNominal,
                'stamp_duty_amount_idr' => (string) $config->stamp_duty_amount_idr,
                'is_mandatory_by_threshold' => $lockedMandatory,
                'status' => DocumentStamp::STATUS_DRAFT,
                'accounting_status' => DocumentStamp::ACCOUNTING_NOT_APPLICABLE,
                'idempotency_key' => $idempotencyKey,
                'source_pdf_disk' => $sourceDisk,
                'source_pdf_path' => $sourcePath,
                'source_pdf_sha256' => hash('sha256', $sourceContent),
            ]);

            return ['stamp' => $stamp, 'source' => $sourceContent, 'document' => $lockedDocument];
        });

        $stamp = $promoted['stamp'];
        $sourceContent = $promoted['source'];
        $document = $promoted['document'];

        try {
            $response = $this->postToGateway($target, $config, $stamp, $document, $sourceContent);
        } catch (Throwable $exception) {
            $this->markFailed($stamp, 'transport_error', $exception->getMessage());

            throw ApiErrorException::translated(502, 'emeterai.gateway_error', 'emeterai.gateway_error');
        }

        if (! $response->successful()) {
            $this->markFailed($stamp, (string) $response->status(), $response->body());

            throw ApiErrorException::translated(502, 'emeterai.gateway_error', 'emeterai.gateway_error');
        }

        $body = $response->json();
        $status = is_array($body) && is_string($body['status'] ?? null) ? strtolower(trim($body['status'])) : '';
        $serial = is_array($body) ? ($body['serial_number'] ?? null) : null;
        $stampedBase64 = is_array($body) ? ($body['stamped_pdf_base64'] ?? null) : null;

        if ($status !== 'stamped'
            || ! is_string($serial) || trim($serial) === ''
            || ! is_string($stampedBase64) || trim($stampedBase64) === ''
        ) {
            $this->markFailed($stamp, (string) $response->status(), $response->body());

            throw ApiErrorException::translated(502, 'emeterai.gateway_error', 'emeterai.gateway_error');
        }

        try {
            $stampedContent = $this->sanitizer->decodeAndAssertSafeStampedPdf($stampedBase64);
        } catch (ApiErrorException $exception) {
            $this->markFailed($stamp, (string) $response->status(), $exception->getMessage());

            throw $exception;
        }

        $stampedPath = 'emeterai/stamped/' . $companyId . '/' . $stamp->ulid . '.pdf';
        Storage::disk($sourceDisk)->put($stampedPath, $stampedContent);

        $stamp->update([
            'status' => DocumentStamp::STATUS_STAMPED,
            'accounting_status' => (bool) $config->auto_post_journal
                ? DocumentStamp::ACCOUNTING_PENDING_PERIOD_REVIEW
                : DocumentStamp::ACCOUNTING_NOT_APPLICABLE,
            'serial_number' => trim($serial),
            'provider_reference' => $this->nullableString($body['provider_reference'] ?? $body['reference'] ?? null),
            'response_code' => $this->nullableString($body['response_code'] ?? $body['code'] ?? null),
            'stamped_pdf_disk' => $sourceDisk,
            'stamped_pdf_path' => $stampedPath,
            'stamped_pdf_sha256' => hash('sha256', $stampedContent),
            'error_message' => null,
            'stamped_by_user_id' => $actorId,
            'stamped_at' => now(),
        ]);

        if ((bool) $config->auto_post_journal) {
            $this->postStatutoryJournal($config, $stamp);
        }

        return $stamp->fresh()->load('journals.journalEntry');
    }

    public function void(DocumentStamp $stamp, string $reason): DocumentStamp
    {
        return DB::transaction(function () use ($stamp, $reason): DocumentStamp {
            $locked = DocumentStamp::query()->whereKey($stamp->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DocumentStamp::STATUS_STAMPED) {
                throw ApiErrorException::translated(422, 'emeterai.invalid_status', 'emeterai.invalid_status');
            }

            $stampedLink = DocumentStampJournal::query()
                ->where('document_stamp_id', $locked->id)
                ->where('stage', DocumentStampJournal::STAGE_STAMPED)
                ->where('book_code', DocumentStampJournal::BOOK_STATUTORY)
                ->first();

            $accountingStatus = $locked->accounting_status;

            if ($stampedLink !== null) {
                $reversal = $this->reverseDocumentJournal->execute(
                    $locked,
                    $locked->document_number,
                    'e-Meterai Stamp',
                    now()->toDateString(),
                    'system',
                    (int) $stampedLink->journal_entry_id,
                );

                if ($reversal !== null) {
                    DocumentStampJournal::query()->create([
                        'company_id' => $locked->company_id,
                        'document_stamp_id' => $locked->id,
                        'journal_entry_id' => $reversal->id,
                        'stage' => DocumentStampJournal::STAGE_VOID_REVERSAL,
                        'book_code' => DocumentStampJournal::BOOK_STATUTORY,
                    ]);
                    $accountingStatus = DocumentStamp::ACCOUNTING_REVERSED;
                }
            }

            $locked->update([
                'status' => DocumentStamp::STATUS_VOIDED,
                'voided_at' => now(),
                'void_reason' => Str::limit(trim($reason), 255, ''),
                'accounting_status' => $accountingStatus,
            ]);

            return $locked->fresh()->load('journals.journalEntry');
        });
    }

    public function normalizeStampableType(string $raw): ?string
    {
        $value = ltrim(trim($raw), '\\');

        if (isset(self::STAMPABLE_TYPES[$value])) {
            return self::STAMPABLE_TYPES[$value];
        }

        foreach (self::STAMPABLE_TYPES as $class) {
            if ($value === $class || strcasecmp($value, class_basename($class)) === 0) {
                return $class;
            }
        }

        return null;
    }

    private function requireEnabledConfig(int $companyId): EmeteraiConfig
    {
        $config = $this->configFor($companyId);

        if ($config === null
            || ! (bool) $config->is_active
            || (string) $config->driver !== EmeteraiConfig::DRIVER_GENERIC_HTTPS
        ) {
            throw ApiErrorException::translated(422, 'emeterai.connector_disabled', 'emeterai.connector_disabled');
        }

        return $config;
    }

    private function assertAccountingPreflight(EmeteraiConfig $config, string $documentDate, int $companyId, int $branchId): void
    {
        $prepaidId = $config->prepaid_account_id !== null ? (int) $config->prepaid_account_id : null;
        $expenseId = $config->expense_account_id !== null ? (int) $config->expense_account_id : null;

        if ($prepaidId === null || $expenseId === null) {
            throw ApiErrorException::translated(422, 'emeterai.account_not_configured', 'emeterai.account_not_configured');
        }

        $prepaid = Account::query()->find($prepaidId);
        $expense = Account::query()->find($expenseId);

        if ($prepaid === null || $expense === null) {
            throw ApiErrorException::translated(422, 'emeterai.account_not_configured', 'emeterai.account_not_configured');
        }

        try {
            $prepaidLeaf = $this->resolveControlAccount->resolveLeafCounterpart($prepaid, $documentDate);
            $expenseLeaf = $this->resolveControlAccount->resolveLeafCounterpart($expense, $documentDate);
        } catch (ValidationException) {
            throw ApiErrorException::translated(422, 'emeterai.account_not_configured', 'emeterai.account_not_configured');
        }

        if ($prepaidLeaf === null || $expenseLeaf === null) {
            throw ApiErrorException::translated(422, 'emeterai.account_not_configured', 'emeterai.account_not_configured');
        }

        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $documentDate)
            ->where('end_date', '>=', $documentDate)
            ->first();

        if ($fiscalYear === null || ! $fiscalYear->isOpen()) {
            throw ApiErrorException::translated(422, 'emeterai.period_closed', 'emeterai.period_closed');
        }

        try {
            $this->assertPeriodOpen->execute((int) $fiscalYear->id, $documentDate, $companyId, $branchId);
        } catch (ValidationException) {
            throw ApiErrorException::translated(422, 'emeterai.period_closed', 'emeterai.period_closed');
        }
    }

    private function postStatutoryJournal(EmeteraiConfig $config, DocumentStamp $stamp): void
    {
        $entryDate = $stamp->document_date->toDateString();
        $prepaidId = (int) $config->prepaid_account_id;
        $expenseId = (int) $config->expense_account_id;
        $branchId = (int) $stamp->branch_id;
        $duty = bcadd((string) $stamp->stamp_duty_amount_idr, '0', 4);
        $memo = 'e-Meterai ' . $stamp->document_number;

        try {
            DB::transaction(function () use ($stamp, $entryDate, $prepaidId, $expenseId, $branchId, $duty, $memo): void {
                $prepaid = Account::query()->findOrFail($prepaidId);
                $expense = Account::query()->findOrFail($expenseId);
                $resolvedPrepaid = $this->resolveControlAccount->resolveLeafCounterpart($prepaid, $entryDate) ?? $prepaid;
                $resolvedExpense = $this->resolveControlAccount->resolveLeafCounterpart($expense, $entryDate) ?? $expense;

                $journal = $this->createJournalEntry->execute([
                    'entry_date' => $entryDate,
                    'reference' => $stamp->document_number,
                    'description' => 'e-Meterai duty ' . $stamp->document_number,
                    'status' => 'posted',
                    'journal_type' => 'system',
                    'source_type' => DocumentStamp::class,
                    'source_id' => $stamp->id,
                    'branch_id' => $branchId,
                    'company_id' => $stamp->company_id,
                    'lines' => [
                        [
                            'account_id' => (int) $resolvedExpense->id,
                            'branch_id' => $branchId,
                            'debit' => round((float) $duty, 2),
                            'credit' => 0.0,
                            'memo' => $memo,
                        ],
                        [
                            'account_id' => (int) $resolvedPrepaid->id,
                            'branch_id' => $branchId,
                            'debit' => 0.0,
                            'credit' => round((float) $duty, 2),
                            'memo' => $memo,
                        ],
                    ],
                ]);

                DocumentStampJournal::query()->create([
                    'company_id' => $stamp->company_id,
                    'document_stamp_id' => $stamp->id,
                    'journal_entry_id' => $journal->id,
                    'stage' => DocumentStampJournal::STAGE_STAMPED,
                    'book_code' => DocumentStampJournal::BOOK_STATUTORY,
                ]);

                $stamp->update(['accounting_status' => DocumentStamp::ACCOUNTING_POSTED]);
            });
        } catch (ValidationException) {
            // Balapan penutupan periode setelah nomor seri terbit: jangan buang meterai berbayar.
            $stamp->update(['accounting_status' => DocumentStamp::ACCOUNTING_PENDING_PERIOD_REVIEW]);
        }
    }

    private function postToGateway(
        ValidatedWebhookTarget $target,
        EmeteraiConfig $config,
        DocumentStamp $stamp,
        Model $document,
        string $sourceContent,
    ): Response {
        $curlOptions = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXREDIRS => 0,
        ];
        $resolveEntry = $target->curlResolveEntry();

        if ($resolveEntry !== null) {
            $curlOptions[CURLOPT_RESOLVE] = [$resolveEntry];
        }

        $request = Http::acceptJson()
            ->asJson()
            ->timeout(20)
            ->connectTimeout(5)
            ->withHeaders(['Idempotency-Key' => $stamp->idempotency_key])
            ->withOptions(['allow_redirects' => false, 'curl' => $curlOptions]);

        $clientId = trim((string) ($config->client_id ?? ''));

        if ($clientId !== '') {
            $request = $request->withHeaders(['X-Client-Id' => $clientId]);
        }

        $apiKey = trim((string) ($config->api_key_encrypted ?? ''));

        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
        }

        return $request->post($target->url, [
            'idempotency_key' => $stamp->idempotency_key,
            'document' => [
                'type' => $this->documentTypeKey($document),
                'id' => (int) $document->getKey(),
                'number' => $stamp->document_number,
                'date' => $stamp->document_date->toDateString(),
                'nominal_amount_idr' => (string) $stamp->nominal_amount_idr,
                'stamp_duty_amount_idr' => (string) $stamp->stamp_duty_amount_idr,
            ],
            'source_pdf_base64' => base64_encode($sourceContent),
        ]);
    }

    private function markFailed(DocumentStamp $stamp, string $code, string $message): void
    {
        $trimmed = trim($message);

        $stamp->update([
            'status' => DocumentStamp::STATUS_FAILED,
            'response_code' => Str::limit($code, 32, ''),
            'error_message' => Str::limit($trimmed !== '' ? $trimmed : 'Gateway request failed.', 500),
        ]);
    }

    private function documentTypeKey(Model $document): string
    {
        $key = array_search($document::class, self::STAMPABLE_TYPES, true);

        return is_string($key) ? $key : 'document';
    }

    private function documentCompanyId(Model $document): ?int
    {
        $companyId = $document->getAttribute('company_id');

        if ($companyId !== null) {
            return (int) $companyId;
        }

        return app(CompanyScopeResolver::class)->defaultCompanyId();
    }

    private function documentBranchId(Model $document): ?int
    {
        if ($document instanceof PurchaseOrder) {
            $branchId = $document->warehouse->branch_id;

            return (int) $branchId;
        }

        $branchId = $document->getAttribute('branch_id');

        return $branchId !== null ? (int) $branchId : null;
    }

    private function documentNumber(Model $document): string
    {
        $number = match (true) {
            $document instanceof CustomerInvoice => $document->invoice_number,
            $document instanceof PurchaseOrder => $document->po_number,
            $document instanceof SalesOrder => $document->order_number,
            $document instanceof ArReceipt => $document->receipt_number,
            default => null,
        };
        $trimmed = trim((string) $number);

        return $trimmed !== '' ? $trimmed : 'DOC-' . $document->getKey();
    }

    private function documentDate(Model $document): string
    {
        $date = match (true) {
            $document instanceof CustomerInvoice => $document->invoice_date,
            $document instanceof PurchaseOrder => $document->order_date,
            $document instanceof SalesOrder => $document->order_date,
            $document instanceof ArReceipt => $document->receipt_date,
            default => now(),
        };

        return Carbon::parse($date)->toDateString();
    }

    private function nominalIdr(Model $document): string
    {
        $amount = match (true) {
            $document instanceof CustomerInvoice, $document instanceof PurchaseOrder, $document instanceof SalesOrder => $document->grand_total,
            $document instanceof ArReceipt => $document->total_amount,
            default => '0',
        };
        $rate = $document->getAttribute('exchange_rate');
        $rateString = $rate === null || (string) $rate === '' ? '1.0000' : (string) $rate;

        return bcmul((string) $amount, $rateString, 4);
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string !== '' ? $string : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_scalar($value)) {
            return null;
        }

        return (int) $value;
    }
}

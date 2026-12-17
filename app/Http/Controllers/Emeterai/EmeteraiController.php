<?php

namespace App\Http\Controllers\Emeterai;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\DocumentStamp;
use App\Models\DocumentStampJournal;
use App\Models\EmeteraiConfig;
use App\Services\Emeterai\EmeteraiStampingService;
use App\Services\Webhooks\WebhookUrlValidator;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * API e-Meterai (UU Bea Meterai No. 10/2020, T7B2-PR4, #1623).
 *
 * URL publik DocumentStamp memakai ULID (`{documentStamp}`). Semua query dan aksi dibatasi
 * perusahaan aktif (`ResolvesCompanyScope`) dan cabang user (`ResolvesBranchScope`); record
 * perusahaan lain -> 403 `company.scope_forbidden`, cabang lain -> 404. Kredensial konektor
 * tidak pernah dikembalikan (allow-list eksplisit + `$hidden` model).
 */
class EmeteraiController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function showConfig(Request $request, EmeteraiStampingService $service): JsonResponse
    {
        $config = $service->configFor($this->activeCompanyId($request));

        return response()->json(['data' => $this->configPayload($config)]);
    }

    public function updateConfig(Request $request, EmeteraiStampingService $service): JsonResponse
    {
        $validated = $request->validate([
            'driver' => ['sometimes', 'string', Rule::in(EmeteraiConfig::DRIVERS)],
            'endpoint_url' => ['nullable', 'string', 'max:' . WebhookUrlValidator::MAX_URL_LENGTH],
            'client_id' => ['nullable', 'string', 'max:128'],
            'api_key' => ['nullable', 'string', 'min:8', 'max:4096'],
            'threshold_amount_idr' => ['sometimes', 'numeric', 'min:0'],
            'stamp_duty_amount_idr' => ['sometimes', 'numeric', 'min:0'],
            'auto_post_journal' => ['sometimes', 'boolean'],
            'prepaid_account_id' => ['nullable', 'integer', 'min:1'],
            'expense_account_id' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $config = $service->updateConfig($this->activeCompanyId($request), $validated);

        return response()->json(['data' => $this->configPayload($config)]);
    }

    public function eligibleDocuments(Request $request, EmeteraiStampingService $service): JsonResponse
    {
        $type = $request->query('type');
        $items = $service->eligibleDocuments(
            $this->activeCompanyId($request),
            $this->resolveBranchFromRequest($request),
            is_string($type) ? $type : null,
        );

        return response()->json(['data' => $items]);
    }

    public function index(Request $request, EmeteraiStampingService $service): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);

        $query = DocumentStamp::query()
            ->with('journals.journalEntry')
            ->where('company_id', $companyId)
            ->orderByDesc('id');

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $status = $request->input('status');

        if (is_string($status) && trim($status) !== '') {
            $query->where('status', trim($status));
        }

        $type = $request->input('stampable_type');

        if (is_string($type) && trim($type) !== '') {
            $class = $service->normalizeStampableType($type);

            if ($class !== null) {
                $query->where('stampable_type', $class);
            }
        }

        $stamps = $query->paginate($perPage);

        return response()->json([
            'data' => $stamps->getCollection()
                ->map(fn (DocumentStamp $stamp): array => $this->stampPayload($stamp))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $stamps->currentPage(),
                'last_page' => $stamps->lastPage(),
                'per_page' => $stamps->perPage(),
                'total' => $stamps->total(),
            ],
        ]);
    }

    public function storeAndStamp(Request $request, EmeteraiStampingService $service): JsonResponse
    {
        $validated = $request->validate([
            'stampable_type' => ['required', 'string', 'max:120'],
            'stampable_id' => ['required', 'integer', 'min:1'],
            'upload_id' => ['required', 'string', new UploadTokenRule(EmeteraiStampingService::PURPOSE)],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);

        $allowedBranchId = $this->resolveBranchScope(null);
        $requestedBranchId = isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;

        if ($requestedBranchId !== null) {
            $this->ensureRecordInAllowedBranch($requestedBranchId, $allowedBranchId);
            $this->abortUnlessBranchInActiveCompany($request, $requestedBranchId);
        }

        $stamp = $service->stamp(
            $validated,
            $this->activeCompanyId($request),
            $allowedBranchId,
            $request->user()?->id,
        );

        return response()->json(['data' => $this->stampPayload($stamp)], 201);
    }

    public function show(DocumentStamp $documentStamp): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($documentStamp->branch_id, $this->resolveBranchScope(null));

        return response()->json([
            'data' => $this->stampPayload($documentStamp->load('journals.journalEntry')),
        ]);
    }

    public function void(Request $request, DocumentStamp $documentStamp, EmeteraiStampingService $service): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($documentStamp->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate([
            'void_reason' => ['required', 'string', 'max:255'],
        ]);

        $stamp = $service->void($documentStamp, $validated['void_reason']);

        return response()->json(['data' => $this->stampPayload($stamp)]);
    }

    public function downloadPdf(DocumentStamp $documentStamp): StreamedResponse
    {
        $this->ensureRecordInAllowedBranch($documentStamp->branch_id, $this->resolveBranchScope(null));

        $diskName = $documentStamp->stamped_pdf_disk;
        $path = $documentStamp->stamped_pdf_path;

        if (! is_string($diskName) || trim($diskName) === '' || ! is_string($path) || trim($path) === '') {
            throw ApiErrorException::translated(404, 'emeterai.stamped_pdf_missing', 'emeterai.stamped_pdf_missing');
        }

        $disk = Storage::disk($diskName);

        if (! $disk->exists($path)) {
            throw ApiErrorException::translated(404, 'emeterai.stamped_pdf_missing', 'emeterai.stamped_pdf_missing');
        }

        $filename = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $documentStamp->document_number) . '-stamped.pdf';

        return response()->streamDownload(function () use ($disk, $path): void {
            $stream = $disk->readStream($path);

            if (! is_resource($stream)) {
                return;
            }

            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
        ], 'attachment');
    }

    /**
     * Allow-list eksplisit: nilai kredensial hanya dilaporkan sebagai indikator boolean.
     *
     * @return array<string, mixed>
     */
    private function configPayload(?EmeteraiConfig $config): array
    {
        return [
            'id' => $config?->id,
            'ulid' => $config?->ulid,
            'company_id' => $config?->company_id,
            'driver' => $config->driver ?? EmeteraiConfig::DRIVER_DISABLED,
            'endpoint_url' => $config?->endpoint_url,
            'client_id' => $config?->client_id,
            'has_api_key' => trim((string) ($config->api_key_encrypted ?? '')) !== '',
            'threshold_amount_idr' => (string) ($config->threshold_amount_idr ?? '5000000.0000'),
            'stamp_duty_amount_idr' => (string) ($config->stamp_duty_amount_idr ?? '10000.0000'),
            'auto_post_journal' => (bool) ($config->auto_post_journal ?? false),
            'prepaid_account_id' => $config?->prepaid_account_id,
            'expense_account_id' => $config?->expense_account_id,
            'is_active' => (bool) ($config->is_active ?? false),
            'updated_at' => $config?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stampPayload(DocumentStamp $stamp): array
    {
        $journals = [];

        if ($stamp->relationLoaded('journals')) {
            $journals = $stamp->journals
                ->map(fn (DocumentStampJournal $journal): array => [
                    'id' => $journal->id,
                    'stage' => $journal->stage,
                    'book_code' => $journal->book_code,
                    'journal_entry_id' => $journal->journal_entry_id,
                    'entry_number' => $journal->journalEntry->entry_number,
                    'entry_date' => $journal->journalEntry->entry_date->toDateString(),
                    'entry_status' => $journal->journalEntry->status,
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $stamp->id,
            'ulid' => $stamp->ulid,
            'company_id' => $stamp->company_id,
            'branch_id' => $stamp->branch_id,
            'stampable_type' => $stamp->stampable_type,
            'stampable_id' => $stamp->stampable_id,
            'document_number' => $stamp->document_number,
            'document_date' => $stamp->document_date->toDateString(),
            'nominal_amount_idr' => (string) $stamp->nominal_amount_idr,
            'stamp_duty_amount_idr' => (string) $stamp->stamp_duty_amount_idr,
            'is_mandatory_by_threshold' => (bool) $stamp->is_mandatory_by_threshold,
            'status' => $stamp->status,
            'accounting_status' => $stamp->accounting_status,
            'serial_number' => $stamp->serial_number,
            'provider_reference' => $stamp->provider_reference,
            'idempotency_key' => $stamp->idempotency_key,
            'source_pdf_disk' => $stamp->source_pdf_disk,
            'source_pdf_path' => $stamp->source_pdf_path,
            'source_pdf_sha256' => $stamp->source_pdf_sha256,
            'stamped_pdf_disk' => $stamp->stamped_pdf_disk,
            'stamped_pdf_path' => $stamp->stamped_pdf_path,
            'stamped_pdf_sha256' => $stamp->stamped_pdf_sha256,
            'response_code' => $stamp->response_code,
            'error_message' => $stamp->error_message,
            'stamped_by_user_id' => $stamp->stamped_by_user_id,
            'stamped_at' => $stamp->stamped_at?->toIso8601String(),
            'voided_at' => $stamp->voided_at?->toIso8601String(),
            'void_reason' => $stamp->void_reason,
            'journals' => $journals,
            'created_at' => $stamp->created_at?->toIso8601String(),
            'updated_at' => $stamp->updated_at?->toIso8601String(),
        ];
    }
}

<?php

namespace App\Http\Controllers\Tax;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tax\ApproveCoretaxExportTemplateU6Request;
use App\Http\Requests\Tax\StoreCoretaxExportBatchRequest;
use App\Http\Resources\Tax\CoretaxExportBatchResource;
use App\Http\Resources\Tax\CoretaxExportTemplateResource;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxPayrollAccessGate;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use App\Support\Company\CompanyQueryScope;
use App\Support\ExportStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Antrean & unduhan batch ekspor Coretax, serta templat & persetujuan U6 (blueprint T1A §5.3-5.4).
 *
 * Keamanan: batch dibatasi cabang (404 lintas cabang). Gerbang U6 ditegakkan sebelum antre
 * (422 instan) dan diulang di job. `approve-u6` hanya menulis jejak konsultan.
 */
class CoretaxExportController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(
        private readonly CoretaxBatchDatasetResolver $resolver,
        private readonly CoretaxPayrollAccessGate $payrollGate,
        private readonly CoretaxXmlSchemaValidator $schemaValidator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchFromRequest($request);

        $query = CoretaxExportBatch::query()->orderByDesc('id');
        $query = $this->scoped($query, $allowedBranchId, CoretaxExportBatch::class);
        CompanyQueryScope::apply($query, $this->activeCompanyId($request));

        // Batch Bukti Potong PPh 21 karyawan hanya tampil bagi pemegang izin payroll sensitif.
        if (! $this->payrollGate->canAccessPayroll($request->user())) {
            $query->whereNotIn('export_type', CoretaxExportTemplate::BUPOT21_TYPES);
        }

        $query
            ->when($this->scalar($request, 'export_type'), fn (Builder $q, string $v) => $q->where('export_type', $v))
            ->when($this->scalar($request, 'status'), fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($this->scalar($request, 'is_simulation') !== null, fn (Builder $q) => $q->where('is_simulation', filter_var($request->query('is_simulation'), FILTER_VALIDATE_BOOLEAN)))
            ->when($this->numericScalar($request, 'tax_period_year'), fn (Builder $q, int $v) => $q->where('tax_period_year', $v))
            ->when($this->numericScalar($request, 'tax_period_month'), fn (Builder $q, int $v) => $q->where('tax_period_month', $v));

        $search = $this->scalar($request, 'search');

        if ($search !== null) {
            $term = '%' . addcslashes($search, '%_\\') . '%';
            $query->where('batch_number', 'like', $term);
        }

        return CoretaxExportBatchResource::collection($query->paginate(15))->response();
    }

    public function show(Request $request, CoretaxExportBatch $coretaxExportBatch): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($coretaxExportBatch->branch_id, $this->resolveBranchScope(null));
        $this->payrollGate->authorize($request->user(), $coretaxExportBatch->export_type);

        return (new CoretaxExportBatchResource($coretaxExportBatch))->response();
    }

    /**
     * Gerbang U6 ditegakkan di sini (422 sebelum antre), lalu batch antre dan job dijadwalkan.
     */
    public function store(StoreCoretaxExportBatchRequest $request): JsonResponse
    {
        $payload = $request->validatedPayload();
        $allowedBranchId = $this->resolveBranchScope(null);

        // Cabang asing dan ID tak ada sama-sama 404 agar tidak ada oracle keberadaan cabang.
        $this->ensureRecordInAllowedBranch($payload['branch_id'], $allowedBranchId);
        $this->abortUnlessBranchInActiveCompany($request, (int) $payload['branch_id']);
        $branch = Branch::query()->find($payload['branch_id']);

        if ($branch === null) {
            throw new NotFoundHttpException;
        }

        $template = $this->resolveTemplate((string) $payload['coretax_export_template_id']);

        if ($template->export_type !== $payload['export_type']) {
            throw ApiErrorException::translated(422, 'coretax_export.template_type_mismatch', 'coretax_export.template_type_mismatch');
        }

        // Pemeriksaan gerbang memakai batch sementara (belum disimpan) agar tidak ada batch
        // yang tercipta bila ditolak.
        $draft = new CoretaxExportBatch([
            'branch_id' => $branch->id,
            'export_type' => $payload['export_type'],
            'tax_period_month' => $payload['tax_period_month'],
            'tax_period_year' => $payload['tax_period_year'],
            'is_simulation' => $payload['is_simulation'],
        ]);

        $records = $this->resolver->resolve($draft);
        $this->resolver->assertGate($draft, $template, $records);

        $batch = DB::transaction(fn (): CoretaxExportBatch => CoretaxExportBatch::query()->create([
            'branch_id' => $branch->id,
            'company_id' => $branch->company_id ?? $this->activeCompanyId($request),
            'batch_number' => $this->batchNumber($payload['tax_period_year'], $payload['tax_period_month']),
            'export_type' => $payload['export_type'],
            'coretax_export_template_id' => $template->id,
            'schema_version' => $template->schema_version,
            'tax_period_month' => $payload['tax_period_month'],
            'tax_period_year' => $payload['tax_period_year'],
            'is_simulation' => $payload['is_simulation'],
            'status' => CoretaxExportBatch::STATUS_QUEUED,
            'storage_disk' => ExportStorage::diskName(),
            'requested_by' => $request->user()?->id,
        ]));

        GenerateCoretaxExportBatchJob::dispatch($batch->id);

        return (new CoretaxExportBatchResource($batch))->response()->setStatusCode(202);
    }

    /**
     * Unduh berkas batch yang selesai. Berkas dibaca dari disk ekspor, bukan disk lokal.
     */
    public function download(Request $request, CoretaxExportBatch $coretaxExportBatch): StreamedResponse
    {
        $this->ensureRecordInAllowedBranch($coretaxExportBatch->branch_id, $this->resolveBranchScope(null));
        $this->payrollGate->authorize($request->user(), $coretaxExportBatch->export_type);

        if ($coretaxExportBatch->status !== CoretaxExportBatch::STATUS_COMPLETED || $coretaxExportBatch->storage_path === null) {
            throw ApiErrorException::translated(422, 'coretax_export.batch_not_completed', 'coretax_export.batch_not_completed');
        }

        // Disk dibaca dari batch agar sama dengan tempat job menulis, walau konfigurasi berubah.
        $disk = Storage::disk($coretaxExportBatch->storage_disk);

        if (! $disk->exists($coretaxExportBatch->storage_path)) {
            throw ApiErrorException::translated(422, 'coretax_export.file_missing', 'coretax_export.file_missing');
        }

        $isXml = str_ends_with((string) $coretaxExportBatch->export_type, '_xml');
        $contentType = $isXml ? 'application/xml' : 'text/csv';
        $safeName = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $coretaxExportBatch->batch_number);
        $fileName = $safeName . ($isXml ? '.xml' : '.csv');

        return response()->streamDownload(
            function () use ($disk, $coretaxExportBatch): void {
                $stream = $disk->readStream($coretaxExportBatch->storage_path);

                if (! is_resource($stream)) {
                    return;
                }

                try {
                    fpassthru($stream);
                } finally {
                    fclose($stream);
                }
            },
            $fileName,
            [
                'Content-Type' => $contentType,
                'X-Checksum-SHA256' => (string) $coretaxExportBatch->checksum_sha256,
            ],
            'attachment',
        );
    }

    /**
     * Validasi ulang berkas XML batch yang tersimpan terhadap skema XSD Coretax v2026.1.
     *
     * Hanya untuk batch XML yang artefaknya sudah tersimpan di disk privat; batch CSV ditolak 422.
     * Cakupan cabang, isolasi perusahaan (middleware), dan gerbang izin payroll ditegakkan
     * sama seperti show/download.
     */
    public function validateSchema(Request $request, CoretaxExportBatch $coretaxExportBatch): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($coretaxExportBatch->branch_id, $this->resolveBranchScope(null));
        $this->abortUnlessCompanyInScope($request, $coretaxExportBatch->company_id);
        $this->payrollGate->authorize($request->user(), $coretaxExportBatch->export_type);

        if (str_ends_with((string) $coretaxExportBatch->export_type, '_csv')) {
            throw ApiErrorException::translated(422, 'coretax_export.xml_validation_only', 'coretax_export.xml_validation_only');
        }

        if ($coretaxExportBatch->status !== CoretaxExportBatch::STATUS_COMPLETED || $coretaxExportBatch->storage_path === null) {
            throw ApiErrorException::translated(422, 'coretax_export.artifact_not_ready', 'coretax_export.artifact_not_ready');
        }

        $disk = Storage::disk($coretaxExportBatch->storage_disk);

        if (! $disk->exists($coretaxExportBatch->storage_path)) {
            throw ApiErrorException::translated(422, 'coretax_export.artifact_not_ready', 'coretax_export.artifact_not_ready');
        }

        $xmlContent = $disk->get($coretaxExportBatch->storage_path);

        if (! is_string($xmlContent)) {
            throw ApiErrorException::translated(422, 'coretax_export.artifact_not_ready', 'coretax_export.artifact_not_ready');
        }

        $template = CoretaxExportTemplate::query()->findOrFail($coretaxExportBatch->coretax_export_template_id);
        $result = $this->schemaValidator->validate(
            $xmlContent,
            (string) $coretaxExportBatch->export_type,
            $template->xml_namespace,
        );

        return response()->json([
            'data' => [
                'valid' => $result['valid'],
                'applicable' => $result['applicable'],
                'schema' => $result['schema'],
                'error_count' => count($result['errors']),
                'errors' => $result['errors'],
            ],
        ]);
    }

    public function templates(Request $request): JsonResponse
    {
        $templates = CoretaxExportTemplate::query()
            ->when($this->scalar($request, 'export_type'), fn (Builder $q, string $v) => $q->where('export_type', $v))
            ->orderBy('export_type')
            ->orderByDesc('schema_version')
            ->orderBy('id')
            ->paginate(15);

        return CoretaxExportTemplateResource::collection($templates)->response();
    }

    /**
     * Persetujuan U6 template. Hanya jejak konsultan yang ditulis; kolom lain tidak berubah.
     */
    public function approveTemplateU6(ApproveCoretaxExportTemplateU6Request $request, CoretaxExportTemplate $coretaxExportTemplate): JsonResponse
    {
        $validated = $request->validated();

        $coretaxExportTemplate->forceFill([
            'consultant_approved_at' => now(),
            'consultant_approved_by_name' => $validated['consultant_approved_by_name'],
            'consultant_license_ref' => $validated['consultant_license_ref'],
            'u6_verification_notes' => $validated['u6_verification_notes'] ?? null,
        ])->save();

        return (new CoretaxExportTemplateResource($coretaxExportTemplate->refresh()))->response();
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Nomor batch unik berformat CTX-YYYYMM-XXXXXXXX (8 karakter ULID, tanpa data sensitif).
     */
    private function batchNumber(int $year, int $month): string
    {
        return sprintf('CTX-%04d%02d-%s', $year, $month, strtoupper(Str::substr((string) Str::ulid(), -8)));
    }

    /**
     * Templat dicari lewat id numerik (AsyncSelect) atau ULID 26 karakter (kunci URL publik).
     */
    private function resolveTemplate(string $key): CoretaxExportTemplate
    {
        $query = CoretaxExportTemplate::query();

        if (ctype_digit($key)) {
            $query->whereKey((int) $key);
        } else {
            $query->where('ulid', strtolower($key));
        }

        return $query->firstOrFail();
    }

    private function scalar(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Filter numerik: nilai non-numerik (mis. array dari query string) diabaikan, bukan 500.
     */
    private function numericScalar(Request $request, string $key): ?int
    {
        $value = $this->scalar($request, $key);

        return $value !== null && is_numeric($value) ? (int) $value : null;
    }
}

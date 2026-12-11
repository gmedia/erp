<?php

namespace App\Http\Controllers\Tax;

use App\Actions\Tax\SubmitCoretaxBatchToPjapAction;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\CoretaxExportBatch;
use App\Models\PjapConfig;
use App\Models\PjapSubmission;
use App\Services\Tax\CoretaxPayrollAccessGate;
use App\Services\Webhooks\WebhookUrlValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Konfigurasi adapter PJAP opsional + pengiriman batch Coretax (T5B-PR11, #1303).
 *
 * Nonaktif secara default; ekspor XML/CSV mandiri tetap jalur utama. Seluruh aksi terlingkup
 * perusahaan aktif (batch perusahaan lain = 404 lewat middleware ResolvesCompanyScope) dan
 * respons TIDAK PERNAH memuat `api_key_encrypted`/`webhook_secret_encrypted` (allow-list
 * eksplisit + `$hidden` model). Tidak ada endpoint webhook publik: status pengiriman
 * dikembalikan sinkron sehingga permukaan tanpa autentikasi tidak bertambah.
 */
class PjapController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(
        private readonly SubmitCoretaxBatchToPjapAction $submitAction,
        private readonly CoretaxPayrollAccessGate $payrollGate,
    ) {}

    public function showConfig(Request $request): JsonResponse
    {
        $config = PjapConfig::query()
            ->where('company_id', $this->activeCompanyId($request))
            ->first();

        return response()->json(['data' => $this->configPayload($config)]);
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $existing = PjapConfig::query()->where('company_id', $companyId)->first();
        $willBeActive = $request->has('is_active')
            ? $request->boolean('is_active')
            : (bool) ($existing->is_active ?? false);
        $existingEndpoint = trim((string) ($existing?->endpoint_url ?? ''));

        $validated = $request->validate([
            'driver' => ['sometimes', 'string', Rule::in(array_keys(SubmitCoretaxBatchToPjapAction::drivers()))],
            // `endpoint_url` hanya wajib bila aktivasi dan URL efektif (payload atau tersimpan) kosong.
            'endpoint_url' => [
                'nullable',
                'url',
                'max:2048',
                Rule::requiredIf(fn (): bool => $willBeActive
                    && trim((string) $request->input('endpoint_url', $existingEndpoint)) === ''),
            ],
            'api_key' => ['nullable', 'string', 'min:8', 'max:4096'],
            'webhook_secret' => ['nullable', 'string', 'min:8', 'max:4096'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        // Guard SSRF + DNS-rebinding untuk URL yang dikirim (nonaktif = tidak ada panggilan keluar).
        if (array_key_exists('endpoint_url', $validated) && $validated['endpoint_url'] !== null) {
            app(WebhookUrlValidator::class)->validate((string) $validated['endpoint_url']);
        }

        $config = DB::transaction(function () use ($request, $validated, $existing, $companyId, $willBeActive): PjapConfig {
            $config = $existing ?? new PjapConfig(['company_id' => $companyId]);

            $config->fill([
                'driver' => $validated['driver'] ?? $config->driver ?? PjapConfig::DRIVER_GENERIC_HTTPS,
                // PUT parsial tanpa `endpoint_url` tidak boleh menghapus URL tersimpan.
                'endpoint_url' => array_key_exists('endpoint_url', $validated)
                    ? $validated['endpoint_url']
                    : $config->endpoint_url,
                'is_active' => $willBeActive,
                'updated_by_user_id' => $request->user()?->id,
            ]);

            if (array_key_exists('api_key', $validated) && $validated['api_key'] !== null) {
                $config->api_key_encrypted = $validated['api_key'];
            }

            if (array_key_exists('webhook_secret', $validated) && $validated['webhook_secret'] !== null) {
                $config->webhook_secret_encrypted = $validated['webhook_secret'];
            }

            $config->save();

            return $config->refresh();
        });

        return response()->json(['data' => $this->configPayload($config)]);
    }

    public function submit(Request $request, CoretaxExportBatch $coretaxExportBatch): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($coretaxExportBatch->branch_id, $this->resolveBranchScope(null));
        $this->payrollGate->authorize($request->user(), $coretaxExportBatch->export_type);

        $submission = $this->submitAction->execute(
            $coretaxExportBatch,
            $this->activeCompanyId($request),
            (int) $request->user()->id,
        );

        return response()->json(['data' => $this->submissionPayload($submission)]);
    }

    public function submissions(Request $request, CoretaxExportBatch $coretaxExportBatch): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($coretaxExportBatch->branch_id, $this->resolveBranchScope(null));
        $this->payrollGate->authorize($request->user(), $coretaxExportBatch->export_type);

        $items = PjapSubmission::query()
            ->where('company_id', $this->activeCompanyId($request))
            ->where('coretax_export_batch_id', $coretaxExportBatch->id)
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $items
                ->map(fn (PjapSubmission $submission): array => $this->submissionPayload($submission))
                ->values()
                ->all(),
        ]);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Allow-list eksplisit: nilai terenkripsi hanya dilaporkan sebagai indikator boolean.
     *
     * @return array<string, mixed>
     */
    private function configPayload(?PjapConfig $config): array
    {
        return [
            'id' => $config?->id,
            'ulid' => $config?->ulid,
            'company_id' => $config?->company_id,
            'driver' => $config->driver ?? PjapConfig::DRIVER_GENERIC_HTTPS,
            'endpoint_url' => $config?->endpoint_url,
            'is_active' => (bool) ($config->is_active ?? false),
            'has_api_key' => trim((string) $config?->api_key_encrypted) !== '',
            'has_webhook_secret' => trim((string) $config?->webhook_secret_encrypted) !== '',
            'updated_by_user_id' => $config?->updated_by_user_id,
            'updated_at' => $config?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function submissionPayload(PjapSubmission $submission): array
    {
        return [
            'id' => $submission->id,
            'ulid' => $submission->ulid,
            'coretax_export_batch_id' => $submission->coretax_export_batch_id,
            'driver' => $submission->driver,
            'idempotency_key' => $submission->idempotency_key,
            'status' => $submission->status,
            'external_reference' => $submission->external_reference,
            'response_code' => $submission->response_code,
            'response_summary' => $submission->response_summary,
            'submitted_by_user_id' => $submission->submitted_by_user_id,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'created_at' => $submission->created_at?->toIso8601String(),
            'updated_at' => $submission->updated_at?->toIso8601String(),
        ];
    }
}

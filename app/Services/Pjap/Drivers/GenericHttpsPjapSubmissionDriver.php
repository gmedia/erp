<?php

declare(strict_types=1);

namespace App\Services\Pjap\Drivers;

use App\Contracts\Pjap\PjapSubmissionDriver;
use App\Models\CoretaxExportBatch;
use App\Models\PjapConfig;
use App\Services\Webhooks\WebhookUrlValidator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Adapter HTTPS generik (JSON) di balik kontrak PjapSubmissionDriver.
 *
 * Mengirim metadata batch + berkas ekspor (base64) ke `pjap_configs.endpoint_url` dengan
 * header `Authorization: Bearer` dan `Idempotency-Key`. Vendor PJAP konkret cukup menyediakan
 * driver lain; inti ERP tidak bergantung pada satu penyedia. Tidak ada secret yang ditulis ke
 * payload maupun ringkasan respons.
 */
class GenericHttpsPjapSubmissionDriver implements PjapSubmissionDriver
{
    private const TIMEOUT_SECONDS = 15;

    private const SUMMARY_MAX_LENGTH = 500;

    private const SUCCESS_STATUSES = [
        'submitted',
        'accepted',
        'rejected',
    ];

    public function __construct(private readonly WebhookUrlValidator $urlValidator) {}

    public function driverKey(): string
    {
        return PjapConfig::DRIVER_GENERIC_HTTPS;
    }

    public function submit(PjapConfig $config, CoretaxExportBatch $batch, string $idempotencyKey): array
    {
        $endpoint = trim((string) $config->endpoint_url);

        if ($endpoint === '') {
            return $this->result('failed', null, 'endpoint_url_missing', 'PJAP endpoint URL is not configured.');
        }

        // Guard SSRF + DNS-rebinding diulang tepat sebelum percobaan kirim (bukan hanya saat simpan
        // konfigurasi). URL privat/http/metadata/kredensial ditolak 422 sebelum panggilan keluar.
        $target = $this->urlValidator->validate($endpoint);

        $document = $this->documentPayload($batch);

        if ($document === null) {
            return $this->result('failed', null, 'document_missing', 'The export file is missing from storage.');
        }

        $curlOptions = [
            CURLOPT_PROTOCOLS => $target->scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_MAXREDIRS => 0,
        ];

        // Host literal IP tidak butuh pin DNS (dan entri RESOLVE untuk `[v6]` tidak pernah cocok).
        $resolveEntry = $target->curlResolveEntry();

        if ($resolveEntry !== null) {
            $curlOptions[CURLOPT_RESOLVE] = [$resolveEntry];
        }

        $request = Http::acceptJson()
            ->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            ->connectTimeout(min(5, self::TIMEOUT_SECONDS))
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->withOptions([
                'allow_redirects' => false,
                'curl' => $curlOptions,
            ]);

        $apiKey = trim((string) $config->api_key_encrypted);

        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
        }

        try {
            $response = $request->post($target->url, [
                'idempotency_key' => $idempotencyKey,
                'batch' => [
                    'company_id' => $batch->company_id,
                    'number' => $batch->batch_number,
                    'export_type' => $batch->export_type,
                    'schema_version' => $batch->schema_version,
                    'tax_period_month' => $batch->tax_period_month,
                    'tax_period_year' => $batch->tax_period_year,
                    'record_count' => $batch->record_count,
                    'total_dpp_idr' => $batch->total_dpp_idr,
                    'total_tax_idr' => $batch->total_tax_idr,
                    'checksum_sha256' => $batch->checksum_sha256,
                    'consultant_signoff_ref' => $batch->consultant_signoff_ref,
                ],
                'document' => $document,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return $this->result('failed', null, 'transport_error', $exception->getMessage());
        }

        return $this->parseResponse($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseResponse(Response $response): array
    {
        // Redirect (3xx) dan error 4xx/5xx TIDAK pernah "successful"; hanya 2xx yang dianggap
        // respons bisnis. `allow_redirects => false` menjamin 301/302/307/308 tidak diikuti.
        if (! $response->successful()) {
            return $this->result(
                'failed',
                null,
                (string) $response->status(),
                $response->body(),
            );
        }

        /** @var array<string, mixed> $body */
        $body = (array) $response->json();
        $rawStatus = $body['status'] ?? null;

        // 2xx tanpa status eksplisit (body kosong / tanpa field `status`) tetap `accepted`,
        // sesuai kontrak lama. Status eksplisit TIDAK PERNAH dikoersi menjadi `accepted`.
        if ($rawStatus === null || (is_string($rawStatus) && trim($rawStatus) === '')) {
            return $this->result(
                'accepted',
                $this->stringOrNull($body['reference'] ?? $body['external_reference'] ?? $body['id'] ?? null),
                $this->stringOrNull($body['code'] ?? $response->status()),
                $this->stringOrNull($body['message'] ?? null),
            );
        }

        $status = is_string($rawStatus) ? strtolower(trim($rawStatus)) : '';

        // Fail closed: status eksplisit `failed`/`error`/tak dikenal pada HTTP 200 = `failed`,
        // bukan `accepted`. Ringkasan respons memuat body mentah (dipotong) untuk diagnosis.
        if (! in_array($status, self::SUCCESS_STATUSES, true)) {
            return $this->result(
                'failed',
                $this->stringOrNull($body['reference'] ?? $body['external_reference'] ?? $body['id'] ?? null),
                $this->stringOrNull($body['code'] ?? $response->status()),
                $response->body(),
            );
        }

        return $this->result(
            $status,
            $this->stringOrNull($body['reference'] ?? $body['external_reference'] ?? $body['id'] ?? null),
            $this->stringOrNull($body['code'] ?? $response->status()),
            $this->stringOrNull($body['message'] ?? null),
        );
    }

    /**
     * Berkas ekspor dibaca dari disk yang tercatat pada batch (bukan disk lokal default).
     *
     * @return array{format: string, sha256: string, base64: string}|null
     */
    private function documentPayload(CoretaxExportBatch $batch): ?array
    {
        $path = trim((string) $batch->storage_path);

        if ($path === '') {
            return null;
        }

        $disk = Storage::disk((string) $batch->storage_disk);

        if (! $disk->exists($path)) {
            return null;
        }

        $content = $disk->get($path);

        if (! is_string($content)) {
            return null;
        }

        return [
            'format' => str_ends_with((string) $batch->export_type, '_xml') ? 'xml' : 'csv',
            'sha256' => hash('sha256', $content),
            'base64' => base64_encode($content),
        ];
    }

    /**
     * @return array{status: string, external_reference: string|null, response_code: string|null, response_summary: string|null}
     */
    private function result(string $status, ?string $reference, ?string $code, ?string $summary): array
    {
        return [
            'status' => $status,
            'external_reference' => $reference,
            'response_code' => $code,
            'response_summary' => $summary !== null ? Str::limit($summary, self::SUMMARY_MAX_LENGTH) : null,
        ];
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (is_string($value) || is_numeric($value)) {
            $string = trim((string) $value);

            return $string !== '' ? $string : null;
        }

        return null;
    }
}

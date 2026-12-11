<?php

namespace Tests\Support;

use App\Contracts\Pjap\PjapSubmissionDriver;
use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportBatch;
use App\Models\PjapConfig;

/**
 * Driver uji yang melempar `ApiErrorException` (SSRF/DNS-rebinding send-time) selama URL masih
 * memuat `/blocked`, lalu sukses setelah admin memperbaiki endpoint.
 */
class PjapRetryableThrowingDriver implements PjapSubmissionDriver
{
    public function driverKey(): string
    {
        return 'ssrf_test';
    }

    public function submit(PjapConfig $config, CoretaxExportBatch $batch, string $idempotencyKey): array
    {
        if (str_contains((string) $config->endpoint_url, '/blocked')) {
            throw ApiErrorException::translated(422, 'webhook.url_ip_not_allowed', 'webhook.url_ip_not_allowed');
        }

        return [
            'status' => 'accepted',
            'external_reference' => 'PJAP-RETRY-OK',
            'response_code' => '00',
            'response_summary' => 'Diterima setelah endpoint diperbaiki',
        ];
    }
}

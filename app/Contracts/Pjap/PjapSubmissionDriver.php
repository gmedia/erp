<?php

declare(strict_types=1);

namespace App\Contracts\Pjap;

use App\Models\CoretaxExportBatch;
use App\Models\PjapConfig;

/**
 * Kontrak adapter pengiriman batch ekspor Coretax ke PJAP (T5B-PR11, #1303).
 *
 * Inti ERP tidak pernah menyebut vendor PJAP tertentu. Adapter konkret didaftarkan lewat
 * `config('pjap.drivers')` (atau driver bawaan `generic_https`) dan hanya dipakai bila
 * `PjapConfig::is_active` bernilai true. Ekspor XML/CSV mandiri tetap jalur utama.
 */
interface PjapSubmissionDriver
{
    /**
     * Kunci driver yang dicocokkan dengan `pjap_configs.driver`.
     */
    public function driverKey(): string;

    /**
     * Kirim satu batch yang SUDAH lolos gerbang U6 ke PJAP. Implementasi tidak boleh
     * mengubah status batch; seluruh pencatatan hasil dilakukan oleh action pemanggil.
     *
     * @return array{
     *     status: string,
     *     external_reference: string|null,
     *     response_code: string|null,
     *     response_summary: string|null
     * } status salah satu: submitted, accepted, rejected, failed
     */
    public function submit(PjapConfig $config, CoretaxExportBatch $batch, string $idempotencyKey): array;
}

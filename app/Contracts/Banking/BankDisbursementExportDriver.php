<?php

declare(strict_types=1);

namespace App\Contracts\Banking;

use App\Models\ApDisbursementBatch;
use App\Models\ApDisbursementBatchItem;
use Illuminate\Support\Collection;

/**
 * Kontrak adapter ekspor instruksi pembayaran massal AP ke bank (Bank H2H, T5B-PR10 #1302).
 *
 * Inti ERP netral terhadap vendor/format bank: setiap format (CSV korporat standar,
 * ISO 20022 pain.001, atau format spesifik bank) adalah adapter terpisah yang
 * didaftarkan pada App\Services\Banking\BankDisbursementExportManager.
 */
interface BankDisbursementExportDriver
{
    /**
     * Kunci stabil yang disimpan pada `ap_disbursement_batches.export_driver`.
     */
    public function driverKey(): string;

    public function fileExtension(): string;

    public function mimeType(): string;

    /**
     * Bangun isi berkas instruksi secara deterministik (urutan baris stabil) agar
     * checksum SHA-256 dapat diverifikasi ulang saat unduhan.
     *
     * @param  Collection<int, ApDisbursementBatchItem>  $items
     */
    public function build(ApDisbursementBatch $batch, Collection $items): string;
}

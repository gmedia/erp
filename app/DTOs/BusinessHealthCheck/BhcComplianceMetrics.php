<?php

declare(strict_types=1);

namespace App\DTOs\BusinessHealthCheck;

/**
 * Metrik kepatuhan D6 (BHC-PR3, #1211): dokumen pajak tertunggak, ketepatan bayar tagihan, integritas buku besar.
 */
final readonly class BhcComplianceMetrics
{
    public function __construct(
        public int $draftTaxInvoicesOverdue = 0,
        public int $unremittedWithholdingSlips = 0,
        /** Jumlah dokumen pajak (faktur + bukti potong) s.d. akhir periode; 0 = modul pajak belum dipakai. */
        public int $taxDocumentCount = 0,
        public int $billsDue = 0,
        public int $billsPaidOnTime = 0,
        /** Total debit - total kredit seluruh jurnal posted perusahaan s.d. akhir periode. */
        public string $trialBalanceDifference = '0.00',
        public int $priorDraftJournalEntries = 0,
        /** Jumlah jurnal (semua status) sebelum bulan `periodEnd`; 0 = belum ada bulan lampau yang perlu ditutup. */
        public int $priorJournalEntries = 0,
    ) {}
}

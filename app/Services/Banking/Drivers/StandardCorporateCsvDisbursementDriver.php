<?php

declare(strict_types=1);

namespace App\Services\Banking\Drivers;

use App\Contracts\Banking\BankDisbursementExportDriver;
use App\Models\ApDisbursementBatch;
use Illuminate\Support\Collection;

/**
 * Adapter CSV korporat standar yang netral vendor (T5B-PR10 #1302).
 *
 * Format sengaja generik (bukan format bank tertentu): header kolom stabil, satu baris
 * per pembayaran, urutan baris deterministik (ap_payment_id), dan nominal diformat murni
 * dengan BCMath tanpa cast float. Checksum SHA-256 berkas dapat diverifikasi ulang.
 *
 * Kolom: payment_number, beneficiary_name, beneficiary_bank_code,
 * beneficiary_account_number, amount, currency, reference_note.
 */
class StandardCorporateCsvDisbursementDriver implements BankDisbursementExportDriver
{
    public const DRIVER_KEY = 'standard_corporate_csv';

    /** @var list<string> */
    private const HEADER = [
        'payment_number',
        'beneficiary_name',
        'beneficiary_bank_code',
        'beneficiary_account_number',
        'amount',
        'currency',
        'reference_note',
    ];

    public function driverKey(): string
    {
        return self::DRIVER_KEY;
    }

    public function fileExtension(): string
    {
        return 'csv';
    }

    public function mimeType(): string
    {
        return 'text/csv';
    }

    public function build(ApDisbursementBatch $batch, Collection $items): string
    {
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return '';
        }

        try {
            fputcsv($handle, self::HEADER, ',', '"', '', "\r\n");

            foreach ($items->sortBy('ap_payment_id')->values() as $item) {
                fputcsv($handle, [
                    $this->text($item->apPayment->payment_number ?? 'AP-' . $item->ap_payment_id),
                    $this->text($item->beneficiary_name),
                    $this->text((string) ($item->beneficiary_bank_code ?? '')),
                    $this->text($item->beneficiary_account_number),
                    $this->amount($item->amount),
                    strtoupper((string) $batch->currency),
                    $this->text((string) ($item->reference_note ?? '')),
                ], ',', '"', '', "\r\n");
            }

            rewind($handle);
            $content = stream_get_contents($handle);

            return $content === false ? '' : $content;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Normalisasi nominal dengan BCMath murni (tanpa cast float).
     * PHP 8.4: nilai `''` (string kosong) dijaga eksplisit sebelum bcadd.
     */
    private function amount(mixed $value): string
    {
        $amount = $value === null ? '' : (string) $value;

        return bcadd($amount === '' ? '0' : $amount, '0', 2);
    }

    /**
     * Bersihkan teks bebas dari karakter kontrol dan cegah CSV formula injection.
     * Nomor rekening/kode bank tidak melewati metode ini karena sudah divalidasi ketat.
     */
    private function text(string $value): string
    {
        $clean = trim((string) preg_replace('/[\r\n\t]+/', ' ', $value));

        if ($clean !== '' && in_array($clean[0], ['=', '+', '-', '@'], true)) {
            return "'" . $clean;
        }

        return $clean;
    }
}

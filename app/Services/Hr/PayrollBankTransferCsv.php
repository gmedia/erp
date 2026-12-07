<?php

namespace App\Services\Hr;

use App\Models\PayrollRun;
use App\Support\Privacy\PiiMasker;
use RuntimeException;

/**
 * CSV transfer bank gaji (T3A-PR5a, #1055).
 *
 * - Sel teks berawalan `=`, `+`, `-`, `@`, tab, atau CR dinetralkan (apostrof di depan) agar tidak
 *   dieksekusi sebagai formula spreadsheet. Angka nominal selalu positif sehingga tidak bertanda.
 * - Nomor rekening penuh hanya bila `$revealAccountNumbers`; selain itu masked (4 digit terakhir).
 * - Hanya item dengan `net_pay > 0` yang masuk (lebih bayar/nol tidak ditransfer).
 */
final class PayrollBankTransferCsv
{
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public function render(PayrollRun $run, bool $revealAccountNumbers): string
    {
        $stream = fopen('php://temp', 'w+');

        if ($stream === false) {
            throw new RuntimeException('Gagal membuka stream CSV transfer bank.');
        }

        try {
            fputcsv($stream, ['document_number', 'employee_code', 'employee_name', 'bank_name', 'account_holder', 'account_number', 'amount', 'currency', 'remark'], ',', '"', '\\', "\n");

            $items = $run->items()->with(['employee.hrProfile'])->where('net_pay', '>', 0)->orderBy('id')->get();

            foreach ($items as $item) {
                $employee = $item->employee;
                $account = $revealAccountNumbers
                    ? (string) $employee?->hrProfile?->bank_account_number_encrypted
                    : (string) PiiMasker::mask($item->bank_account_last4, 10);

                fputcsv($stream, array_map($this->neutralize(...), [
                    $run->document_number,
                    (string) $employee?->employee_id,
                    (string) $employee?->name,
                    (string) $item->bank_name,
                    (string) $item->bank_account_holder,
                    $account,
                    (string) $item->net_pay,
                    'IDR',
                    sprintf('Gaji %04d-%02d', $run->period_year, $run->period_month),
                ]), ',', '"', '\\', "\n");
            }

            rewind($stream);
            $content = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if ($content === false) {
            throw new RuntimeException('Gagal membaca stream CSV transfer bank.');
        }

        return $content;
    }

    private function neutralize(string $text): string
    {
        if ($text === '' || ! in_array($text[0], self::FORMULA_PREFIXES, true)) {
            return $text;
        }

        return "'" . $text;
    }
}

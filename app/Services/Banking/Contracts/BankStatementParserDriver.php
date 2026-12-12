<?php

namespace App\Services\Banking\Contracts;

use InvalidArgumentException;

/**
 * Kontrak driver parser mutasi bank (T5B-PR8, #1300).
 *
 * Implementasi harus netral format dan tidak bergantung pada satu bank tertentu.
 * Nilai uang selalu berupa string desimal 2 angka (hasil BCMath), bukan float.
 */
interface BankStatementParserDriver
{
    /**
     * Nama stabil driver yang disimpan di `bank_statement_imports.driver`.
     */
    public function name(): string;

    /**
     * Parse isi berkas statement menjadi baris terstruktur.
     *
     * @param  array<string, mixed>  $options  Opsi format (mis. mapping kolom, delimiter).
     * @return list<array{
     *     transaction_date: string,
     *     value_date: string|null,
     *     reference_number: string|null,
     *     description: string,
     *     debit_amount: string,
     *     credit_amount: string,
     *     running_balance: string|null
     * }>
     *
     * @throws InvalidArgumentException Bila header/kolom wajib tidak ada atau baris tidak valid.
     */
    public function parse(string $contents, array $options = []): array;
}

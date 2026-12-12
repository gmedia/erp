<?php

namespace Tests\Support\Banking;

use App\Services\Banking\Contracts\BankStatementParserDriver;

/**
 * Driver parser kustom untuk membuktikan registry `banking.statement_drivers.*`
 * dapat diperluas tanpa mengubah inti ERP (T5B-PR8, #1300).
 */
final class CustomFixedBankStatementParser implements BankStatementParserDriver
{
    public function name(): string
    {
        return 'custom_fixed';
    }

    /**
     * @return list<array{
     *     transaction_date: string,
     *     value_date: string|null,
     *     reference_number: string|null,
     *     description: string,
     *     debit_amount: string,
     *     credit_amount: string,
     *     running_balance: string|null
     * }>
     */
    public function parse(string $contents, array $options = []): array
    {
        return [[
            'transaction_date' => '2026-02-01',
            'value_date' => null,
            'reference_number' => 'CUSTOM-1',
            'description' => 'Custom driver row',
            'debit_amount' => '0.00',
            'credit_amount' => '100.00',
            'running_balance' => null,
        ]];
    }
}

<?php

namespace App\Services\Banking;

use App\Services\Banking\Contracts\BankStatementParserDriver;
use InvalidArgumentException;

/**
 * Registry driver parser mutasi bank (T5B-PR8, #1300).
 *
 * Driver bawaan hanya `standard_csv` (netral format). Adapter bank spesifik dapat
 * ditambahkan lewat config `banking.statement_drivers.{name}` tanpa mengubah inti ERP.
 */
class BankStatementParserManager
{
    /**
     * @var array<string, class-string<BankStatementParserDriver>>
     */
    private const DEFAULT_DRIVERS = [
        'standard_csv' => StandardCsvBankStatementParser::class,
    ];

    public function driver(?string $name = null): BankStatementParserDriver
    {
        $name = $name !== null && $name !== '' ? $name : 'standard_csv';

        $configured = config('banking.statement_drivers.' . $name);
        $class = is_string($configured) && $configured !== ''
            ? $configured
            : (self::DEFAULT_DRIVERS[$name] ?? null);

        if (! is_string($class) || ! is_a($class, BankStatementParserDriver::class, true)) {
            throw new InvalidArgumentException("Unsupported bank statement parser driver [{$name}].");
        }

        /** @var BankStatementParserDriver $driver */
        $driver = app($class);

        return $driver;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $configured = config('banking.statement_drivers', []);
        $names = is_array($configured) ? array_keys($configured) : [];

        return array_values(array_unique([...array_keys(self::DEFAULT_DRIVERS), ...array_map(strval(...), $names)]));
    }
}

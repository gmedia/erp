<?php

declare(strict_types=1);

namespace App\Services\Banking;

use App\Contracts\Banking\BankDisbursementExportDriver;
use App\Exceptions\ApiErrorException;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Me-resolve adapter ekspor instruksi pembayaran massal AP dari registri
 * `config('bank-disbursements.drivers')` serta pendaftaran runtime lewat extend().
 * Inti ERP tidak pernah menyebut bank atau format vendor tertentu.
 */
#[Singleton]
class BankDisbursementExportManager
{
    /** @var array<string, callable|string> */
    private array $resolvers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  callable(Container): BankDisbursementExportDriver|string  $resolver  callable atau FQCN adapter
     */
    public function extend(string $driverKey, callable|string $resolver): static
    {
        $this->resolvers[$driverKey] = $resolver;

        return $this;
    }

    public function has(string $driverKey): bool
    {
        return $this->resolverFor($driverKey) !== null;
    }

    /**
     * @return list<string>
     */
    public function driverKeys(): array
    {
        $registered = config('bank-disbursements.drivers', []);
        $configured = is_array($registered) ? array_keys($registered) : [];

        return array_values(array_unique([...$configured, ...array_keys($this->resolvers)]));
    }

    public function driver(string $driverKey): BankDisbursementExportDriver
    {
        $resolver = $this->resolverFor($driverKey);

        if ($resolver === null) {
            throw ApiErrorException::translated(
                422,
                'banking.h2h_driver_not_registered',
                'banking.h2h_driver_not_registered',
                ['driver' => $driverKey],
            );
        }

        $driver = is_string($resolver) ? $this->container->make($resolver) : $resolver($this->container);

        if (! $driver instanceof BankDisbursementExportDriver) {
            throw new LogicException("Bank disbursement export driver [{$driverKey}] must implement " . BankDisbursementExportDriver::class . '.');
        }

        return $driver;
    }

    private function resolverFor(string $driverKey): callable|string|null
    {
        if (isset($this->resolvers[$driverKey])) {
            return $this->resolvers[$driverKey];
        }

        $registered = config('bank-disbursements.drivers', []);
        $class = is_array($registered) ? ($registered[$driverKey] ?? null) : null;

        return is_string($class) && $class !== '' ? $class : null;
    }
}

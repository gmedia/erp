<?php

declare(strict_types=1);

namespace App\Services\PaymentGateway;

use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\Exceptions\ApiErrorException;
use App\Models\PaymentGatewayConfig;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * Me-resolve adapter payment gateway dari registri `config('payment-gateways.drivers')`
 * serta pendaftaran runtime lewat extend(). Inti ERP tidak pernah menyebut penyedia tertentu.
 */
#[Singleton]
class PaymentGatewayManager
{
    /** @var array<string, callable|string> */
    private array $resolvers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  callable(Container): PaymentGatewayDriver|string  $resolver  callable atau FQCN adapter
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

    public function driver(string $driverKey): PaymentGatewayDriver
    {
        $resolver = $this->resolverFor($driverKey);

        if ($resolver === null) {
            throw ApiErrorException::translated(
                422,
                'payment_gateway.driver_not_registered',
                'payment_gateway_api.driver_not_registered',
                ['driver' => $driverKey],
            );
        }

        $driver = is_string($resolver) ? $this->container->make($resolver) : $resolver($this->container);

        if (! $driver instanceof PaymentGatewayDriver) {
            throw new LogicException("Payment gateway driver [{$driverKey}] must implement " . PaymentGatewayDriver::class . '.');
        }

        return $driver;
    }

    public function forConfig(PaymentGatewayConfig $config): PaymentGatewayDriver
    {
        return $this->driver($config->driver);
    }

    private function resolverFor(string $driverKey): callable|string|null
    {
        if (isset($this->resolvers[$driverKey])) {
            return $this->resolvers[$driverKey];
        }

        $registered = config('payment-gateways.drivers', []);
        $class = is_array($registered) ? ($registered[$driverKey] ?? null) : null;

        return is_string($class) && $class !== '' ? $class : null;
    }
}

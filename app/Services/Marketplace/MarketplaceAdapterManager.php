<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Models\MarketplaceConnection;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * Me-resolve adapter marketplace berdasarkan `provider` koneksi.
 *
 * Implementasi penyedia dipasang sebagai paket opsional (PR2) lewat config
 * `marketplace.adapters` atau pendaftaran runtime `extend()`.
 */
#[Singleton]
class MarketplaceAdapterManager
{
    /**
     * @var array<string, callable|string>
     */
    private array $resolvers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  callable(Container): MarketplaceAdapter|string  $resolver
     */
    public function extend(string $provider, callable|string $resolver): static
    {
        $this->resolvers[$provider] = $resolver;

        return $this;
    }

    public function has(string $provider): bool
    {
        return $this->resolverFor($provider) !== null;
    }

    public function adapter(string $provider): MarketplaceAdapter
    {
        $resolver = $this->resolverFor($provider);

        if ($resolver === null) {
            throw new InvalidArgumentException("Unsupported marketplace adapter [{$provider}].");
        }

        $adapter = is_string($resolver) ? $this->container->make($resolver) : $resolver($this->container);

        if (! $adapter instanceof MarketplaceAdapter) {
            throw new LogicException(
                "Marketplace adapter [{$provider}] must implement " . MarketplaceAdapter::class . '.',
            );
        }

        return $adapter;
    }

    public function driver(string $provider): MarketplaceAdapter
    {
        return $this->adapter($provider);
    }

    public function resolve(string $provider): MarketplaceAdapter
    {
        return $this->adapter($provider);
    }

    public function forProvider(string $provider): MarketplaceAdapter
    {
        return $this->adapter($provider);
    }

    public function resolveAdapter(string $provider): MarketplaceAdapter
    {
        return $this->adapter($provider);
    }

    public function forConnection(MarketplaceConnection $connection): MarketplaceAdapter
    {
        return $this->adapter($connection->provider);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $configured = config('marketplace.adapters', []);
        $names = is_array($configured) ? array_keys($configured) : [];

        return array_values(array_unique([
            ...array_keys($this->defaultAdapters()),
            ...array_map(strval(...), $names),
            ...array_keys($this->resolvers),
        ]));
    }

    /**
     * Adapter bawaan per provider. Sengaja kosong sampai implementasi penyedia (PR2) dipasang.
     *
     * @return array<string, class-string<MarketplaceAdapter>>
     */
    private function defaultAdapters(): array
    {
        return [];
    }

    private function resolverFor(string $provider): callable|string|null
    {
        if (isset($this->resolvers[$provider])) {
            return $this->resolvers[$provider];
        }

        $configured = config('marketplace.adapters', []);
        if (is_array($configured) && isset($configured[$provider]) && is_string($configured[$provider]) && $configured[$provider] !== '') {
            return $configured[$provider];
        }

        return $this->defaultAdapters()[$provider] ?? null;
    }
}

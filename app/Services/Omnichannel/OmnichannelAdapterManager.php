<?php

declare(strict_types=1);

namespace App\Services\Omnichannel;

use App\Models\OmnichannelChannel;
use App\Services\Omnichannel\Adapters\EmailChannelAdapter;
use App\Services\Omnichannel\Adapters\WhatsAppCloudAdapter;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * Me-resolve adapter omnichannel berdasarkan `channel_type`.
 *
 * Adapter bawaan WhatsApp Cloud API dan Email dapat diganti lewat config
 * `omnichannel.adapters` atau pendaftaran runtime `extend()`.
 */
#[Singleton]
class OmnichannelAdapterManager
{
    /**
     * @var array<string, class-string<OmnichannelChannelAdapter>>
     */
    private const DEFAULT_ADAPTERS = [
        OmnichannelChannel::TYPE_WHATSAPP => WhatsAppCloudAdapter::class,
        OmnichannelChannel::TYPE_EMAIL => EmailChannelAdapter::class,
    ];

    /**
     * @var array<string, callable|string>
     */
    private array $resolvers = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  callable(Container): OmnichannelChannelAdapter|string  $resolver
     */
    public function extend(string $channelType, callable|string $resolver): static
    {
        $this->resolvers[$channelType] = $resolver;

        return $this;
    }

    public function has(string $channelType): bool
    {
        return $this->resolverFor($channelType) !== null;
    }

    public function adapter(string $channelType): OmnichannelChannelAdapter
    {
        $resolver = $this->resolverFor($channelType);

        if ($resolver === null) {
            throw new InvalidArgumentException("Unsupported omnichannel adapter [{$channelType}].");
        }

        $adapter = is_string($resolver) ? $this->container->make($resolver) : $resolver($this->container);

        if (! $adapter instanceof OmnichannelChannelAdapter) {
            throw new LogicException(
                "Omnichannel adapter [{$channelType}] must implement " . OmnichannelChannelAdapter::class . '.',
            );
        }

        return $adapter;
    }

    public function driver(string $channelType): OmnichannelChannelAdapter
    {
        return $this->adapter($channelType);
    }

    public function resolve(string $channelType): OmnichannelChannelAdapter
    {
        return $this->adapter($channelType);
    }

    public function forType(string $channelType): OmnichannelChannelAdapter
    {
        return $this->adapter($channelType);
    }

    public function forChannelType(string $channelType): OmnichannelChannelAdapter
    {
        return $this->adapter($channelType);
    }

    public function resolveAdapter(string $channelType): OmnichannelChannelAdapter
    {
        return $this->adapter($channelType);
    }

    public function forChannel(OmnichannelChannel $channel): OmnichannelChannelAdapter
    {
        return $this->adapter($channel->channel_type);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        $configured = config('omnichannel.adapters', []);
        $names = is_array($configured) ? array_keys($configured) : [];

        return array_values(array_unique([
            ...array_keys(self::DEFAULT_ADAPTERS),
            ...array_map(strval(...), $names),
            ...array_keys($this->resolvers),
        ]));
    }

    private function resolverFor(string $channelType): callable|string|null
    {
        if (isset($this->resolvers[$channelType])) {
            return $this->resolvers[$channelType];
        }

        $configured = config('omnichannel.adapters', []);
        if (is_array($configured) && isset($configured[$channelType]) && is_string($configured[$channelType]) && $configured[$channelType] !== '') {
            return $configured[$channelType];
        }

        return self::DEFAULT_ADAPTERS[$channelType] ?? null;
    }
}

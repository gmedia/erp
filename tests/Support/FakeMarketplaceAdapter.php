<?php

namespace Tests\Support;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use Closure;
use Illuminate\Http\Request;
use Throwable;

/**
 * Adapter marketplace palsu yang dapat dikonfigurasi untuk tes layanan/webhook PR2.
 */
class FakeMarketplaceAdapter implements MarketplaceAdapter
{
    public bool $verifyWebhookResult = true;

    /**
     * @var (Closure(Request, MarketplaceConnection): bool)|null
     */
    public ?Closure $verifyWebhook = null;

    public int $verifyCalls = 0;

    /**
     * @var list<array<string, mixed>>
     */
    public array $orders = [];

    public ?Throwable $parseOrderWebhookException = null;

    /**
     * @var list<array<string, mixed>>
     */
    public array $fetchedOrders = [];

    /**
     * @var array<string, mixed>
     */
    public array $fetchOrdersOptions = [];

    public ?Throwable $fetchOrdersException = null;

    /**
     * @var list<array{connection: MarketplaceConnection, mapping: MarketplaceProductMapping, stock: int}>
     */
    public array $stockPushes = [];

    /**
     * @var list<array{connection: MarketplaceConnection, mapping: MarketplaceProductMapping, price: float}>
     */
    public array $pricePushes = [];

    /**
     * @var array<string, bool|Throwable>
     */
    public array $stockResults = [];

    /**
     * @var array<string, bool|Throwable>
     */
    public array $priceResults = [];

    public bool $testConnectionResult = true;

    public int $testConnectionCalls = 0;

    public function verifyWebhook(Request $request, MarketplaceConnection $connection): bool
    {
        $this->verifyCalls++;

        if ($this->verifyWebhook !== null) {
            return ($this->verifyWebhook)($request, $connection);
        }

        return $this->verifyWebhookResult;
    }

    public function parseOrderWebhook(array $payload): array
    {
        if ($this->parseOrderWebhookException !== null) {
            throw $this->parseOrderWebhookException;
        }

        return $this->orders;
    }

    public function pushStock(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int $stock,
    ): bool {
        $this->stockPushes[] = [
            'connection' => $connection,
            'mapping' => $mapping,
            'stock' => $stock,
        ];

        $result = $this->stockResults[$mapping->external_product_id] ?? true;

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    public function pushPrice(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        float $price,
    ): bool {
        $this->pricePushes[] = [
            'connection' => $connection,
            'mapping' => $mapping,
            'price' => $price,
        ];

        $result = $this->priceResults[$mapping->external_product_id] ?? true;

        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }

    public function fetchOrders(MarketplaceConnection $connection, array $options = []): array
    {
        $this->fetchOrdersOptions = $options;

        if ($this->fetchOrdersException !== null) {
            throw $this->fetchOrdersException;
        }

        return $this->fetchedOrders;
    }

    public function testConnection(MarketplaceConnection $connection): bool
    {
        $this->testConnectionCalls++;

        return $this->testConnectionResult;
    }
}

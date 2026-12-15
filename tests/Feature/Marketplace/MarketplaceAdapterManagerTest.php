<?php

use App\Models\MarketplaceConnection;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use Illuminate\Contracts\Container\Container;
use Tests\Support\MarketplaceAdapterTestFake;

uses()->group('marketplace');

describe('Kontrak MarketplaceAdapter', function () {
    it('mendefinisikan method kanonis yang dibutuhkan adapter PR2', function () {
        $reflection = new ReflectionClass(MarketplaceAdapter::class);
        $methods = array_map(fn (ReflectionMethod $method): string => $method->getName(), $reflection->getMethods());

        expect($methods)->toContain(
            'verifyWebhook',
            'parseOrderWebhook',
            'pushStock',
            'pushPrice',
            'fetchOrders',
            'testConnection',
        );
    });
});

describe('MarketplaceAdapterManager', function () {
    it('me-resolve adapter berdasarkan provider lewat extend', function () {
        $manager = new MarketplaceAdapterManager(app());
        $fake = new MarketplaceAdapterTestFake;

        $returned = $manager->extend('shopee', fn (Container $container): MarketplaceAdapter => $fake);

        expect($returned)->toBe($manager)
            ->and($manager->has('shopee'))->toBeTrue()
            ->and($manager->adapter('shopee'))->toBe($fake)
            ->and($manager->driver('shopee'))->toBe($fake)
            ->and($manager->resolve('shopee'))->toBe($fake)
            ->and($manager->forProvider('shopee'))->toBe($fake)
            ->and($manager->resolveAdapter('shopee'))->toBe($fake)
            ->and($manager->forConnection(new MarketplaceConnection(['provider' => 'shopee'])))->toBe($fake)
            ->and($manager->names())->toContain('shopee');
    });

    it('menolak provider yang tidak dikenal', function () {
        $manager = new MarketplaceAdapterManager(app());

        expect($manager->has('unknown_marketplace'))->toBeFalse()
            ->and(fn () => $manager->adapter('unknown_marketplace'))
            ->toThrow(InvalidArgumentException::class, 'Unsupported marketplace adapter [unknown_marketplace].');
    });

    it('menolak resolver yang tidak menghasilkan adapter', function () {
        $manager = new MarketplaceAdapterManager(app());
        $manager->extend('custom', fn (): string => stdClass::class);

        expect(fn () => $manager->adapter('custom'))
            ->toThrow(LogicException::class, 'must implement');
    });

    it('me-resolve adapter dari config marketplace.adapters', function () {
        config(['marketplace.adapters' => [
            'shopee' => MarketplaceAdapterTestFake::class,
            'lazada' => '',
            'tokopedia' => 123,
        ]]);

        $manager = new MarketplaceAdapterManager(app());

        expect($manager->names())->toContain('shopee', 'lazada', 'tokopedia')
            ->and($manager->adapter('shopee'))->toBeInstanceOf(MarketplaceAdapterTestFake::class)
            ->and($manager->has('lazada'))->toBeFalse()
            ->and($manager->has('tokopedia'))->toBeFalse();
    });
});

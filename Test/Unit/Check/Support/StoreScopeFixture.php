<?php

/**
 * IronCart_Scan — store-scope fixture for unit tests.
 *
 * Magento's scoped-config rules in miniature, for tests that need to know
 * which store a value was read for:
 *
 *   - a store value falls back to its website, then to default scope;
 *   - a store-scope read with no store code uses the current store.
 *
 * Three stores: 0 is the admin store (current when Magento cron runs a
 * job), 1 is the default store view (current for `bin/magento`), 2 belongs
 * to a second website.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Support;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;

final class StoreScopeFixture
{
    public const ADMIN = 0;
    public const DEFAULT_VIEW = 1;
    public const SECOND_WEBSITE = 2;

    /**
     * @param \Closure(class-string): MockObject $createMock
     * @param array<string, array<string, string>> $config Values by scope: `default`, `websites/1`, `stores/0`, ...
     */
    public function __construct(
        private readonly \Closure $createMock,
        private readonly int $currentStoreId,
        private readonly array $config
    ) {
    }

    public function scopeConfig(): ScopeConfigInterface
    {
        $value = fn (string $path, string $scope = 'default', mixed $code = null): ?string => $scope === 'default'
            ? $this->config['default'][$path] ?? null
            : $this->storeValue($path, (int) ($code ?? $this->currentStoreId));

        $scopeConfig = ($this->createMock)(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback($value);
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (mixed ...$arguments): bool => (bool) $value(...$arguments)
        );

        return $scopeConfig;
    }

    public function storeManager(): StoreManagerInterface
    {
        $manager = ($this->createMock)(StoreManagerInterface::class);
        $manager->method('getStore')->willReturn($this->store($this->currentStoreId));
        $manager->method('getDefaultStoreView')->willReturn($this->store(self::DEFAULT_VIEW));

        return $manager;
    }

    private function store(int $id): Store
    {
        $store = ($this->createMock)(Store::class);
        $store->method('getId')->willReturn($id);
        $store->method('getBaseUrl')->willReturn($this->storeValue('web/unsecure/base_url', $id));

        return $store;
    }

    private function storeValue(string $path, int $storeId): ?string
    {
        // In this fixture a store has the same ID as its website.
        return $this->config['stores/' . $storeId][$path]
            ?? $this->config['websites/' . $storeId][$path]
            ?? $this->config['default'][$path]
            ?? null;
    }
}

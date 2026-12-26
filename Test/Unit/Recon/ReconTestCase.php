<?php

/**
 * IronCart_Scan — shared fixtures for the Recon sender tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Model\ModuleVersion;
use IronCart\Scan\Recon\ConnectionConfig;
use IronCart\Scan\Recon\EventBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Builds the sender's collaborators from plain arrays.
 */
abstract class ReconTestCase extends TestCase
{
    protected const STORE_ID = '11111111-2222-4333-8444-555555555555';
    protected const SECRET = 'unit-test-secret-not-a-real-key-0123456789';
    protected const CONNECTION_KEY = 'icr1.' . self::STORE_ID . '.' . self::SECRET;

    protected const PUBLIC_URL = 'https://shop.example.com/';
    protected const ADMIN_URL = 'https://admin-only.example.net/';

    protected function setUp(): void
    {
        putenv(ConnectionConfig::ENV_CONNECTION_KEY);
    }

    protected function tearDown(): void
    {
        putenv(ConnectionConfig::ENV_CONNECTION_KEY);
    }

    /**
     * Scope config as it behaves during Magento cron: the current store and
     * website are the admin ones (ID 0), so a scoped read without a code
     * resolves to them. Store and website values fall back to the default.
     *
     * @param array<string,array<string,string>> $values Scope ('default',
     *        'websites/1', 'stores/0') => path => value.
     */
    protected function scopeConfig(array $values): ScopeConfigInterface
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static function (string $path, string $scope = 'default', $code = null) use ($values): ?string {
                $scopes = match ($scope) {
                    'website', 'websites' => ['websites/' . (int) $code],
                    'store', 'stores' => ['stores/' . (int) $code],
                    default => [],
                };
                foreach ([...$scopes, 'default'] as $candidate) {
                    if (isset($values[$candidate][$path])) {
                        return $values[$candidate][$path];
                    }
                }
                return null;
            }
        );

        return $scopeConfig;
    }

    /**
     * @param list<int> $websiteIds
     */
    protected function storeManager(array $websiteIds): StoreManagerInterface
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getWebsites')->willReturn(array_map(
            static fn (int $id): object => new class ($id) {
                public function __construct(private readonly int $id)
                {
                }

                public function getId(): int
                {
                    return $this->id;
                }
            },
            $websiteIds
        ));

        return $storeManager;
    }

    /**
     * An encryptor whose ciphertext is `enc:` plus the reversed text.
     */
    protected function encryptor(): EncryptorInterface
    {
        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(
            static fn (string $data): string => str_starts_with($data, 'enc:') ? strrev(substr($data, 4)) : ''
        );

        return $encryptor;
    }

    protected function encrypted(string $plain): string
    {
        return 'enc:' . strrev($plain);
    }

    protected function moduleVersion(string $version = '9.8.7'): ModuleVersion
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('getOne')->willReturn(['name' => 'IronCart_Scan', 'setup_version' => $version]);

        return new ModuleVersion($moduleList);
    }

    /**
     * @param array<string,array<string,string>>|null $config
     * @param list<int>                               $websiteIds
     */
    protected function eventBuilder(
        ?ComposerLockReader $reader = null,
        ?array $config = null,
        array $websiteIds = [1],
        string $edition = 'Community'
    ): EventBuilder {
        $metadata = $this->createMock(ProductMetadataInterface::class);
        $metadata->method('getVersion')->willReturn('2.4.8-p2');
        $metadata->method('getEdition')->willReturn($edition);

        return new EventBuilder(
            $this->scopeConfig($config ?? ['default' => ['web/secure/base_url' => self::PUBLIC_URL]]),
            $this->storeManager($websiteIds),
            $reader ?? new ComposerLockReader(__DIR__ . '/_files/composer-with-credentials.lock'),
            $metadata,
            $this->moduleVersion()
        );
    }
}

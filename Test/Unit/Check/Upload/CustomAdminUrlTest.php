<?php

/**
 * IronCart_Scan — the upload names the storefront, never a custom admin domain (#266).
 *
 * "Use Custom Admin URL" saves the admin URL as the base URL of store 0,
 * and Magento cron runs with store 0 current.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Upload;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\Runtime\Csp\CspMissingCheck;
use IronCart\Scan\Check\Runtime\Csp\CspProbeRunner;
use IronCart\Scan\Check\Runtime\MagentoModeReader;
use IronCart\Scan\Check\Runtime\MageModeCheck;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Model\ModuleVersion;
use IronCart\Scan\Test\Unit\Check\Runtime\Csp\FakeCspProbeClient;
use IronCart\Scan\Test\Unit\Check\Support\StoreScopeFixture;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\State;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\TestCase;

class CustomAdminUrlTest extends TestCase
{
    private const SHOP = 'https://shop.example.com/';
    private const B2B = 'https://b2b.example.com/';
    private const ADMIN = 'https://backoffice.example.net/';

    /**
     * @dataProvider stores
     *
     * @param array<string, array<string, string>> $config
     */
    public function testPayloadNamesTheStorefront(int $currentStore, array $config, string $expected): void
    {
        $payload = $this->payload(new StoreScopeFixture($this->createMock(...), $currentStore, $config));

        $this->assertSame(rtrim($expected, '/'), $payload['store']['base_url']);

        $evidence = array_column($payload['findings'], 'evidence', 'check_id');
        $this->assertSame($expected, $evidence['IC-020']['frontend_base_url']);
        $this->assertSame($expected, $evidence['IC-020']['admin_base_url']);
        $this->assertSame($expected, $evidence['IC-080']['probed_url']);

        $this->assertStringNotContainsString('backoffice', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, array{int, array<string, array<string, string>>, string}>
     */
    public static function stores(): array
    {
        $plain = ['default' => self::urls(self::SHOP)];
        $customAdmin = $plain + ['stores/0' => self::urls(self::ADMIN)];
        $websites = [
            'default' => self::urls('https://old.example.com/'),
            'websites/1' => self::urls(self::SHOP),
            'websites/2' => self::urls(self::B2B),
            'stores/0' => self::urls(self::ADMIN),
        ];

        return [
            'CLI, no custom admin URL' => [StoreScopeFixture::DEFAULT_VIEW, $plain, self::SHOP],
            'cron, no custom admin URL' => [StoreScopeFixture::ADMIN, $plain, self::SHOP],
            'CLI, custom admin URL' => [StoreScopeFixture::DEFAULT_VIEW, $customAdmin, self::SHOP],
            'cron, custom admin URL' => [StoreScopeFixture::ADMIN, $customAdmin, self::SHOP],
            'CLI, several websites' => [StoreScopeFixture::DEFAULT_VIEW, $websites, self::SHOP],
            'cron, several websites' => [StoreScopeFixture::ADMIN, $websites, self::SHOP],
            // MAGE_RUN_CODE selects another store for a CLI upload. It keeps
            // the URL it has always been uploaded under.
            'CLI, second website selected' => [StoreScopeFixture::SECOND_WEBSITE, $websites, self::B2B],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function urls(string $url): array
    {
        return ['web/unsecure/base_url' => $url, 'web/secure/base_url' => $url];
    }

    /**
     * Upload payload holding a finding from each check that records a base URL.
     *
     * @return array<string, mixed>
     */
    private function payload(StoreScopeFixture $stores): array
    {
        $storefront = new StorefrontStore($stores->storeManager());
        $mageMode = new MageModeCheck(
            $this->createConfiguredMock(MagentoModeReader::class, ['mode' => State::MODE_DEVELOPER]),
            $stores->scopeConfig(),
            $storefront
        );
        $csp = new CspMissingCheck(new CspProbeRunner(
            $storefront,
            $this->createMock(ModuleListInterface::class),
            new FakeCspProbeClient([])
        ));

        $builder = new UploadPayloadBuilder(
            $this->createMock(ProductMetadataInterface::class),
            new ComposerLockReader(__DIR__ . '/does-not-exist.lock'),
            $stores->scopeConfig(),
            $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-module-version']),
            $storefront
        );

        return $builder->build(array_merge($mageMode->run(), $csp->run()));
    }
}

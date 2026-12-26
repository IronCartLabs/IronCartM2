<?php

/**
 * IronCart_Scan — Recon event content tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Recon\EventBuilder;
use IronCart\Scan\Recon\PushException;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * @covers \IronCart\Scan\Recon\EventBuilder
 */
class EventBuilderTest extends ReconTestCase
{
    private const SECURE = 'web/secure/base_url';
    private const UNSECURE = 'web/unsecure/base_url';

    public function testBuildsExactlyTheDocumentedFields(): void
    {
        $events = $this->decode($this->eventBuilder()->build());

        self::assertSame([EventBuilder::EVENT_MODULES, EventBuilder::EVENT_HEALTH], array_keys($events));

        $modules = $events[EventBuilder::EVENT_MODULES];
        self::assertSame(['eventType', 'eventId', 'timestamp', 'store', 'modules'], array_keys($modules));
        self::assertSame('magento_recon.modules.reported', $modules['eventType']);
        self::assertSame(
            [
                'baseUrl' => 'https://shop.example.com',
                'baseUrls' => ['https://shop.example.com'],
                'magentoVersion' => '2.4.8-p2',
                'magentoEdition' => 'oss',
            ],
            $modules['store']
        );
        self::assertSame(
            [
                $this->module('acme/module-checkout', '3.1.4'),
                $this->module('magento/module-catalog', '104.0.8-p2'),
                $this->module('phpunit/phpunit', '10.5.38'),
            ],
            $modules['modules']
        );

        $health = $events[EventBuilder::EVENT_HEALTH];
        self::assertSame(
            ['eventType', 'eventId', 'timestamp', 'store', 'moduleVersion', 'status'],
            array_keys($health)
        );
        self::assertSame('magento_recon.health.reported', $health['eventType']);
        self::assertSame(
            ['baseUrl' => 'https://shop.example.com', 'baseUrls' => ['https://shop.example.com']],
            $health['store']
        );
        self::assertSame('9.8.7', $health['moduleVersion']);
        self::assertSame('ok', $health['status']);

        self::assertNotSame($modules['eventId'], $health['eventId']);
        foreach ($events as $event) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{8,128}$/', $event['eventId']);
            self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $event['timestamp']);
            self::assertEqualsWithDelta(time(), strtotime($event['timestamp']), 60);
        }
    }

    public function testLockfileUrlsAndCredentialsAreNeverSent(): void
    {
        $lock = (string) file_get_contents(__DIR__ . '/_files/composer-with-credentials.lock');
        $json = implode("\n", $this->eventBuilder()->build());

        $forbidden = [
            'git-fixture-token', 'dist-fixture-password', 'header-fixture-token', 'git-user', 'dist-user',
            'git.acme.example', 'repo.acme.example', 'notify.acme.example', 'repo.magento.com',
            'author@acme.example', 'Fixture Author',
            '1111111111111111111111111111111111111111', '2222222222222222222222222222222222222222',
        ];
        foreach ($forbidden as $text) {
            self::assertStringContainsString($text, $lock, 'the fixture must contain what the test looks for');
            self::assertStringNotContainsString($text, $json);
        }
    }

    public function testDistDataIsNeverRead(): void
    {
        $reader = $this->createMock(ComposerLockReader::class);
        $reader->method('packages')->willReturn(['acme/a' => '1.0.0']);
        $reader->expects(self::never())->method('packagesWithDist');

        self::assertCount(2, $this->eventBuilder($reader)->build());
    }

    /**
     * No admin data in this ticket (#254). Same normalisation as the server.
     */
    public function testNoKeyNamesAPersonAtAnyDepth(): void
    {
        $keys = [];
        $events = $this->decode($this->eventBuilder()->build());
        array_walk_recursive($events, static function ($_value, $key) use (&$keys): void {
            $keys[] = $key;
        });
        // array_walk_recursive() reports leaves only; add the containers.
        foreach ($events as $event) {
            $keys = [...$keys, ...array_keys($event)];
        }

        self::assertContains('moduleVersion', $keys);
        foreach ($keys as $key) {
            $normalised = (string) preg_replace('/[^a-z0-9]/', '', strtolower((string) $key));
            foreach (['username', 'email', 'userhash', 'firstname', 'lastname', 'password'] as $fragment) {
                self::assertStringNotContainsString($fragment, $normalised);
            }
        }
    }

    /**
     * "Use Custom Admin URL" stores the admin domain as the base URL of
     * store ID 0, and Magento cron runs as that store.
     */
    public function testACustomAdminUrlIsNeverSent(): void
    {
        $config = [
            'default' => [self::SECURE => self::PUBLIC_URL, self::UNSECURE => self::PUBLIC_URL],
            'websites/2' => [self::SECURE => 'https://second.example.com/'],
            'stores/0' => [self::SECURE => self::ADMIN_URL, self::UNSECURE => self::ADMIN_URL],
            // Not something Magento writes; proves website 0 is not read.
            'websites/0' => [self::SECURE => self::ADMIN_URL],
        ];
        self::assertSame(
            self::ADMIN_URL,
            $this->scopeConfig($config)->getValue(self::SECURE, ScopeInterface::SCOPE_STORE),
            'the fixture must reproduce the trap'
        );

        $bodies = $this->eventBuilder(null, $config, [0, 1, 2])->build();

        foreach ($this->decode($bodies) as $event) {
            self::assertSame('https://shop.example.com', $event['store']['baseUrl']);
            self::assertSame(
                ['https://shop.example.com', 'https://second.example.com'],
                $event['store']['baseUrls']
            );
        }
        self::assertStringNotContainsString('admin-only', implode('', $bodies));
    }

    /**
     * `baseUrl` has to be the URL the scan upload registers the store
     * under, and a domain only the admin uses must not be sent.
     *
     * @dataProvider storeUrls
     *
     * @param array<string,array<string,string>> $config
     * @param list<string>                       $baseUrls
     */
    public function testSendsTheUploadUrlAndNoAdminDomain(
        array $config,
        string $baseUrl,
        array $baseUrls,
        int $currentStoreId = 0
    ): void {
        $bodies = $this->eventBuilder(null, $config, [0, 1, 2], 'Community', $currentStoreId)->build();

        foreach ($this->decode($bodies) as $event) {
            self::assertSame($baseUrl, $event['store']['baseUrl']);
            self::assertSame($baseUrls, $event['store']['baseUrls']);
        }
        self::assertStringNotContainsString('admin-only', implode('', $bodies));

        $upload = new UploadPayloadBuilder(
            $this->createMock(ProductMetadataInterface::class),
            new ComposerLockReader(__DIR__ . '/_files/does-not-exist.lock'),
            $this->scopeConfig($config),
            $this->moduleVersion(),
            new StorefrontStore($this->storeManager([0, 1, 2], $currentStoreId))
        );
        self::assertSame($upload->build([])['store']['base_url'], $baseUrl);
    }

    /**
     * @return array<string,array{0:array<string,array<string,string>>,1:string,2:list<string>,3?:int}>
     */
    public static function storeUrls(): array
    {
        $shop = [self::SECURE => self::PUBLIC_URL];
        $second = [self::SECURE => 'https://second.example.com/'];
        $admin = [self::SECURE => self::ADMIN_URL];
        $shopUrl = 'https://shop.example.com';
        $secondUrl = 'https://second.example.com';

        return [
            'one URL for everything' => [['default' => $shop], $shopUrl, [$shopUrl]],
            'URL set only on the default store view, custom admin URL' => [
                [
                    'default' => [self::SECURE => 'https://old.example.com/'],
                    'stores/1' => $shop,
                    'stores/0' => $admin,
                ],
                $shopUrl,
                [$shopUrl, 'https://old.example.com'],
            ],
            'custom admin URL, several websites' => [
                ['default' => $shop, 'websites/2' => $second, 'stores/0' => $admin],
                $shopUrl,
                [$shopUrl, $secondUrl],
            ],
            'admin domain at default scope, public URLs per website' => [
                ['default' => $admin, 'websites/1' => $shop, 'websites/2' => $second],
                $shopUrl,
                [$shopUrl, $secondUrl],
            ],
            'admin domain at default scope, second website inherits it' => [
                ['default' => $admin, 'websites/1' => $shop],
                $shopUrl,
                [$shopUrl],
            ],
            'admin domain at default scope, public URL on the store view' => [
                ['default' => $admin, 'stores/1' => $shop],
                $shopUrl,
                [$shopUrl],
            ],
            'domain that exists only on another store view' => [
                ['default' => $shop, 'stores/2' => $second],
                $shopUrl,
                [$shopUrl],
            ],
            'second website selected with MAGE_RUN_CODE' => [
                ['default' => $shop, 'websites/2' => $second, 'stores/0' => $admin],
                $secondUrl,
                [$secondUrl, $shopUrl],
                2,
            ],
            // The admin is on shop.example.com here, and nothing in the
            // settings says that the first website is too.
            'the same, with the admin on the first website\'s domain' => [
                ['default' => $shop, 'websites/2' => $second],
                $secondUrl,
                [$secondUrl],
                2,
            ],
            'only the unsecure base URL is set' => [
                ['default' => [self::UNSECURE => self::PUBLIC_URL]],
                $shopUrl,
                [$shopUrl],
            ],
            'port and path' => [
                ['default' => [self::SECURE => 'https://Shop.example.com:443/en/']],
                'https://shop.example.com:443/en',
                [$shopUrl],
            ],
        ];
    }

    public function testBaseUrlsAreDistinctHttpsOrigins(): void
    {
        $config = [
            'default' => [self::SECURE => 'https://user:pw@Shop.Example.com:8443/store/?a=b#c'],
            'websites/2' => [self::SECURE => 'https://ONE.example.com:443/en/'],
            'websites/3' => [self::SECURE => 'https://one.example.com/fr/'],
            'websites/4' => [self::SECURE => 'http://insecure.example.com/'],
            'websites/5' => [self::SECURE => '{{base_url}}'],
        ];

        $events = $this->decode($this->eventBuilder(null, $config, [1, 2, 3, 4, 5])->build());

        self::assertSame(
            [
                'baseUrl' => 'https://shop.example.com:8443/store',
                'baseUrls' => ['https://shop.example.com:8443', 'https://one.example.com'],
            ],
            $events[EventBuilder::EVENT_HEALTH]['store']
        );
    }

    public function testAtMostFiftyBaseUrls(): void
    {
        $config = ['default' => [self::SECURE => self::PUBLIC_URL]];
        for ($id = 1; $id <= 60; $id++) {
            $config['websites/' . $id] = [self::SECURE => sprintf('https://w%d.example.com/', $id)];
        }

        $events = $this->decode($this->eventBuilder(null, $config, range(1, 60))->build());

        self::assertCount(50, $events[EventBuilder::EVENT_MODULES]['store']['baseUrls']);
    }

    /**
     * @dataProvider unusableBaseUrls
     */
    public function testRefusesAStoreUrlThatIsNotHttps(?string $url): void
    {
        $this->expectException(PushException::class);
        $this->expectExceptionMessage('web/secure/base_url');

        $this->eventBuilder(null, ['default' => $url === null ? [] : [self::SECURE => $url]])->build();
    }

    /**
     * @return array<string,array{?string}>
     */
    public static function unusableBaseUrls(): array
    {
        return [
            'not set' => [null],
            'http' => ['http://shop.example.com/'],
            'placeholder' => ['{{base_url}}'],
            'no host' => ['https:///path'],
        ];
    }

    /**
     * @dataProvider editions
     */
    public function testMapsTheEdition(string $edition, string $expected): void
    {
        $events = $this->decode($this->eventBuilder(null, null, [1], $edition)->build());

        self::assertSame($expected, $events[EventBuilder::EVENT_MODULES]['store']['magentoEdition']);
    }

    /**
     * @return list<array{string,string}>
     */
    public static function editions(): array
    {
        return [
            ['Community', 'oss'],
            ['Enterprise', 'commerce'],
            ['B2B', 'commerce'],
            ['Mage-OS', 'unknown'],
        ];
    }

    public function testOneThousandPackagesAreAllSent(): void
    {
        self::assertCount(1000, $this->modulesFor($this->packages('magento/module-', 1000)));
    }

    public function testDropsFirstPartyPackagesWhenOverTheLimit(): void
    {
        $modules = $this->modulesFor(
            $this->packages('acme/a', 997)
            + ['magento/magento2-base' => '2.4.8', 'magento/product-community-edition' => '2.4.8']
            + ['magento/framework' => '1', 'magento/framework-amqp' => '1']
            + ['magento/theme-frontend-luma' => '1', 'magento/language-de_de' => '1', 'magento/module-catalog' => '1']
        );

        $names = array_column($modules, 'name');
        self::assertCount(999, $names);
        self::assertContains('magento/magento2-base', $names);
        self::assertContains('magento/product-community-edition', $names);
        self::assertSame([], preg_grep('#^magento/(module-|framework|theme-|language-)#', $names));
    }

    public function testFailsWhenStillOverTheLimit(): void
    {
        $this->expectException(PushException::class);
        $this->expectExceptionMessage('1001 packages');

        $this->modulesFor($this->packages('acme/a', 1001) + ['magento/module-catalog' => '1']);
    }

    public function testFailsWhenTheBodyReachesOneMebibyte(): void
    {
        $this->expectException(PushException::class);
        $this->expectExceptionMessage('Recon accepts less than 1048576');

        $this->modulesFor($this->packages('acme/' . str_repeat('x', 600), 900));
    }

    public function testFailsWithoutALockfile(): void
    {
        $this->expectException(PushException::class);
        $this->expectExceptionMessage('composer.lock is missing or unreadable. Nothing was sent.');

        $this->eventBuilder(new ComposerLockReader(__DIR__ . '/_files/does-not-exist.lock'))->build();
    }

    public function testFailsOnAnEmptyPackageList(): void
    {
        $this->expectException(PushException::class);

        $this->modulesFor([]);
    }

    /**
     * @param array<string,string> $packages
     *
     * @return list<array<string,mixed>>
     */
    private function modulesFor(array $packages): array
    {
        $reader = $this->createMock(ComposerLockReader::class);
        $reader->method('packages')->willReturn($packages);

        return $this->decode($this->eventBuilder($reader)->build())[EventBuilder::EVENT_MODULES]['modules'];
    }

    /**
     * @return array<string,string>
     */
    private function packages(string $prefix, int $count): array
    {
        $packages = [];
        for ($i = 0; $i < $count; $i++) {
            $packages[$prefix . $i] = '1.0.' . $i;
        }

        return $packages;
    }

    /**
     * @return array<string,mixed>
     */
    private function module(string $name, string $version): array
    {
        return [
            'name' => $name,
            'version' => $version,
            'enabled' => true,
            'composerPackage' => $name,
            'source' => 'composer',
        ];
    }

    /**
     * @param array<string,string> $bodies
     *
     * @return array<string,array<string,mixed>>
     */
    private function decode(array $bodies): array
    {
        return array_map(
            static fn (string $body): array => json_decode($body, true, 16, JSON_THROW_ON_ERROR),
            $bodies
        );
    }
}

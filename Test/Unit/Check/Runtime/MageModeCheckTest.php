<?php

/**
 * IronCart_Scan — MageModeCheck unit tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Runtime;

use IronCart\Scan\Check\Runtime\MageModeCheck;
use IronCart\Scan\Check\Runtime\MagentoModeReader;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Support\StoreScopeFixture;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;

class MageModeCheckTest extends TestCase
{
    public function testNoFindingWhenModeIsProduction(): void
    {
        $reader = $this->readerReturning(State::MODE_PRODUCTION);

        $check = $this->check($reader, []);

        $this->assertSame([], $check->run());
    }

    public function testNoFindingWhenDeveloperModeOnLocalhost(): void
    {
        $reader = $this->readerReturning(State::MODE_DEVELOPER);

        $check = $this->check($reader, [
            'default' => [
                'web/unsecure/base_url' => 'http://localhost/',
                'web/secure/base_url' => 'http://magento.test/',
            ],
        ]);

        $this->assertSame([], $check->run());
    }

    public function testLocalhostExemptionHoldsInCronWithACustomAdminUrl(): void
    {
        $check = $this->check($this->readerReturning(State::MODE_DEVELOPER), [
            'default' => [
                'web/unsecure/base_url' => 'http://magento.test/',
                'web/secure/base_url' => 'https://magento.test/',
            ],
            'stores/0' => [
                'web/unsecure/base_url' => 'https://backoffice.example.net/',
                'web/secure/base_url' => 'https://backoffice.example.net/',
            ],
        ], StoreScopeFixture::ADMIN);

        $this->assertSame([], $check->run());
    }

    public function testCriticalFindingWhenDeveloperModeOnPublicHost(): void
    {
        $reader = $this->readerReturning(State::MODE_DEVELOPER);

        $check = $this->check($reader, [
            'default' => [
                'web/unsecure/base_url' => 'https://shop.example.com/',
                'web/secure/base_url' => 'https://shop.example.com/',
            ],
        ]);

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(MageModeCheck::ID, $findings[0]['id']);
        $this->assertSame(Severity::CRITICAL, $findings[0]['severity']);
        $this->assertSame(State::MODE_DEVELOPER, $findings[0]['evidence']['mage_mode']);
    }

    public function testDefaultModeFromReaderSkipsCheck(): void
    {
        // When the underlying State::getMode() throws, MagentoModeReader
        // resolves to MODE_DEFAULT (pinned in MagentoModeReaderTest). The
        // IC-020 check only fires for MODE_DEVELOPER, so MODE_DEFAULT
        // must short-circuit to zero findings here.
        $reader = $this->readerReturning(State::MODE_DEFAULT);

        $check = $this->check($reader, []);

        $this->assertSame([], $check->run());
    }

    /**
     * @param array<string, array<string, string>> $config
     */
    private function check(
        MagentoModeReader $reader,
        array $config,
        int $currentStore = StoreScopeFixture::DEFAULT_VIEW
    ): MageModeCheck {
        $stores = new StoreScopeFixture($this->createMock(...), $currentStore, $config);

        return new MageModeCheck($reader, $stores->scopeConfig(), new StorefrontStore($stores->storeManager()));
    }

    private function readerReturning(string $mode): MagentoModeReader
    {
        $reader = $this->createMock(MagentoModeReader::class);
        $reader->method('mode')->willReturn($mode);

        return $reader;
    }
}

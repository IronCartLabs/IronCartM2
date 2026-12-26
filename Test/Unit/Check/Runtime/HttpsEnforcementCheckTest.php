<?php

/**
 * IronCart_Scan — HttpsEnforcementCheck unit tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Runtime;

use IronCart\Scan\Check\Runtime\HttpsEnforcementCheck;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Support\StoreScopeFixture;
use PHPUnit\Framework\TestCase;

class HttpsEnforcementCheckTest extends TestCase
{
    public function testNoFindingWhenBothEnforced(): void
    {
        $check = $this->check(true, true);

        $this->assertSame([], $check->run());
    }

    public function testCriticalWhenAdminNotHttps(): void
    {
        $check = $this->check(true, false);

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::CRITICAL, $findings[0]['severity']);
        $this->assertStringContainsString('admin', strtolower($findings[0]['title']));
    }

    public function testHighWhenFrontendNotHttps(): void
    {
        $check = $this->check(false, true);

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertStringContainsString('storefront', strtolower($findings[0]['title']));
    }

    public function testBothFindingsWhenNeitherEnforced(): void
    {
        $check = $this->check(false, false);

        $findings = $check->run();

        $this->assertCount(2, $findings);
        $severities = array_column($findings, 'severity');
        $this->assertContains(Severity::CRITICAL, $severities);
        $this->assertContains(Severity::HIGH, $severities);
    }

    /**
     * @dataProvider storefrontSettings
     */
    public function testStorefrontSettingSavedPerWebsiteIsRead(int $currentStore, string $website, int $expected): void
    {
        $stores = new StoreScopeFixture($this->createMock(...), $currentStore, [
            'default' => [
                'web/secure/use_in_frontend' => $website === '1' ? '0' : '1',
                'web/secure/use_in_adminhtml' => '1',
            ],
            'websites/1' => ['web/secure/use_in_frontend' => $website],
        ]);

        $check = new HttpsEnforcementCheck($stores->scopeConfig(), new StorefrontStore($stores->storeManager()));

        $this->assertCount($expected, $check->run());
    }

    /**
     * @return array<string, array{int, string, int}> Current store, website value, number of findings.
     */
    public static function storefrontSettings(): array
    {
        return [
            'CLI, off for the website' => [StoreScopeFixture::DEFAULT_VIEW, '0', 1],
            'cron, off for the website' => [StoreScopeFixture::ADMIN, '0', 1],
            'CLI, on for the website' => [StoreScopeFixture::DEFAULT_VIEW, '1', 0],
            'cron, on for the website' => [StoreScopeFixture::ADMIN, '1', 0],
        ];
    }

    /**
     * @param bool $frontend Value returned for `web/secure/use_in_frontend`.
     * @param bool $admin    Value returned for `web/secure/use_in_adminhtml`.
     */
    private function check(bool $frontend, bool $admin): HttpsEnforcementCheck
    {
        $stores = new StoreScopeFixture($this->createMock(...), StoreScopeFixture::DEFAULT_VIEW, [
            'default' => [
                'web/secure/use_in_frontend' => $frontend ? '1' : '0',
                'web/secure/use_in_adminhtml' => $admin ? '1' : '0',
            ],
        ]);

        return new HttpsEnforcementCheck($stores->scopeConfig(), new StorefrontStore($stores->storeManager()));
    }
}

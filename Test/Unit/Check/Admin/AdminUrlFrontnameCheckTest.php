<?php

/**
 * IronCart_Scan — IC-010 unit tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Admin;

use IronCart\Scan\Check\Admin\AdminUrlFrontnameCheck;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class AdminUrlFrontnameCheckTest extends TestCase
{
    public function testDefaultFrontnameInEnvPhpIsHigh(): void
    {
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(false, null),
            $this->deploymentConfig('admin')
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame('IC-010', $findings[0]['id']);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertTrue($findings[0]['evidence']['is_default']);
        $this->assertSame('admin', $findings[0]['evidence']['frontname']);
        $this->assertSame(AdminUrlFrontnameCheck::SOURCE_ENV_PHP, $findings[0]['evidence']['source']);
    }

    public function testCustomFrontnameInEnvPhpIsInfo(): void
    {
        // The reported false positive (#240): the frontname is set at install
        // time in env.php and no custom admin path is configured.
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(false, null),
            $this->deploymentConfig('admin_x7k2p9')
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['is_default']);
        $this->assertSame('admin_x7k2p9', $findings[0]['evidence']['frontname']);
        $this->assertSame(AdminUrlFrontnameCheck::SOURCE_ENV_PHP, $findings[0]['evidence']['source']);
    }

    public function testCustomPathWinsOverEnvPhpWhenEnabled(): void
    {
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(true, 'backoffice-9f2a'),
            $this->deploymentConfig('admin')
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['is_default']);
        $this->assertSame('backoffice-9f2a', $findings[0]['evidence']['frontname']);
        $this->assertSame(AdminUrlFrontnameCheck::SOURCE_CUSTOM_PATH, $findings[0]['evidence']['source']);
    }

    public function testCustomPathSetToAdminIsHigh(): void
    {
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(true, 'admin'),
            $this->deploymentConfig('admin_x7k2p9')
        );

        $findings = $check->run();

        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertTrue($findings[0]['evidence']['is_default']);
        $this->assertSame(AdminUrlFrontnameCheck::SOURCE_CUSTOM_PATH, $findings[0]['evidence']['source']);
    }

    public function testStoredCustomPathIsIgnoredWhenSwitchedOff(): void
    {
        // `use_custom_path` is off but a value is still stored. Magento
        // ignores it and serves the env.php frontname, so the check does too.
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(false, 'backoffice-9f2a'),
            $this->deploymentConfig('admin')
        );

        $findings = $check->run();

        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertSame('admin', $findings[0]['evidence']['frontname']);
    }

    public function testMissingEnvPhpFrontnameIsReportedAsNotChecked(): void
    {
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(false, null),
            $this->deploymentConfig(null)
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame('IC-010', $findings[0]['id']);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('frontname_unavailable', $findings[0]['evidence']['status']);
        $this->assertArrayNotHasKey('is_default', $findings[0]['evidence']);
    }

    public function testEmptyCustomPathIsReportedAsNotChecked(): void
    {
        // Custom path switched on with nothing in it: Magento would resolve
        // an empty frontname, so there is no value to judge.
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(true, ''),
            $this->deploymentConfig('admin')
        );

        $findings = $check->run();

        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('frontname_unavailable', $findings[0]['evidence']['status']);
        $this->assertSame(AdminUrlFrontnameCheck::SOURCE_CUSTOM_PATH, $findings[0]['evidence']['source']);
    }

    public function testUnreadableDeploymentConfigDoesNotAbortTheScan(): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willThrowException(new RuntimeException('env.php is not readable'));

        $check = new AdminUrlFrontnameCheck($this->scopeConfig(false, null), $deploymentConfig);

        $findings = $check->run();

        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('frontname_unavailable', $findings[0]['evidence']['status']);
    }

    public function testRemediationUrlIsStable(): void
    {
        $check = new AdminUrlFrontnameCheck(
            $this->scopeConfig(true, 'custom'),
            $this->deploymentConfig('admin')
        );
        $findings = $check->run();

        $this->assertSame(
            'https://ironcart.dev/docs/checks/IC-010',
            $findings[0]['remediation_url']
        );
    }

    private function scopeConfig(bool $useCustom, ?string $customValue): ScopeConfigInterface
    {
        $stub = $this->createMock(ScopeConfigInterface::class);
        $stub->method('getValue')->willReturnCallback(
            static function (string $path) use ($useCustom, $customValue) {
                return match ($path) {
                    AdminUrlFrontnameCheck::USE_CUSTOM_PATH => $useCustom ? '1' : '0',
                    AdminUrlFrontnameCheck::CONFIG_PATH => $customValue,
                    default => null,
                };
            }
        );

        return $stub;
    }

    private function deploymentConfig(?string $frontname): DeploymentConfig
    {
        $stub = $this->createMock(DeploymentConfig::class);
        $stub->method('get')->willReturnCallback(
            static function (?string $key = null) use ($frontname) {
                return $key === AdminUrlFrontnameCheck::DEPLOYMENT_CONFIG_PATH ? $frontname : null;
            }
        );

        return $stub;
    }
}

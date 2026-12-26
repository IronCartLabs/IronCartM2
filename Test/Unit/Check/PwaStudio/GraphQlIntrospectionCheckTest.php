<?php

/**
 * IronCart_Scan — IC-921 unit tests.
 *
 * The switch is the deployment-config key `graphql/disable_introspection`
 * (#240), so the fixtures stub `DeploymentConfig`, not `ScopeConfigInterface`.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\PwaStudio;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\PwaStudio\GraphQlIntrospectionCheck;
use IronCart\Scan\Check\PwaStudio\PwaStudioDetector;
use IronCart\Scan\Check\Runtime\MagentoModeReader;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GraphQlIntrospectionCheckTest extends TestCase
{
    public function testReturnsNoFindingsWhenPwaNotDetected(): void
    {
        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(false),
            $this->deploymentConfig(null),
            $this->readerReturning(State::MODE_PRODUCTION)
        );
        self::assertSame([], $check->run());
    }

    public function testReturnsNoFindingsInDeveloperMode(): void
    {
        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(true),
            $this->deploymentConfig(null),
            $this->readerReturning(State::MODE_DEVELOPER)
        );
        self::assertSame([], $check->run());
    }

    /**
     * @return array<string, array{0:mixed}>
     */
    public static function disabledValues(): array
    {
        return [
            'bool true' => [true],
            'int 1' => [1],
            'string 1' => ['1'],
        ];
    }

    /**
     * @dataProvider disabledValues
     */
    public function testReturnsNoFindingsWhenIntrospectionDisabledInEnvPhp(mixed $value): void
    {
        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(true),
            $this->deploymentConfig($value),
            $this->readerReturning(State::MODE_PRODUCTION)
        );
        self::assertSame([], $check->run());
    }

    /**
     * @return array<string, array{0:mixed}>
     */
    public static function enabledValues(): array
    {
        return [
            'key absent (stock install)' => [null],
            'bool false' => [false],
            'int 0' => [0],
            'string 0' => ['0'],
            'empty string' => [''],
        ];
    }

    /**
     * @dataProvider enabledValues
     */
    public function testFlagsWhenIntrospectionEnabledInProduction(mixed $value): void
    {
        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(true),
            $this->deploymentConfig($value),
            $this->readerReturning(State::MODE_PRODUCTION)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame('IC-921', $findings[0]['id']);
        self::assertSame(Severity::MEDIUM, $findings[0]['severity']);
        self::assertSame(State::MODE_PRODUCTION, $findings[0]['evidence']['mage_mode']);
        self::assertSame('graphql/disable_introspection', $findings[0]['evidence']['config_path']);
        self::assertSame('app/etc/env.php', $findings[0]['evidence']['config_source']);
        self::assertSame($value, $findings[0]['evidence']['config_value']);
    }

    public function testReadsTheDeploymentConfigKeyMagentoReads(): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->expects(self::once())
            ->method('get')
            ->with('graphql/disable_introspection')
            ->willReturn(true);

        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(true),
            $deploymentConfig,
            $this->readerReturning(State::MODE_PRODUCTION)
        );
        self::assertSame([], $check->run());
    }

    public function testUnreadableDeploymentConfigIsReportedAsNotChecked(): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willThrowException(new RuntimeException('env.php is not readable'));

        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(true),
            $deploymentConfig,
            $this->readerReturning(State::MODE_PRODUCTION)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame('IC-921', $findings[0]['id']);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame('deployment_config_unavailable', $findings[0]['evidence']['status']);
    }

    public function testReaderFallbackToDefaultModeSkipsCheck(): void
    {
        // The Throwable -> MODE_DEFAULT fallback now lives in
        // MagentoModeReader (pinned by MagentoModeReaderTest). IC-921
        // only fires for MODE_PRODUCTION, so a fallback to MODE_DEFAULT
        // must short-circuit to zero findings here.
        $check = new GraphQlIntrospectionCheck(
            $this->detectorReturning(true),
            $this->deploymentConfig(null),
            $this->readerReturning(State::MODE_DEFAULT)
        );
        self::assertSame([], $check->run());
    }

    private function deploymentConfig(mixed $value): DeploymentConfig
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(
            static function (?string $key = null) use ($value) {
                return $key === GraphQlIntrospectionCheck::CONFIG_DISABLE_INTROSPECTION ? $value : null;
            }
        );

        return $deploymentConfig;
    }

    private function detectorReturning(bool $detected): PwaStudioDetector
    {
        return new class ($detected) extends PwaStudioDetector {
            public function __construct(private readonly bool $detected)
            {
                parent::__construct(new ComposerLockReader(null), null);
            }
            public function isDetected(): bool
            {
                return $this->detected;
            }
            public function detect(): array
            {
                return [
                    'detected' => $this->detected,
                    'signals' => [
                        'composer' => $this->detected,
                        'npm' => false,
                        'filesystem' => false,
                    ],
                    'composer_packages' => [],
                    'npm_packages' => [],
                ];
            }
        };
    }

    private function readerReturning(string $mode): MagentoModeReader
    {
        $reader = $this->createMock(MagentoModeReader::class);
        $reader->method('mode')->willReturn($mode);
        return $reader;
    }
}

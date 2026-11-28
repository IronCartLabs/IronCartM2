<?php

/**
 * IronCart_Scan — IC-923 unit tests.
 *
 * `web/graphql/cors_allowed_origins` belongs to the third-party
 * `Graycore_Cors` module (#240), so the fixtures say whether that module
 * is enabled.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\PwaStudio;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\PwaStudio\GraphQlCorsWildcardCheck;
use IronCart\Scan\Check\PwaStudio\PwaStudioDetector;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\TestCase;

final class GraphQlCorsWildcardCheckTest extends TestCase
{
    public function testReturnsNoFindingsWhenPwaNotDetected(): void
    {
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(false),
            $this->createMock(ScopeConfigInterface::class),
            $this->moduleList(true)
        );
        self::assertSame([], $check->run());
    }

    public function testReturnsNoFindingsWhenUnset(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn(null);
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(true)
        );
        self::assertSame([], $check->run());
    }

    public function testReturnsNoFindingsForExplicitOriginAllowlist(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn(
            'https://shop.example.com,https://staging.example.com'
        );
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(true)
        );
        self::assertSame([], $check->run());
    }

    public function testFlagsBareWildcard(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('*');
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(true)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame('IC-923', $findings[0]['id']);
        self::assertSame(Severity::HIGH, $findings[0]['severity']);
        self::assertSame(['*'], $findings[0]['evidence']['wildcard_entries']);
    }

    public function testFlagsSubdomainWildcardEntry(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn(
            'https://shop.example.com,*.example.com'
        );
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(true)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame(['*.example.com'], $findings[0]['evidence']['wildcard_entries']);
    }

    public function testFlagsLiteralNullOrigin(): void
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('null');
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(true)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame(['null'], $findings[0]['evidence']['wildcard_entries']);
    }

    public function testCorsModuleAbsentIsReportedAsNotChecked(): void
    {
        // Stock Magento: nothing reads the path, so nothing can be judged.
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->expects(self::never())->method('getValue');

        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(false)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame('IC-923', $findings[0]['id']);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame('cors_module_absent', $findings[0]['evidence']['status']);
        self::assertSame('Graycore_Cors', $findings[0]['evidence']['module']);
    }

    public function testInertWildcardWithoutCorsModuleIsNotHigh(): void
    {
        // A leftover `*` in core_config_data does nothing once the module
        // that reads it is gone.
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn('*');

        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(true),
            $config,
            $this->moduleList(false)
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
    }

    public function testPwaNotDetectedStaysSilentEvenWithoutCorsModule(): void
    {
        $check = new GraphQlCorsWildcardCheck(
            $this->detectorReturning(false),
            $this->createMock(ScopeConfigInterface::class),
            $this->moduleList(false)
        );
        self::assertSame([], $check->run());
    }

    private function moduleList(bool $corsModuleEnabled): ModuleListInterface
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('has')->willReturnCallback(
            static fn (string $name): bool => $name === GraphQlCorsWildcardCheck::CORS_MODULE && $corsModuleEnabled
        );

        return $moduleList;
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
        };
    }
}

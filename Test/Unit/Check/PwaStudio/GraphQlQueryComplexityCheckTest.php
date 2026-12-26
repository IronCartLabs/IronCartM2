<?php

/**
 * IronCart_Scan — IC-922 unit tests.
 *
 * The limits are DI constructor arguments of
 * `Magento\Framework\GraphQl\Query\QueryComplexityLimiter` (#240). The
 * fixtures feed the object-manager configuration stub the two argument
 * shapes Magento produces: literal values (runtime DI) and `['_v_' => ...]`
 * (compiled DI).
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\PwaStudio;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\PwaStudio\GraphQlQueryComplexityCheck;
use IronCart\Scan\Check\PwaStudio\PwaStudioDetector;
use IronCart\Scan\Report\Severity;
use Magento\Framework\ObjectManager\ConfigInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GraphQlQueryComplexityCheckTest extends TestCase
{
    public function testReturnsNoFindingsWhenPwaNotDetected(): void
    {
        $diConfig = $this->createMock(ConfigInterface::class);
        $diConfig->expects(self::never())->method('getArguments');

        $check = new GraphQlQueryComplexityCheck($this->detectorReturning(false), $diConfig);
        self::assertSame([], $check->run());
    }

    /**
     * The values Magento_GraphQl ships, in each shape getArguments() can
     * return them. The extra keys stand in for the limiter's object
     * arguments, which the check must ignore.
     *
     * @return array<string, array{0:array<string, mixed>}>
     */
    public static function stockArguments(): array
    {
        return [
            'runtime DI, numeric strings' => [[
                'queryDepth' => '20',
                'queryComplexity' => '300',
            ]],
            'runtime DI, integers' => [[
                'queryDepth' => 20,
                'queryComplexity' => 300,
            ]],
            'compiled DI' => [[
                'queryDepth' => ['_v_' => 20],
                'queryComplexity' => ['_v_' => 300],
                'introspectionConfig' => ['_i_' => 'Magento\Framework\GraphQl\Query\IntrospectionConfiguration'],
                'queryParser' => ['_vn_' => true],
            ]],
        ];
    }

    /**
     * @dataProvider stockArguments
     * @param array<string, mixed> $arguments
     */
    public function testStockInstallIsNotFlagged(array $arguments): void
    {
        $check = new GraphQlQueryComplexityCheck($this->detectorReturning(true), $this->diConfig($arguments));
        self::assertSame([], $check->run());
    }

    public function testReadsTheArgumentsOfTheLimiterType(): void
    {
        $diConfig = $this->createMock(ConfigInterface::class);
        $diConfig->expects(self::once())
            ->method('getArguments')
            ->with('Magento\Framework\GraphQl\Query\QueryComplexityLimiter')
            ->willReturn(['queryDepth' => 20, 'queryComplexity' => 300]);

        $check = new GraphQlQueryComplexityCheck($this->detectorReturning(true), $diConfig);
        self::assertSame([], $check->run());
    }

    public function testTighterLimitsAreNotFlagged(): void
    {
        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $this->diConfig(['queryDepth' => 10, 'queryComplexity' => 150])
        );
        self::assertSame([], $check->run());
    }

    public function testFlagsWhenDepthAboveCeiling(): void
    {
        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $this->diConfig(['queryDepth' => ['_v_' => 500], 'queryComplexity' => ['_v_' => 300]])
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame('IC-922', $findings[0]['id']);
        self::assertSame(Severity::MEDIUM, $findings[0]['severity']);
        self::assertSame(
            [[
                'di_argument' => 'queryDepth',
                'observed' => 500,
                'ceiling' => 20,
                'reason' => 'above_ceiling',
            ]],
            $findings[0]['evidence']['gaps']
        );
    }

    public function testFlagsBothWhenBothAboveCeiling(): void
    {
        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $this->diConfig(['queryDepth' => '100', 'queryComplexity' => '100000'])
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        $gaps = $findings[0]['evidence']['gaps'];
        self::assertCount(2, $gaps);
        self::assertSame(['queryDepth', 'queryComplexity'], array_column($gaps, 'di_argument'));
        self::assertSame(['above_ceiling', 'above_ceiling'], array_column($gaps, 'reason'));
    }

    public function testDepthOfZeroIsReportedAsDisabled(): void
    {
        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $this->diConfig(['queryDepth' => 0, 'queryComplexity' => 300])
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame(Severity::MEDIUM, $findings[0]['severity']);
        self::assertSame('queryDepth', $findings[0]['evidence']['gaps'][0]['di_argument']);
        self::assertSame('disabled', $findings[0]['evidence']['gaps'][0]['reason']);
    }

    public function testComplexityOfZeroIsNotReported(): void
    {
        // Magento's field-count pre-check rejects every query when the
        // complexity limit is 0: a broken endpoint, not an exposed one.
        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $this->diConfig(['queryDepth' => 20, 'queryComplexity' => 0])
        );
        self::assertSame([], $check->run());
    }

    /**
     * @return array<string, array{0:array<string, mixed>|null, 1:list<string>}>
     */
    public static function unreadableArguments(): array
    {
        return [
            'type has no arguments' => [null, ['queryDepth', 'queryComplexity']],
            'empty argument list' => [[], ['queryDepth', 'queryComplexity']],
            'one argument missing' => [['queryDepth' => 20], ['queryComplexity']],
            'non-numeric literal' => [
                ['queryDepth' => 'unlimited', 'queryComplexity' => 300],
                ['queryDepth'],
            ],
            'init parameter in compiled DI' => [
                ['queryDepth' => ['_a_' => 'GRAPHQL_DEPTH', '_d_' => 20], 'queryComplexity' => ['_v_' => 300]],
                ['queryDepth'],
            ],
            'object where a number is expected' => [
                ['queryDepth' => ['instance' => 'Some\Type'], 'queryComplexity' => 300],
                ['queryDepth'],
            ],
            'float literal' => [['queryDepth' => 20.5, 'queryComplexity' => 300], ['queryDepth']],
        ];
    }

    /**
     * @dataProvider unreadableArguments
     * @param array<string, mixed>|null $arguments
     * @param list<string>              $expectedUnreadable
     */
    public function testUnreadableLimitsAreReportedAsNotChecked(?array $arguments, array $expectedUnreadable): void
    {
        $check = new GraphQlQueryComplexityCheck($this->detectorReturning(true), $this->diConfig($arguments));
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame('IC-922', $findings[0]['id']);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame('limits_unreadable', $findings[0]['evidence']['status']);
        self::assertSame($expectedUnreadable, $findings[0]['evidence']['unreadable_arguments']);
    }

    public function testFailingDiConfigIsReportedAsNotChecked(): void
    {
        $diConfig = $this->createMock(ConfigInterface::class);
        $diConfig->method('getArguments')->willThrowException(new RuntimeException('di cache unreadable'));

        $check = new GraphQlQueryComplexityCheck($this->detectorReturning(true), $diConfig);
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame('limits_unreadable', $findings[0]['evidence']['status']);
    }

    /**
     * @param array<string, mixed>|null $arguments
     */
    private function diConfig(?array $arguments): ConfigInterface
    {
        $diConfig = $this->createMock(ConfigInterface::class);
        $diConfig->method('getArguments')->willReturn($arguments);

        return $diConfig;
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

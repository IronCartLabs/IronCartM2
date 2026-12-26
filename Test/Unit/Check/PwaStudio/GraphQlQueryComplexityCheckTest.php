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
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\ObjectManager\ConfigInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GraphQlQueryComplexityCheckTest extends TestCase
{
    public function testReturnsNoFindingsWhenPwaNotDetected(): void
    {
        $diConfig = $this->createMock(ConfigInterface::class);
        $diConfig->expects(self::never())->method('getArguments');

        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(false),
            $diConfig,
            $this->magento('2.4.7')
        );
        self::assertSame([], $check->run());
    }

    /**
     * The values Magento_GraphQl ships in 2.4.7, in each shape
     * getArguments() can return them. The extra keys stand in for the limiter's object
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
        $check = $this->check('2.4.7', $arguments);
        self::assertSame([], $check->run());
    }

    /**
     * Shipped queryComplexity per version, from `Magento_GraphQl`'s
     * `etc/di.xml` at each tag.
     *
     * @return array<string, array{0:string, 1:int}>
     */
    public static function shippedComplexity(): array
    {
        return [
            '2.4.4' => ['2.4.4', 300],
            '2.4.4-p13' => ['2.4.4-p13', 300],
            '2.4.5-p14' => ['2.4.5-p14', 300],
            '2.4.6-p15' => ['2.4.6-p15', 300],
            '2.4.7' => ['2.4.7', 300],
            '2.4.7-p10' => ['2.4.7-p10', 300],
            '2.4.8-beta1' => ['2.4.8-beta1', 300],
            '2.4.8-beta2' => ['2.4.8-beta2', 1000],
            '2.4.8' => ['2.4.8', 1000],
            '2.4.8-p5' => ['2.4.8-p5', 1000],
            '2.4.9' => ['2.4.9', 1000],
        ];
    }

    /**
     * @dataProvider shippedComplexity
     */
    public function testShippedComplexityIsNotFlaggedAndOneAboveItIs(string $version, int $shipped): void
    {
        $stock = $this->check($version, ['queryDepth' => 20, 'queryComplexity' => $shipped]);
        self::assertSame([], $stock->run());

        $raised = $this->check($version, ['queryDepth' => 20, 'queryComplexity' => $shipped + 1]);
        $findings = $raised->run();
        self::assertCount(1, $findings);
        self::assertSame(Severity::MEDIUM, $findings[0]['severity']);
        self::assertSame(
            [[
                'di_argument' => 'queryComplexity',
                'observed' => $shipped + 1,
                'ceiling' => $shipped,
                'reason' => 'above_ceiling',
            ]],
            $findings[0]['evidence']['gaps']
        );
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function unknownVersions(): array
    {
        return [
            'Magento could not tell' => ['UNKNOWN'],
            'empty' => [''],
            'branch name' => ['dev-main'],
            'development branch' => ['2.4-develop'],
        ];
    }

    /**
     * An unknown version must not raise a false alarm on a stock 2.4.8+
     * store, so the higher default applies.
     *
     * @dataProvider unknownVersions
     */
    public function testUnknownVersionUsesTheHigherDefault(string $version): void
    {
        $stock = $this->check($version, ['queryDepth' => 20, 'queryComplexity' => 1000]);
        self::assertSame([], $stock->run());

        $findings = $this->check($version, ['queryDepth' => 20, 'queryComplexity' => 1001])->run();
        self::assertCount(1, $findings);
        self::assertSame(1000, $findings[0]['evidence']['gaps'][0]['ceiling']);
    }

    public function testReadsTheArgumentsOfTheLimiterType(): void
    {
        $diConfig = $this->createMock(ConfigInterface::class);
        $diConfig->expects(self::once())
            ->method('getArguments')
            ->with('Magento\Framework\GraphQl\Query\QueryComplexityLimiter')
            ->willReturn(['queryDepth' => 20, 'queryComplexity' => 300]);

        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $diConfig,
            $this->magento('2.4.7')
        );
        self::assertSame([], $check->run());
    }

    public function testTighterLimitsAreNotFlagged(): void
    {
        $check = $this->check('2.4.7', ['queryDepth' => 10, 'queryComplexity' => 150]);
        self::assertSame([], $check->run());
    }

    public function testFlagsWhenDepthAboveCeiling(): void
    {
        $check = $this->check('2.4.7', ['queryDepth' => ['_v_' => 500], 'queryComplexity' => ['_v_' => 300]]);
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
        $check = $this->check('2.4.7', ['queryDepth' => '100', 'queryComplexity' => '100000']);
        $findings = $check->run();
        self::assertCount(1, $findings);
        $gaps = $findings[0]['evidence']['gaps'];
        self::assertCount(2, $gaps);
        self::assertSame(['queryDepth', 'queryComplexity'], array_column($gaps, 'di_argument'));
        self::assertSame(['above_ceiling', 'above_ceiling'], array_column($gaps, 'reason'));
    }

    /**
     * @dataProvider shippedComplexity
     */
    public function testDepthOfZeroIsReportedAsDisabled(string $version, int $shipped): void
    {
        $check = $this->check($version, ['queryDepth' => 0, 'queryComplexity' => $shipped]);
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
        $check = $this->check('2.4.7', ['queryDepth' => 20, 'queryComplexity' => 0]);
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
        $check = $this->check('2.4.7', $arguments);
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

        $check = new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $diConfig,
            $this->magento('2.4.7')
        );
        $findings = $check->run();
        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame('limits_unreadable', $findings[0]['evidence']['status']);
    }

    /**
     * The check on a PWA Studio store with the given version and arguments.
     *
     * @param array<string, mixed>|null $arguments
     */
    private function check(string $version, ?array $arguments): GraphQlQueryComplexityCheck
    {
        return new GraphQlQueryComplexityCheck(
            $this->detectorReturning(true),
            $this->diConfig($arguments),
            $this->magento($version)
        );
    }

    private function magento(string $version): ProductMetadataInterface
    {
        $metadata = $this->createStub(ProductMetadataInterface::class);
        $metadata->method('getVersion')->willReturn($version);

        return $metadata;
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

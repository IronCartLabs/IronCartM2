<?php

/**
 * IronCart_Scan — module version single-source-of-truth tests.
 *
 * IronCartLabs/IronCartM2#243: the upload path reported module version
 * `1.2.0` at every release from v1.2.0 to v1.6.3 because the value was a
 * string literal in `etc/di.xml`. These tests pin the replacement:
 *
 *   - {@see ModuleVersion} returns the `setup_version` Magento loaded
 *     from `etc/module.xml`;
 *   - `etc/module.xml` and `composer.json` (`extra.module-version`) state
 *     the same version, so a release that bumps only one of them fails
 *     here;
 *   - `etc/di.xml` carries no hard-coded `moduleVersion` argument;
 *   - the upload classes do not reuse that argument name (#297).
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Model;

use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Check\Upload\UploadRunner;
use IronCart\Scan\Model\ModuleVersion;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \IronCart\Scan\Model\ModuleVersion
 */
class ModuleVersionTest extends TestCase
{
    private const MODULE_ROOT = __DIR__ . '/../../..';

    public function testReturnsSetupVersionFromTheModuleList(): void
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->expects(self::once())
            ->method('getOne')
            ->with('IronCart_Scan')
            ->willReturn(['name' => 'IronCart_Scan', 'setup_version' => '9.8.7']);

        self::assertSame('9.8.7', (new ModuleVersion($moduleList))->get());
    }

    /**
     * @dataProvider unusableModuleListEntries
     *
     * @param array<string,mixed>|null $entry
     */
    public function testFallsBackToUnknownWhenTheModuleListHasNoVersion(?array $entry): void
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('getOne')->willReturn($entry);

        self::assertSame(ModuleVersion::UNKNOWN, (new ModuleVersion($moduleList))->get());
    }

    /**
     * @return array<string,array{0:array<string,mixed>|null}>
     */
    public static function unusableModuleListEntries(): array
    {
        return [
            'module not in the list' => [null],
            'no setup_version key' => [['name' => 'IronCart_Scan']],
            'empty setup_version' => [['name' => 'IronCart_Scan', 'setup_version' => '']],
        ];
    }

    public function testModuleXmlVersionMatchesComposerJson(): void
    {
        $moduleXml = simplexml_load_file(self::MODULE_ROOT . '/etc/module.xml');
        self::assertInstanceOf(\SimpleXMLElement::class, $moduleXml);
        $setupVersion = (string) $moduleXml->module['setup_version'];
        self::assertNotSame('', $setupVersion, 'etc/module.xml must declare setup_version');

        $composer = json_decode(
            (string) file_get_contents(self::MODULE_ROOT . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        self::assertIsArray($composer);
        $composerVersion = $composer['extra']['module-version'] ?? null;
        self::assertIsString($composerVersion, 'composer.json must declare extra.module-version');

        self::assertSame(
            $composerVersion,
            $setupVersion,
            'etc/module.xml setup_version (what the upload path reports) has diverged from '
            . 'composer.json extra.module-version. Bump both in the same release commit.'
        );
    }

    public function testDiXmlDoesNotHardCodeAModuleVersion(): void
    {
        $diXml = simplexml_load_file(self::MODULE_ROOT . '/etc/di.xml');
        self::assertInstanceOf(\SimpleXMLElement::class, $diXml);

        self::assertSame(
            [],
            $diXml->xpath('//argument[@name="moduleVersion"]'),
            'etc/di.xml must not pass a literal moduleVersion. The upload path reads the version '
            . 'through IronCart\Scan\Model\ModuleVersion; a literal here stayed at 1.2.0 from v1.2.0 to v1.6.3.'
        );
    }

    /**
     * v1.6.3 passed the string `1.2.0` as `moduleVersion` to these classes in
     * `etc/di.xml`. After a Composer update Magento still has that value in its
     * config cache. An argument of the same name but another type makes every
     * `bin/magento` command fail, `setup:upgrade` included (#297).
     *
     * @dataProvider classesThatHadALiteralModuleVersion
     *
     * @param class-string $class
     */
    public function testArgumentNameFromOlderReleasesIsNotReused(string $class): void
    {
        $names = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod($class, '__construct'))->getParameters()
        );

        self::assertNotContains('moduleVersion', $names);
    }

    /**
     * @return array<string,array{0:class-string}>
     */
    public static function classesThatHadALiteralModuleVersion(): array
    {
        return [
            'UploadPayloadBuilder' => [UploadPayloadBuilder::class],
            'UploadRunner' => [UploadRunner::class],
        ];
    }
}

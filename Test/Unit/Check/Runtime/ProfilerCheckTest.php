<?php

/**
 * IronCart_Scan — IC-024 profiler check unit tests.
 *
 * The profiler is switched on by `var/profiler.flag` or the `MAGE_PROFILER`
 * server variable (#240), so the tests drive a real temp directory and an
 * injected server array.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Runtime;

use IronCart\Scan\Check\Runtime\MagentoModeReader;
use IronCart\Scan\Check\Runtime\ProfilerCheck;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Filesystem\FilesystemSandbox;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;

class ProfilerCheckTest extends TestCase
{
    private FilesystemSandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new FilesystemSandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->cleanup();
    }

    public function testNoFindingWhenProfilerOffInProduction(): void
    {
        $this->sandbox->makeDir('var');

        $this->assertSame([], $this->check(State::MODE_PRODUCTION, [])->run());
    }

    public function testNoFindingWhenVarDirectoryIsMissing(): void
    {
        $this->assertSame([], $this->check(State::MODE_PRODUCTION, [])->run());
    }

    public function testNoFindingOutsideProductionEvenWhenProfilerOn(): void
    {
        $this->sandbox->writeFile(ProfilerCheck::FLAG_FILE, 'html');

        $server = ['MAGE_PROFILER' => 'html'];
        $this->assertSame([], $this->check(State::MODE_DEVELOPER, $server)->run());
        $this->assertSame([], $this->check(State::MODE_DEFAULT, $server)->run());
    }

    public function testMediumWhenFlagFilePresentInProduction(): void
    {
        $this->sandbox->writeFile(ProfilerCheck::FLAG_FILE, 'html');

        $findings = $this->check(State::MODE_PRODUCTION, [])->run();

        $this->assertCount(1, $findings);
        $this->assertSame(ProfilerCheck::ID, $findings[0]['id']);
        $this->assertSame(Severity::MEDIUM, $findings[0]['severity']);
        $this->assertTrue($findings[0]['evidence']['var/profiler.flag']);
        $this->assertFalse($findings[0]['evidence']['MAGE_PROFILER']);
        $this->assertSame(State::MODE_PRODUCTION, $findings[0]['evidence']['mage_mode']);
    }

    public function testEmptyFlagFileStillCounts(): void
    {
        // app/bootstrap.php tests file_exists() only; an empty file is on.
        $this->sandbox->writeFile(ProfilerCheck::FLAG_FILE, '');

        $findings = $this->check(State::MODE_PRODUCTION, [])->run();

        $this->assertCount(1, $findings);
        $this->assertTrue($findings[0]['evidence']['var/profiler.flag']);
    }

    public function testMediumWhenServerVariableSetInProduction(): void
    {
        $findings = $this->check(State::MODE_PRODUCTION, ['MAGE_PROFILER' => '1'])->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::MEDIUM, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['var/profiler.flag']);
        $this->assertTrue($findings[0]['evidence']['MAGE_PROFILER']);
    }

    public function testEmptyOrZeroServerVariableIsOff(): void
    {
        // app/bootstrap.php tests !empty($_SERVER['MAGE_PROFILER']).
        $this->assertSame([], $this->check(State::MODE_PRODUCTION, ['MAGE_PROFILER' => ''])->run());
        $this->assertSame([], $this->check(State::MODE_PRODUCTION, ['MAGE_PROFILER' => '0'])->run());
    }

    /**
     * @param array<string, mixed> $server
     */
    private function check(string $mode, array $server): ProfilerCheck
    {
        $reader = $this->createMock(MagentoModeReader::class);
        $reader->method('mode')->willReturn($mode);

        return new ProfilerCheck($reader, $this->sandbox->magentoRoot(), $server);
    }
}

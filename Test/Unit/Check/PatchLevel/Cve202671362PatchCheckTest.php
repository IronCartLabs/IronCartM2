<?php

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\PatchLevel;

use IronCart\Scan\Check\PatchLevel\Cve202671362PatchCheck;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Filesystem\FilesystemSandbox;
use Magento\Framework\App\ProductMetadataInterface;
use PHPUnit\Framework\TestCase;

/**
 * One fixture pair serves every line: the code of the core file is identical
 * from 2.4.4 to 2.4.9, and so is Adobe's change to it.
 *
 * @covers \IronCart\Scan\Check\PatchLevel\Cve202671362PatchCheck
 */
class Cve202671362PatchCheckTest extends TestCase
{
    private const TARGET = 'vendor/magento/module-customer/Controller/Account/Edit.php';

    private FilesystemSandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new FilesystemSandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->cleanup();
    }

    /**
     * @dataProvider affectedVersions
     */
    public function testUnpatchedStoreIsCritical(string $version): void
    {
        $this->sandbox->writeFile(self::TARGET, self::fixture('vulnerable'));

        $findings = $this->runCheck($version);

        self::assertCount(1, $findings);
        self::assertSame('IC-005', $findings[0]['id']);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
        self::assertStringContainsString('is not applied', $findings[0]['title']);
        self::assertSame('https://ironcart.dev/docs/checks/IC-005', $findings[0]['remediation_url']);
        self::assertSame('CVE-2026-71362', $findings[0]['evidence']['cve']);
        self::assertSame('APSB26-92', $findings[0]['evidence']['bulletin']);
        self::assertSame('2026-aug', $findings[0]['evidence']['patch']);
        self::assertSame($version, $findings[0]['evidence']['version']);
        self::assertSame(
            [self::TARGET => Cve202671362PatchCheck::STATE_VULNERABLE],
            $findings[0]['evidence']['files']
        );
        self::assertArrayNotHasKey('explanation', $findings[0]['evidence']);
    }

    /**
     * Adobe builds the patch only for the latest `-pN`, so earlier releases
     * on the 2.4.4 line are unpatched for certain.
     *
     * @return array<string,array{string}>
     */
    public static function affectedVersions(): array
    {
        return [
            '2.4.4 line, behind' => ['2.4.4-p17'],
            '2.4.5 line' => ['2.4.5-p17'],
            '2.4.6 line' => ['2.4.6-p15'],
            '2.4.7 line' => ['2.4.7-p10'],
            '2.4.8 line' => ['2.4.8-p5'],
            '2.4.9' => ['2.4.9'],
        ];
    }

    public function testVersionWithoutPublicPatchFileIsReportedAsUndetermined(): void
    {
        $this->sandbox->writeFile(self::TARGET, self::fixture('vulnerable'));

        $findings = $this->runCheck('2.4.4-p18');

        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertStringContainsString('could not be determined', $findings[0]['title']);
        self::assertStringContainsString('has not been verified', $findings[0]['evidence']['explanation']);
        self::assertStringContainsString('patch-status', $findings[0]['evidence']['explanation']);
    }

    /**
     * @dataProvider patchedVersions
     */
    public function testPatchedStoreReturnsNoFindings(string $version): void
    {
        $this->sandbox->writeFile(self::TARGET, self::fixture('patched'));

        self::assertSame([], $this->runCheck($version));
    }

    /**
     * 2.4.10-alpha1 ships the change.
     *
     * @return array<string,array{string}>
     */
    public static function patchedVersions(): array
    {
        return [
            '2.4.4-p18' => ['2.4.4-p18'],
            '2.4.5-p17' => ['2.4.5-p17'],
            '2.4.6-p15' => ['2.4.6-p15'],
            '2.4.7-p10' => ['2.4.7-p10'],
            '2.4.8-p5' => ['2.4.8-p5'],
            '2.4.9' => ['2.4.9'],
            '2.4.10-alpha1' => ['2.4.10-alpha1'],
        ];
    }

    public function testUnpatchedFileWithCrlfLineEndingsIsCritical(): void
    {
        $this->sandbox->writeFile(self::TARGET, str_replace("\n", "\r\n", self::fixture('vulnerable')));

        $findings = $this->runCheck('2.4.9');

        self::assertCount(1, $findings);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
    }

    public function testPatchedFileWithCrlfLineEndingsReturnsNoFindings(): void
    {
        $this->sandbox->writeFile(self::TARGET, str_replace("\n", "\r\n", self::fixture('patched')));

        self::assertSame([], $this->runCheck('2.4.9'));
    }

    /**
     * `patch` can apply the import block and reject the block with the fix.
     */
    public function testPartlyAppliedPatchIsCritical(): void
    {
        $this->sandbox->writeFile(self::TARGET, self::fixture('vulnerable', 'Edit-imports-only.php.txt'));

        $findings = $this->runCheck('2.4.9');

        self::assertCount(1, $findings);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
        self::assertSame(
            [self::TARGET => Cve202671362PatchCheck::STATE_VULNERABLE],
            $findings[0]['evidence']['files']
        );
    }

    /**
     * @dataProvider unrecognisedSources
     */
    public function testUnrecognisedFileIsInfo(string $source): void
    {
        $this->sandbox->writeFile(self::TARGET, $source);

        $this->assertUnknown($this->runCheck('2.4.9'));
    }

    /**
     * @return array<string,array{string}>
     */
    public static function unrecognisedSources(): array
    {
        $patched = self::fixture('patched');
        $importsOnly = self::fixture('vulnerable', 'Edit-imports-only.php.txt');
        $filter = '$data = array_intersect_key($data, $customerForm->getAllowedAttributes());';
        $setId = '$customerDataObject->setId($customerId);';
        $end = "        }\n\n        \$this->session";

        return [
            'imports patched, customised code' => [
                str_replace('!empty($data)', '$this->isAllowed($data)', $importsOnly),
            ],
            'neither marker' => ["<?php\n// customised file\n"],
            'empty file' => [''],
            'both markers' => [self::fixture('vulnerable') . $patched],
            'filter commented out' => [str_replace($filter, '//' . $filter, $patched)],
            'setId commented out' => [str_replace($setId, '//' . $setId, $patched)],
            'filter and setId commented out' => [
                str_replace([$filter, $setId], ['//' . $filter, '//' . $setId], $patched),
            ],
            'filter undone on the next line' => [
                str_replace($filter, $filter . "\n            \$data = \$unfiltered;", $patched),
            ],
            'whole block commented out' => [
                str_replace(
                    ['        if (!empty($data)) {', $end],
                    ["        /*\n        if (!empty(\$data)) {", str_replace("}\n", "}\n        */\n", $end)],
                    $patched
                ),
            ],
            'attribute filter only' => [str_replace($setId, '', $patched)],
            'setId only' => [str_replace('array_intersect_key(', 'array_merge(', $patched)],
        ];
    }

    public function testNonVendorLayoutIsInfo(): void
    {
        $this->sandbox->makeDir('app/code/Magento');

        $this->assertUnknown($this->runCheck('2.4.9'));
    }

    public function testRemediationNamesThePatchAndTheLimitsOfTheCheck(): void
    {
        $this->sandbox->writeFile(self::TARGET, self::fixture('vulnerable'));

        $remediation = $this->runCheck('2.4.9')[0]['evidence']['remediation'];

        self::assertStringContainsString('APSB26-92', $remediation);
        self::assertStringContainsString('ka-40380', $remediation);
        self::assertStringContainsString('July 2026', $remediation);
        self::assertStringContainsString('reload PHP-FPM on every node', $remediation);
        self::assertStringContainsString('Adobe does not say which change', $remediation);
        self::assertStringContainsString('does NOT test the store', $remediation);
    }

    /**
     * @param list<array<string,mixed>> $findings
     */
    private function assertUnknown(array $findings): void
    {
        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame(
            [self::TARGET => Cve202671362PatchCheck::STATE_UNKNOWN],
            $findings[0]['evidence']['files']
        );
        self::assertStringContainsString('could not be classified', $findings[0]['evidence']['explanation']);
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function runCheck(string $version): array
    {
        $metadata = $this->createMock(ProductMetadataInterface::class);
        $metadata->method('getVersion')->willReturn($version);

        return (new Cve202671362PatchCheck($this->sandbox->magentoRoot(), $metadata))->run();
    }

    /**
     * @param string $variant `patched` | `vulnerable`
     */
    private static function fixture(string $variant, string $name = 'Edit.php.txt'): string
    {
        $contents = file_get_contents(__DIR__ . '/_files/cve-2026-71362/' . $variant . '/' . $name);
        self::assertIsString($contents);

        return $contents;
    }
}

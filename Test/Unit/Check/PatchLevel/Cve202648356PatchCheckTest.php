<?php

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\PatchLevel;

use IronCart\Scan\Check\PatchLevel\Cve202648356PatchCheck;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Filesystem\FilesystemSandbox;
use Magento\Framework\App\ProductMetadataInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \IronCart\Scan\Check\PatchLevel\Cve202648356PatchCheck
 */
class Cve202648356PatchCheckTest extends TestCase
{
    /**
     * Fixture basename => install path relative to the Magento root.
     */
    private const TARGETS = [
        'store-config.xml.txt' => 'vendor/magento/module-store/etc/config.xml',
        'customer-config.xml.txt' => 'vendor/magento/module-customer/etc/config.xml',
        'GuestCartRepository.php.txt' => 'vendor/magento/module-quote/Model/GuestCart/GuestCartRepository.php',
        'Item.php.txt' => 'vendor/magento/module-catalog-inventory/Model/ResourceModel/Stock/Item.php',
    ];

    private const UPLOAD_CHANGE_FILE =
        'vendor/magento/module-catalog/Model/Product/Option/Type/File/ImageContentProcessor.php';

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
        $this->installAll('vulnerable');

        $findings = $this->runCheck($version);

        self::assertCount(1, $findings);
        self::assertSame('IC-004', $findings[0]['id']);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
        self::assertSame('https://ironcart.dev/docs/checks/IC-004', $findings[0]['remediation_url']);
        self::assertSame('CVE-2026-48356', $findings[0]['evidence']['cve']);
        self::assertSame('APSB26-73', $findings[0]['evidence']['bulletin']);
        self::assertSame($version, $findings[0]['evidence']['version']);
        self::assertSame(
            array_fill_keys(array_values(self::TARGETS), Cve202648356PatchCheck::STATE_VULNERABLE),
            $findings[0]['evidence']['files']
        );
        self::assertArrayNotHasKey('explanation', $findings[0]['evidence']);
    }

    /**
     * Adobe builds the patch only for the latest `-pN`, so earlier releases
     * on the 2.4.4 and 2.4.5 lines are unpatched for certain.
     *
     * @return array<string,array{string}>
     */
    public static function affectedVersions(): array
    {
        return [
            '2.4.4 line, behind' => ['2.4.4-p17'],
            '2.4.5 line, behind' => ['2.4.5-p14'],
            '2.4.6 line' => ['2.4.6-p15'],
            '2.4.7 line' => ['2.4.7-p10'],
            '2.4.8 line' => ['2.4.8-p5'],
            '2.4.9' => ['2.4.9'],
        ];
    }

    /**
     * @dataProvider unverifiedVersions
     */
    public function testVersionWithoutPublicPatchFileIsReportedAsUndetermined(string $version): void
    {
        $this->installAll('vulnerable');

        $findings = $this->runCheck($version);

        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertStringContainsString('could not be determined', $findings[0]['title']);
        self::assertStringContainsString('has not been verified', $findings[0]['evidence']['explanation']);
        self::assertStringContainsString('patch-status', $findings[0]['evidence']['explanation']);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function unverifiedVersions(): array
    {
        return [
            '2.4.4-p18' => ['2.4.4-p18'],
            '2.4.5-p17' => ['2.4.5-p17'],
        ];
    }

    /**
     * 2.4.9 ships the upload code change; 2.4.10-alpha1 ships the July patch
     * as well.
     *
     * @dataProvider patchedVersions
     */
    public function testPatchedStoreWithUploadChangeReturnsNoFindings(string $version): void
    {
        $this->installAll('patched');
        $this->sandbox->writeFile(self::UPLOAD_CHANGE_FILE, "<?php\n");

        self::assertSame([], $this->runCheck($version));
    }

    /**
     * @return array<string,array{string}>
     */
    public static function patchedVersions(): array
    {
        return [
            '2.4.9 patched' => ['2.4.9'],
            '2.4.10-alpha1 unaffected' => ['2.4.10-alpha1'],
        ];
    }

    /**
     * @dataProvider patchedVersionsWithoutUploadChange
     */
    public function testPatchedStoreWithoutUploadChangeGetsOneInfoFinding(string $version): void
    {
        $this->installAll('patched');

        $findings = $this->runCheck($version);

        self::assertCount(1, $findings);
        self::assertSame('IC-004', $findings[0]['id']);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertStringContainsString('patch is applied', $findings[0]['title']);

        $evidence = $findings[0]['evidence'];
        self::assertSame($version, $evidence['version']);
        self::assertSame(self::UPLOAD_CHANGE_FILE, $evidence['missing_file']);
        self::assertSame(
            array_fill_keys(array_values(self::TARGETS), Cve202648356PatchCheck::STATE_PATCHED),
            $evidence['files']
        );
        self::assertStringContainsString('Adobe states that it fixes', $evidence['explanation']);
        self::assertStringContainsString('GHSA-p3ch-8535-fp8j', $evidence['explanation']);
        self::assertStringContainsString('has not found that the store is vulnerable', $evidence['explanation']);
        self::assertStringContainsString('pub/media/custom_options/', $evidence['remediation']);
        self::assertStringContainsString('WAF rule', $evidence['remediation']);
        // The store already has the patch, so do not tell it to apply the patch.
        self::assertStringNotContainsString('isolated patch', $evidence['remediation']);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function patchedVersionsWithoutUploadChange(): array
    {
        return [
            '2.4.4-p18' => ['2.4.4-p18'],
            '2.4.6-p15' => ['2.4.6-p15'],
            '2.4.7-p10' => ['2.4.7-p10'],
            '2.4.8-p5' => ['2.4.8-p5'],
        ];
    }

    /**
     * For example, a later `composer install` redeployed one module.
     *
     * @dataProvider fixtures
     */
    public function testSingleRevertedFileIsCritical(string $fixture): void
    {
        $this->installAll('patched');
        $this->install($fixture, 'vulnerable');

        $findings = $this->runCheck('2.4.9');

        self::assertCount(1, $findings);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
        self::assertSame(
            [self::TARGETS[$fixture]],
            array_keys($findings[0]['evidence']['files'], Cve202648356PatchCheck::STATE_VULNERABLE, true)
        );
    }

    /**
     * @dataProvider fixtures
     */
    public function testUnrecognisedFileIsInfo(string $fixture): void
    {
        $this->installAll('patched');
        $this->sandbox->writeFile(self::TARGETS[$fixture], "customised file matching neither signature\n");

        $findings = $this->runCheck('2.4.9');

        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame(
            [self::TARGETS[$fixture]],
            array_keys($findings[0]['evidence']['files'], Cve202648356PatchCheck::STATE_UNKNOWN, true)
        );
        self::assertStringContainsString('could not be classified', $findings[0]['evidence']['explanation']);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function fixtures(): array
    {
        $cases = [];
        foreach (array_keys(self::TARGETS) as $fixture) {
            $cases[$fixture] = [$fixture];
        }

        return $cases;
    }

    public function testNonVendorLayoutIsInfo(): void
    {
        $this->sandbox->makeDir('app/code/Magento');

        $findings = $this->runCheck('2.4.9');

        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame(
            array_fill_keys(array_values(self::TARGETS), Cve202648356PatchCheck::STATE_UNKNOWN),
            $findings[0]['evidence']['files']
        );
    }

    /**
     * @dataProvider commentedOutFixes
     */
    public function testCommentedOutFixIsNotReportedAsPatched(string $fixture, string $line, string $comment): void
    {
        $patched = $this->fixture('patched', $fixture);
        self::assertStringContainsString($line, $patched);
        $this->installAll('patched');
        $this->sandbox->writeFile(self::TARGETS[$fixture], str_replace($line, $comment, $patched));

        $findings = $this->runCheck('2.4.9');

        self::assertCount(1, $findings);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame(
            [self::TARGETS[$fixture]],
            array_keys($findings[0]['evidence']['files'], Cve202648356PatchCheck::STATE_UNKNOWN, true)
        );
    }

    /**
     * @return array<string,array{string,string,string}>
     */
    public static function commentedOutFixes(): array
    {
        $guest = '$this->getGuestCart->checkIsGuestCart((int)$quote->getCustomerId(), $cartId);';
        $item = '$safeQty = is_finite($rawQty) ? $rawQty : 0.0;';
        $customer = "        </customer>\n    </default>\n";

        return [
            'store config' => ['store-config.xml.txt', '<php8>php8</php8>', '<!-- <php8>php8</php8> -->'],
            'customer config' => ['customer-config.xml.txt', $customer, "<!--\n" . $customer . "-->\n"],
            'guest cart' => ['GuestCartRepository.php.txt', $guest, '// ' . $guest],
            'stock item' => ['Item.php.txt', $item, '// ' . $item],
        ];
    }

    public function testCrlfFilesAreClassifiedLikeLfFiles(): void
    {
        foreach (self::TARGETS as $fixture => $target) {
            $this->sandbox->writeFile($target, str_replace("\n", "\r\n", $this->fixture('patched', $fixture)));
        }
        $this->sandbox->writeFile(self::UPLOAD_CHANGE_FILE, "<?php\n");
        self::assertSame([], $this->runCheck('2.4.9'));

        foreach (self::TARGETS as $fixture => $target) {
            $this->sandbox->writeFile($target, str_replace("\n", "\r\n", $this->fixture('vulnerable', $fixture)));
        }
        $findings = $this->runCheck('2.4.9');
        self::assertCount(1, $findings);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
        self::assertSame(
            array_fill_keys(array_values(self::TARGETS), Cve202648356PatchCheck::STATE_VULNERABLE),
            $findings[0]['evidence']['files']
        );
    }

    public function testFileCarryingBothMarkersIsUnknownNotPatched(): void
    {
        $this->installAll('patched');
        $this->sandbox->writeFile(
            self::TARGETS['Item.php.txt'],
            $this->fixture('vulnerable', 'Item.php.txt') . $this->fixture('patched', 'Item.php.txt')
        );

        self::assertSame(Severity::INFO, $this->runCheck('2.4.9')[0]['severity']);
    }

    public function testRemediationNamesThePatchAndTheLimitsOfTheCheck(): void
    {
        $this->installAll('vulnerable');

        $remediation = $this->runCheck('2.4.9')[0]['evidence']['remediation'];

        self::assertStringContainsString('APSB26-73', $remediation);
        self::assertStringContainsString('ka-37421', $remediation);
        self::assertStringContainsString('pub/media/custom_options/', $remediation);
        self::assertStringContainsString('does NOT test the upload endpoint', $remediation);
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function runCheck(string $version): array
    {
        $metadata = $this->createMock(ProductMetadataInterface::class);
        $metadata->method('getVersion')->willReturn($version);

        return (new Cve202648356PatchCheck($this->sandbox->magentoRoot(), $metadata))->run();
    }

    /**
     * @param string $variant `patched` | `vulnerable`
     */
    private function installAll(string $variant): void
    {
        foreach (array_keys(self::TARGETS) as $fixture) {
            $this->install($fixture, $variant);
        }
    }

    private function install(string $fixture, string $variant): void
    {
        $this->sandbox->writeFile(self::TARGETS[$fixture], $this->fixture($variant, $fixture));
    }

    private function fixture(string $variant, string $name): string
    {
        $contents = file_get_contents(__DIR__ . '/_files/cve-2026-48356/' . $variant . '/' . $name);
        self::assertIsString($contents);

        return $contents;
    }
}

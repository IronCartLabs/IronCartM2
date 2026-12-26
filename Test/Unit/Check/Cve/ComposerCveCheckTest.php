<?php

/**
 * IronCart_Scan — IC-060 ComposerCveCheck unit tests.
 *
 * Exercises the four acceptance-criteria contracts the issue body locks in:
 *
 *   1. Opt-in default is false → emits a single info-level finding pointing
 *      the operator at the admin config switch.
 *   2. URL host-check rejects non-`ironcart.dev` destinations (the
 *      check class hardcodes the URL but we still assert the fake's
 *      enforcement matches the production client).
 *   3. Batching kicks in at 500 packages and chunks into 200-element
 *      requests (one chunk per `post()` call).
 *   4. Transport failure emits exactly one IC-061 LOW finding with the
 *      documented shape.
 *
 * Severity grading from the proxy's CVSS score is also covered — that's
 * what the issue body promises for IC-060's finding output.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Cve;

use IronCart\Scan\Check\Cve\ComposerCveCheck;
use IronCart\Scan\Check\Cve\CurlCveProxyClient;
use IronCart\Scan\Check\Cve\CveProxyClient;
use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Module\ModuleListInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \IronCart\Scan\Check\Cve\ComposerCveCheck
 */
class ComposerCveCheckTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        $this->tempFiles = [];
    }

    public function testOptInDefaultIsFalseAndReportsDisabledStatus(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        $proxy = new FakeCveProxyClient([]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: false);

        $findings = $check->run();

        self::assertCount(1, $findings, 'Disabled state emits exactly one finding.');
        self::assertSame('IC-060', $findings[0]['id']);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame('disabled', $findings[0]['evidence']['status']);
        self::assertSame(
            ComposerCveCheck::CONFIG_ENABLED,
            $findings[0]['evidence']['config_path']
        );
        self::assertStringContainsString(
            'Stores → Configuration → Ironcart → Scan',
            $findings[0]['evidence']['enable_via']
        );
        self::assertSame(
            [],
            $proxy->calls,
            'When disabled, no outbound call is attempted.'
        );
    }

    public function testHostCheckRejectsEvilCom(): void
    {
        // The production CurlCveProxyClient hard-codes the host check;
        // assert it directly so a misconfigured proxy URL can never
        // exfiltrate the composer manifest to a third party.
        $client = new CurlCveProxyClient();
        $result = $client->post(
            'https://evil.com/api/cve',
            ['schema_version' => '1', 'packages' => []],
            'IronCart-Scan/test (cve-cross-reference)'
        );
        self::assertNull(
            $result,
            'Host check must reject any non-ironcart.dev destination before opening a socket.'
        );
    }

    public function testHostCheckRejectsSubdomainImpersonation(): void
    {
        $client = new CurlCveProxyClient();
        // `ironcart.dev.attacker.com` parses as host = ironcart.dev.attacker.com,
        // NOT ironcart.dev — the strcasecmp must reject it.
        $result = $client->post(
            'https://ironcart.dev.attacker.com/api/cve',
            ['schema_version' => '1', 'packages' => []],
            'IronCart-Scan/test (cve-cross-reference)'
        );
        self::assertNull($result);
    }

    public function testHostCheckRejectsMalformedUrl(): void
    {
        $client = new CurlCveProxyClient();
        self::assertNull($client->post('not a url', [], 'ua'));
        self::assertNull($client->post('', [], 'ua'));
    }

    public function testFakeClientMirrorsProductionHostCheck(): void
    {
        // Belt-and-braces: the FakeCveProxyClient must reject non-allowed
        // hosts too, so unit tests don't get a false positive against a
        // typo in the check's PROXY_URL constant.
        $fake = new FakeCveProxyClient([['findings' => []]]);
        $result = $fake->post(
            'https://evil.com/api/cve',
            ['schema_version' => '1', 'packages' => []],
            'ua'
        );
        self::assertNull($result);
        self::assertSame([], $fake->calls);
    }

    public function testEmitsFallbackOnProxyFailure(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        // Empty response queue → fake returns null → IC-061.
        $proxy = new FakeCveProxyClient([null]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $findings = $check->run();

        self::assertCount(1, $findings);
        self::assertSame('IC-061', $findings[0]['id']);
        self::assertSame(Severity::LOW, $findings[0]['severity']);
        self::assertSame('OSV cross-reference unavailable', $findings[0]['title']);
        self::assertSame('unavailable', $findings[0]['evidence']['status']);
        self::assertSame(ComposerCveCheck::PROXY_URL, $findings[0]['evidence']['proxy_url']);
        self::assertSame(
            'https://ironcart.dev/docs/checks/IC-061',
            $findings[0]['remediation_url']
        );
    }

    /**
     * @dataProvider unusableFindings
     */
    public function testEmitsFallbackWhenFindingsIsNotAList(mixed $value): void
    {
        $lockPath = $this->writeLock([['name' => 'vendor/pkg', 'version' => '1.0.0']]);
        $proxy = new FakeCveProxyClient([['findings' => $value]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertSame(['IC-061'], array_column($findings, 'id'));
    }

    /**
     * @return array<string,array{mixed}>
     */
    public static function unusableFindings(): array
    {
        return [
            'null' => [null],
            'text' => ['none'],
            'object' => [['0x' => ['package' => 'vendor/pkg', 'advisory_id' => 'GHSA-x']]],
        ];
    }

    public function testEmitsFallbackOnMissingFindingsArray(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        $proxy = new FakeCveProxyClient([['unexpected' => 'shape']]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $findings = $check->run();

        self::assertCount(1, $findings);
        self::assertSame('IC-061', $findings[0]['id']);
        self::assertStringContainsString(
            'unexpected response shape',
            $findings[0]['evidence']['reason']
        );
    }

    public function testEmitsFallbackOnMissingComposerLock(): void
    {
        $proxy = new FakeCveProxyClient([]);
        $check = new ComposerCveCheck(
            new ComposerLockReader('/nonexistent/composer.lock'),
            $proxy,
            $this->stubScopeConfig(true),
            $this->stubModuleList('0.2.0')
        );

        $findings = $check->run();

        self::assertCount(1, $findings);
        self::assertSame('IC-061', $findings[0]['id']);
        self::assertStringContainsString('composer.lock unavailable', $findings[0]['evidence']['reason']);
        self::assertSame([], $proxy->calls, 'Lockfile failure must short-circuit before any POST.');
    }

    public function testSinglePostWhenPackageCountUnderThreshold(): void
    {
        $packages = [];
        for ($i = 0; $i < 250; $i++) {
            $packages[] = ['name' => 'vendor/pkg-' . $i, 'version' => '1.0.0'];
        }
        $lockPath = $this->writeLock($packages);

        $proxy = new FakeCveProxyClient([['findings' => []]]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $check->run();

        self::assertCount(1, $proxy->calls, 'At 250 packages we send a single batch.');
        self::assertCount(250, $proxy->calls[0]['payload']['packages']);
    }

    public function testBatchesAt500PackagesIntoChunksOf200(): void
    {
        // 501 packages → batching kicks in → ceil(501 / 200) = 3 chunks
        // of (200, 200, 101).
        $packages = [];
        for ($i = 0; $i < 501; $i++) {
            $packages[] = ['name' => 'vendor/pkg-' . $i, 'version' => '1.0.0'];
        }
        $lockPath = $this->writeLock($packages);

        // Three successful empty responses so all batches complete.
        $proxy = new FakeCveProxyClient([
            ['findings' => []],
            ['findings' => []],
            ['findings' => []],
        ]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $check->run();

        self::assertCount(3, $proxy->calls, 'Batching at 500 yields three chunks for 501 packages.');
        self::assertCount(200, $proxy->calls[0]['payload']['packages']);
        self::assertCount(200, $proxy->calls[1]['payload']['packages']);
        self::assertCount(101, $proxy->calls[2]['payload']['packages']);
    }

    public function testHappyPathSeverityGradingFromCvssScore(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/crit', 'version' => '1.0.0'],
            ['name' => 'vendor/high', 'version' => '1.0.0'],
            ['name' => 'vendor/med',  'version' => '1.0.0'],
            ['name' => 'vendor/low',  'version' => '1.0.0'],
        ]);

        $proxy = new FakeCveProxyClient([[
            'findings' => [
                [
                    'package' => 'vendor/crit',
                    'version' => '1.0.0',
                    'advisory_id' => 'GHSA-aaaa',
                    'severity' => 'critical',
                    'summary' => 'crit',
                    'cvss_score' => 9.8,
                    'remediation_url' => 'https://ironcart.dev/docs/checks/IC-060#GHSA-aaaa',
                ],
                [
                    'package' => 'vendor/high',
                    'version' => '1.0.0',
                    'advisory_id' => 'GHSA-bbbb',
                    'severity' => 'high',
                    'summary' => 'high',
                    'cvss_score' => 7.5,
                    'remediation_url' => '',
                ],
                [
                    'package' => 'vendor/med',
                    'version' => '1.0.0',
                    'advisory_id' => 'GHSA-cccc',
                    'severity' => 'medium',
                    'summary' => 'med',
                    'cvss_score' => 5.0,
                    'remediation_url' => '',
                ],
                [
                    'package' => 'vendor/low',
                    'version' => '1.0.0',
                    'advisory_id' => 'GHSA-dddd',
                    'severity' => 'low',
                    'summary' => 'low',
                    'cvss_score' => 2.1,
                    'remediation_url' => '',
                ],
            ],
        ]]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $findings = $check->run();

        self::assertCount(4, $findings);
        $bySeverity = [];
        foreach ($findings as $finding) {
            $bySeverity[$finding['evidence']['package']] = $finding['severity'];
        }
        self::assertSame(Severity::CRITICAL, $bySeverity['vendor/crit']);
        self::assertSame(Severity::HIGH, $bySeverity['vendor/high']);
        self::assertSame(Severity::MEDIUM, $bySeverity['vendor/med']);
        self::assertSame(Severity::LOW, $bySeverity['vendor/low']);
    }

    public function testRemediationUrlFallsBackToCheckDocsAnchor(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        $proxy = new FakeCveProxyClient([[
            'findings' => [[
                'package' => 'vendor/pkg',
                'version' => '1.0.0',
                'advisory_id' => 'GHSA-noremediation',
                'severity' => 'high',
                'summary' => '',
                'cvss_score' => 7.5,
                'remediation_url' => '', // empty → check synthesises one
            ]],
        ]]);

        $finding = $this->makeCheck($lockPath, $proxy, enabled: true)->run()[0];

        self::assertSame(
            'https://ironcart.dev/docs/checks/IC-060#GHSA-noremediation',
            $finding['remediation_url']
        );
    }

    public function testMalformedFindingRowsAreReportedAsIncomplete(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        $proxy = new FakeCveProxyClient([[
            'findings' => [
                'not-an-array',
                ['package' => '', 'advisory_id' => 'GHSA-x'],  // empty package
                ['package' => 'vendor/pkg', 'advisory_id' => ''], // empty advisory
                ['package' => 'vendor/pkg', 'advisory_id' => "GHSA-x\e[31m"],
                ['package' => 'vendor/not-asked', 'advisory_id' => 'GHSA-x'],
                [
                    'package' => 'vendor/pkg',
                    'version' => '1.0.0',
                    'advisory_id' => 'GHSA-good',
                    'severity' => 'high',
                    'summary' => 'ok',
                    'cvss_score' => 7.5,
                    'remediation_url' => '',
                ],
            ],
        ]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertCount(2, $findings, 'The well-formed row, and one finding about the rest.');
        self::assertSame('GHSA-good', $findings[0]['evidence']['advisory_id']);
        self::assertSame('IC-061', $findings[1]['id']);
        self::assertSame('OSV cross-reference incomplete', $findings[1]['title']);
        self::assertSame(5, $findings[1]['evidence']['unreadable_answers']);
    }

    /**
     * The proxy answers 400 to a request with one package in two versions.
     */
    public function testAPackageIsNeverSentTwice(): void
    {
        $path = $this->writeLock([]);
        file_put_contents($path, json_encode([
            'packages' => [
                ['name' => 'vendor/pkg', 'version' => '1.0.0'],
                ['name' => 'vendor/case', 'version' => '1.0.0'],
            ],
            'packages-dev' => [
                ['name' => 'vendor/pkg', 'version' => '2.0.0'],
                ['name' => 'Vendor/Case', 'version' => '2.0.0'],
            ],
        ], JSON_THROW_ON_ERROR));
        $proxy = new FakeCveProxyClient([['findings' => []]]);

        $this->makeCheck($path, $proxy, enabled: true)->run();

        $names = array_map('strtolower', array_column($proxy->calls[0]['payload']['packages'], 'name'));
        self::assertSame(['vendor/pkg', 'vendor/case'], $names);
    }

    /**
     * The proxy refuses a whole request over one such version.
     */
    public function testAVersionTheProxyRefusesIsLeftOutAndReported(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
            ['name' => 'vendor/branch', 'version' => 'dev-feature/checkout'],
        ]);
        $proxy = new FakeCveProxyClient([['findings' => []]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertSame([['name' => 'vendor/pkg', 'version' => '1.0.0']], $proxy->calls[0]['payload']['packages']);
        self::assertCount(1, $findings);
        self::assertSame(['vendor/branch'], $findings[0]['evidence']['packages']);
    }

    /**
     * Advisories are listed by release version, so a branch matches the wrong ones.
     *
     * @dataProvider branchVersionProvider
     */
    public function testAPackageInstalledFromABranchIsLeftOutAndReported(string $version): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
            ['name' => 'vendor/branch', 'version' => $version],
        ]);
        $proxy = new FakeCveProxyClient([['findings' => []]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertSame([['name' => 'vendor/pkg', 'version' => '1.0.0']], $proxy->calls[0]['payload']['packages']);
        self::assertSame(['IC-061'], array_column($findings, 'id'));
        self::assertSame('OSV cross-reference incomplete', $findings[0]['title']);
        self::assertSame(Severity::INFO, $findings[0]['severity']);
        self::assertSame(1, $findings[0]['evidence']['packages_not_checked']);
        self::assertSame(['vendor/branch'], $findings[0]['evidence']['packages']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function branchVersionProvider(): array
    {
        return [
            'default branch' => ['dev-main'],
            'upper case' => ['DEV-main'],
            'ticket branch' => ['dev-ABC-123.fix'],
            'numeric branch' => ['2.x-dev'],
            'longer numeric branch' => ['2.4.x-dev'],
            'numeric branch with a v' => ['v3.x-dev'],
        ];
    }

    /**
     * Magento's own lockfile can hold branch packages, so those alone are only
     * information. Any other gap in the answer stays a LOW finding.
     *
     * @dataProvider otherGapProvider
     *
     * @param list<array{name:string, version:string}> $extra Packages besides the branch package.
     * @param list<mixed>                              $rows  Rows the proxy answers with.
     */
    public function testAnyOtherGapKeepsTheFindingLow(array $extra, array $rows): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
            ['name' => 'vendor/branch', 'version' => 'dev-main'],
            ...$extra,
        ]);
        $proxy = new FakeCveProxyClient([['findings' => $rows]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertSame(['IC-061'], array_column($findings, 'id'));
        self::assertSame(Severity::LOW, $findings[0]['severity']);
    }

    /**
     * @return array<string, array{list<array{name:string, version:string}>, list<mixed>}>
     */
    public static function otherGapProvider(): array
    {
        return [
            'an advisory that cannot be read' => [[], [['package' => 'vendor/pkg', 'advisory_id' => '']]],
            'a version that is no branch and cannot be looked up' => [
                [['name' => 'vendor/long', 'version' => '1.0.0-' . str_repeat('a', 64)]],
                [],
            ],
        ];
    }

    public function testPreReleasesAndPatchReleasesAreLookedUp(): void
    {
        $versions = ['2.4.8-beta1', '1.0.0-RC1', '2.4.7-p1', '1.0.0-alpha.2', '1.0.0+build-7', '3.0.0-devel'];
        $packages = [];
        foreach ($versions as $i => $version) {
            $packages[] = ['name' => 'vendor/pkg-' . $i, 'version' => $version];
        }
        $proxy = new FakeCveProxyClient([['findings' => []]]);

        $findings = $this->makeCheck($this->writeLock($packages), $proxy, enabled: true)->run();

        self::assertSame($packages, $proxy->calls[0]['payload']['packages']);
        self::assertSame([], $findings);
    }

    public function testNothingIsSentWhenNoVersionCanBeLookedUp(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/branch', 'version' => 'dev-feature/checkout'],
            ['name' => 'vendor/main', 'version' => 'dev-main'],
            ['name' => 'vendor/numeric', 'version' => '2.4.x-dev'],
        ]);
        $proxy = new FakeCveProxyClient([]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertSame([], $proxy->calls);
        self::assertCount(1, $findings);
        self::assertSame('IC-061', $findings[0]['id']);
        self::assertSame(
            ['vendor/branch', 'vendor/main', 'vendor/numeric'],
            $findings[0]['evidence']['packages']
        );
    }

    /**
     * A row that counts packages instead of naming one is not an advisory,
     * and it is not dropped silently either.
     */
    public function testARowAboutNoSinglePackageIsNotReportedAsAnAdvisory(): void
    {
        $lockPath = $this->writeLock([['name' => 'vendor/pkg', 'version' => '1.0.0']]);
        $proxy = new FakeCveProxyClient([['findings' => [[
            'package' => '2 packages installed from a branch',
            'version' => 'branch',
            'advisory_id' => 'NOT-CHECKED',
            'severity' => 'info',
            'summary' => 'Not checked for known advisories.',
            'cvss_score' => null,
            'remediation_url' => 'https://ironcart.dev/docs/checks/IC-060',
        ]]]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertSame(['IC-061'], array_column($findings, 'id'));
        self::assertSame('incomplete', $findings[0]['evidence']['status']);
        self::assertSame(1, $findings[0]['evidence']['unreadable_answers']);
    }

    public function testACompleteAnswerWithoutAdvisoriesGivesNoFinding(): void
    {
        $lockPath = $this->writeLock([['name' => 'vendor/pkg', 'version' => '1.0.0']]);
        $proxy = new FakeCveProxyClient([['findings' => []]]);

        self::assertSame([], $this->makeCheck($lockPath, $proxy, enabled: true)->run());
    }

    /**
     * Advisory text is written by third parties and is printed, stored and
     * uploaded.
     */
    public function testServerTextIsCheckedBeforeItReachesAFinding(): void
    {
        $lockPath = $this->writeLock([['name' => 'vendor/pkg', 'version' => '1.0.0']]);
        $row = json_decode(<<<'JSON'
            {
                "package": "vendor/pkg",
                "version": "\u001b[2J<fg=red>9.9.9</>",
                "advisory_id": "CVE-2099-0001",
                "severity": "<b>worst</b>",
                "summary": "  one\u001b[31m\r\ntwo\u009b\u202ethree ",
                "cvss_score": 1e999,
                "remediation_url": "javascript:alert(1)"
            }
            JSON, true, 8, JSON_THROW_ON_ERROR);
        $long = ['summary' => str_repeat('ä', 5000), 'remediation_url' => 'https://ironcart.dev.example/x'] + $row;
        $proxy = new FakeCveProxyClient([['findings' => [$row, $long]]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertCount(2, $findings);
        self::assertSame(
            [
                'id' => 'IC-060',
                'title' => 'vendor/pkg — CVE-2099-0001',
                'severity' => Severity::MEDIUM,
                'evidence' => [
                    'package' => 'vendor/pkg',
                    'installed_version' => '1.0.0',
                    'advisory_id' => 'CVE-2099-0001',
                    'summary' => 'one [31m two three',
                    'cvss_score' => null,
                    'declared_severity' => null,
                ],
                'remediation_url' => 'https://ironcart.dev/docs/checks/IC-060#CVE-2099-0001',
            ],
            $findings[0]
        );
        self::assertSame(500, mb_strlen($findings[1]['evidence']['summary']));
        self::assertSame($findings[0]['remediation_url'], $findings[1]['remediation_url']);
        self::assertNotFalse(json_encode($findings), 'an infinite score must not break the JSON report');
    }

    /**
     * The proxy sends no score when OSV has only a rating (IronCartWeb#1678).
     */
    public function testDeclaredSeverityIsUsedWithoutAScore(): void
    {
        $lockPath = $this->writeLock([['name' => 'magento/product-community-edition', 'version' => '2.4.9']]);
        $proxy = new FakeCveProxyClient([['findings' => [[
            'package' => 'magento/product-community-edition',
            'version' => '2.4.9',
            'advisory_id' => 'CVE-2099-0001',
            'severity' => 'critical',
            'summary' => 'x',
            'cvss_score' => null,
            'remediation_url' => 'https://ironcart.dev/docs/checks/IC-060#CVE-2099-0001',
        ]]]]);

        $findings = $this->makeCheck($lockPath, $proxy, enabled: true)->run();

        self::assertCount(1, $findings);
        self::assertSame(Severity::CRITICAL, $findings[0]['severity']);
    }

    public function testPayloadHasNoStoreIdentifiers(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        $proxy = new FakeCveProxyClient([['findings' => []]]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $check->run();

        self::assertCount(1, $proxy->calls);
        $payload = $proxy->calls[0]['payload'];
        // Allowed keys are exactly {schema_version, source, packages}.
        self::assertSame(
            ['schema_version', 'source', 'packages'],
            array_keys($payload),
            'Payload top-level keys must be schema_version / source / packages only.'
        );
        self::assertSame('1', $payload['schema_version']);
        self::assertStringStartsWith('ironcart-magento-scan/', $payload['source']);
        // Each package row is name + version only — no extra metadata.
        foreach ($payload['packages'] as $row) {
            self::assertSame(['name', 'version'], array_keys($row));
        }
        // User-Agent identifies the module, not the merchant.
        self::assertStringStartsWith(
            'IronCart-Scan/',
            $proxy->calls[0]['userAgent']
        );
        self::assertStringContainsString(
            'cve-cross-reference',
            $proxy->calls[0]['userAgent']
        );
    }

    public function testPostUrlPinsToConfiguredProxyEndpoint(): void
    {
        $lockPath = $this->writeLock([
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]);
        $proxy = new FakeCveProxyClient([['findings' => []]]);
        $check = $this->makeCheck($lockPath, $proxy, enabled: true);

        $check->run();

        self::assertSame(ComposerCveCheck::PROXY_URL, $proxy->calls[0]['url']);
        self::assertSame('https://ironcart.dev/api/cve', $proxy->calls[0]['url']);
        // Sanity-check the host part matches the client's allowlist.
        self::assertSame(
            CveProxyClient::ALLOWED_HOST,
            parse_url($proxy->calls[0]['url'], PHP_URL_HOST)
        );
    }

    /**
     * Write a composer.lock fixture under the system temp dir and queue
     * it for tearDown cleanup.
     *
     * @param list<array{name:string, version:string}> $packages
     */
    private function writeLock(array $packages): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ironcart-cve-test-');
        if ($path === false) {
            self::fail('Unable to create tempfile.');
        }
        $this->tempFiles[] = $path;
        $payload = ['packages' => $packages, 'packages-dev' => []];
        file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
        return $path;
    }

    private function makeCheck(
        string $lockPath,
        CveProxyClient $proxy,
        bool $enabled
    ): ComposerCveCheck {
        return new ComposerCveCheck(
            new ComposerLockReader($lockPath),
            $proxy,
            $this->stubScopeConfig($enabled),
            $this->stubModuleList('0.2.0')
        );
    }

    private function stubScopeConfig(bool $enabled): ScopeConfigInterface
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')
            ->willReturnCallback(static function (string $path) use ($enabled): bool {
                return $path === ComposerCveCheck::CONFIG_ENABLED ? $enabled : false;
            });
        return $config;
    }

    private function stubModuleList(string $version): ModuleListInterface
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('getOne')->willReturn([
            'name' => 'IronCart_Scan',
            'setup_version' => $version,
        ]);
        return $moduleList;
    }
}

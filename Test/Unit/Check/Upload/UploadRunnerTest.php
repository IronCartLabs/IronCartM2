<?php

/**
 * IronCart_Scan — UploadRunner unit tests.
 *
 * Covers the critical invariants documented on IronCartLabs/IronCartM2#57:
 *
 *   - Upload disabled → exit 0, never invokes HTTP client
 *   - Upload enabled, no token → non-zero exit, never invokes HTTP client
 *   - Host mismatch is enforced
 *   - Payload size guard (> 500 findings, > 1000 packages) → rejection
 *   - Payload JSON has no `admin_email` / `operator_email` keys anywhere
 *   - 2xx → prints `view_url`
 *   - 401 → non-zero exit, never leaks response body
 *   - 5xx → retry behavior covered indirectly via FakeUploadClient queue
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Upload;

use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Check\Upload\UploadClient;
use IronCart\Scan\Check\Upload\UploadClientResult;
use IronCart\Scan\Check\Upload\UploadConfig;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Check\Upload\UploadRunner;
use IronCart\Scan\Check\Upload\UploadRunnerOutcome;
use IronCart\Scan\Model\ModuleVersion;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;

/**
 * @covers \IronCart\Scan\Check\Upload\UploadRunner
 * @covers \IronCart\Scan\Check\Upload\UploadPayloadBuilder
 * @covers \IronCart\Scan\Check\Upload\UploadConfig
 */
class UploadRunnerTest extends TestCase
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

    public function testDisabledExitsZeroAndNeverInvokesClient(): void
    {
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: false, token: '', client: $client);

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertSame([], $client->invocations, 'Disabled flow must never open a socket');
        self::assertStringContainsString('Upload disabled', $outcome->stdout);
    }

    public function testEnabledWithoutTokenExitsNonZeroAndNeverInvokesClient(): void
    {
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: '', client: $client);

        $outcome = $runner->run([]);

        self::assertNotSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertSame(UploadRunnerOutcome::EXIT_MISCONFIGURED, $outcome->exitCode);
        self::assertSame([], $client->invocations, 'Missing token must never open a socket');
        self::assertSame(
            'Upload enabled but no token configured. Nothing was uploaded. Uploading needs a Recon '
            . 'subscription. Ironcart issues upload tokens to subscribers on request: '
            . 'https://ironcart.dev/contact . Paste the token at '
            . 'Stores → Configuration → Ironcart → Scan Upload → Token.',
            $outcome->stderr
        );
    }

    public function testHostMismatchIsRejected(): void
    {
        // Mock the encryptor to return the same string (no real encryption
        // in unit tests) and override the endpoint via config to point at
        // a non-allowlisted host. The fake client mirrors the production
        // host check.
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(
            enabled: true,
            token: 'secret-token',
            client: $client,
            endpoint: 'https://evil.com/api/scan/ingest',
            allowedHost: 'ironcart.dev'
        );

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_MISCONFIGURED, $outcome->exitCode);
        self::assertStringContainsString('allow-list', $outcome->stderr);
    }

    public function testTooManyFindingsIsRejectedBeforeSocket(): void
    {
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $tooMany = array_fill(0, UploadPayloadBuilder::MAX_FINDINGS + 1, [
            'id' => 'IC-001',
            'title' => 'placeholder',
            'severity' => Severity::LOW,
            'evidence' => ['n' => 1],
            'remediation_url' => 'https://ironcart.dev/docs/checks/IC-001',
        ]);

        $outcome = $runner->run($tooMany);

        self::assertSame(UploadRunnerOutcome::EXIT_MISCONFIGURED, $outcome->exitCode);
        self::assertSame([], $client->invocations);
        self::assertStringContainsString('exceed', $outcome->stderr);
    }

    public function testTooManyComposerPackagesIsRejectedBeforeSocket(): void
    {
        // Synthesize a composer.lock with > 1000 packages.
        $packages = [];
        for ($i = 0; $i <= UploadPayloadBuilder::MAX_COMPOSER_PACKAGES; $i++) {
            $packages[] = ['name' => 'vendor/pkg-' . $i, 'version' => '1.0.0'];
        }
        $lockPath = $this->writeJson(['packages' => $packages]);

        $client = new FakeUploadClient();
        $runner = $this->makeRunner(
            enabled: true,
            token: 'tok',
            client: $client,
            composerLock: $lockPath
        );

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_MISCONFIGURED, $outcome->exitCode);
        self::assertSame([], $client->invocations);
        self::assertStringContainsString('package', $outcome->stderr);
    }

    public function testPayloadHasNoAdminEmailOrOperatorEmailAnywhere(): void
    {
        // Even when a finding's evidence contains a key called
        // `admin_email`, the runner must refuse to upload. This is the
        // hard PII invariant.
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $maliciousFindings = [[
            'id' => 'IC-011',
            'title' => 'Stale admin account',
            'severity' => Severity::MEDIUM,
            'evidence' => [
                'username_hash' => 'abc',
                // Hostile key — pretend a buggy future check tried to
                // include the admin's email in evidence. The runner MUST
                // refuse to upload.
                'admin_email' => 'kristian@example.com',
            ],
            'remediation_url' => 'https://ironcart.dev/docs/checks/IC-011',
        ]];

        $outcome = $runner->run($maliciousFindings);

        self::assertSame(UploadRunnerOutcome::EXIT_MISCONFIGURED, $outcome->exitCode);
        self::assertSame([], $client->invocations, 'Forbidden PII key must abort before socket open');
        self::assertStringContainsString('forbidden PII key', $outcome->stderr);
    }

    public function testSerializedPayloadContainsNoEmailKey(): void
    {
        // Happy path: scan with a normal finding. After build(), serialise
        // the JSON and assert the string never contains `admin_email`.
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $outcome = $runner->run([[
            'id' => 'IC-020',
            'title' => 'mage mode',
            'severity' => Severity::CRITICAL,
            'evidence' => ['mage_mode' => 'developer'],
            'remediation_url' => 'https://ironcart.dev/docs/checks/IC-020',
        ]]);

        self::assertSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertCount(1, $client->invocations);

        $serialised = json_encode($client->invocations[0]['payload'], JSON_THROW_ON_ERROR);
        self::assertIsString($serialised);
        self::assertStringNotContainsString('admin_email', $serialised);
        self::assertStringNotContainsString('operator_email', $serialised);
        self::assertStringNotContainsString('admin_username', $serialised);
    }

    public function testHappyPathPrintsViewUrl(): void
    {
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(200, 'https://ironcart.dev/scan/xyz', UploadClientResult::CATEGORY_OK),
        ];
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertSame('https://ironcart.dev/scan/xyz', $outcome->viewUrl);
        self::assertStringContainsString('https://ironcart.dev/scan/xyz', $outcome->stdout);
    }

    public function testAuthFailureExitsNonZeroAndNeverLeaksBody(): void
    {
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(401, null, UploadClientResult::CATEGORY_AUTH),
        ];
        $runner = $this->makeRunner(enabled: true, token: 'wrong-token', client: $client);

        $outcome = $runner->run([]);

        self::assertNotSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertSame(UploadRunnerOutcome::EXIT_MISCONFIGURED, $outcome->exitCode);
        self::assertStringContainsString('invalid or expired token', $outcome->stderr);
        // Never leaks raw body; stderr is the stable categorical label.
        self::assertStringNotContainsString('{"', $outcome->stderr);
    }

    public function testServerErrorExitsNonZero(): void
    {
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(500, null, UploadClientResult::CATEGORY_SERVER),
        ];
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_SERVER, $outcome->exitCode);
        self::assertStringContainsString('server error', $outcome->stderr);
    }

    public function testPayloadCarriesNormalisedBaseUrlAndModuleSource(): void
    {
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(
            enabled: true,
            token: 'tok',
            client: $client,
            // Trailing slash + mixed-case host — must be normalised by the builder.
            baseUrl: 'https://SHOP.example.com/'
        );

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        $payload = $client->invocations[0]['payload'];
        self::assertSame('https://shop.example.com', $payload['store']['base_url']);
        self::assertSame('1', $payload['schema_version']);
        self::assertStringStartsWith('ironcart-magento-scan/', $payload['source']);
    }

    public function testPayloadCarriesAuthorizationHeaderTokenVerbatim(): void
    {
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: 'my-very-real-token', client: $client);

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertSame('my-very-real-token', $client->invocations[0]['token']);
    }

    public function testModuleVersionOnTheWireComesFromModuleVersion(): void
    {
        // #243 — `source`, `store.module_version` and the User-Agent all
        // carry the version read through ModuleVersion (the test double
        // returns `test-module-version`), not a literal.
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $runner->run([]);

        $invocation = $client->invocations[0];
        self::assertSame('ironcart-magento-scan/test-module-version', $invocation['payload']['source']);
        self::assertSame('test-module-version', $invocation['payload']['store']['module_version']);
        self::assertSame('ironcart-magento-scan/test-module-version', $invocation['userAgent']);
    }

    public function testOutcomeIsMarkedSkippedOnlyWhenTheUploadGateIsOff(): void
    {
        // #243 — EXIT_OK covers both "uploaded" and "skipped because
        // upload is disabled". Callers that report what happened (the
        // cron log) need to tell them apart.
        $disabled = $this->makeRunner(enabled: false, token: '', client: new FakeUploadClient())->run([]);
        self::assertSame(UploadRunnerOutcome::EXIT_OK, $disabled->exitCode);
        self::assertTrue($disabled->skipped);

        $uploaded = $this->makeRunner(enabled: true, token: 'tok', client: new FakeUploadClient())->run([]);
        self::assertSame(UploadRunnerOutcome::EXIT_OK, $uploaded->exitCode);
        self::assertFalse($uploaded->skipped);

        $misconfigured = $this->makeRunner(enabled: true, token: '', client: new FakeUploadClient())->run([]);
        self::assertFalse($misconfigured->skipped);
    }

    public function testAdminUsernamesAreNeverUploaded(): void
    {
        // #243 — `--include-usernames` puts plaintext usernames in the
        // evidence of IC-011 / IC-012 / IC-013 / IC-014. They never
        // leave the store: run() has no parameter that lets them through.
        $client = new FakeUploadClient();
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $outcome = $runner->run($this->findingsWithUsernames());

        self::assertSame(UploadRunnerOutcome::EXIT_OK, $outcome->exitCode);
        self::assertCount(1, $client->invocations);
        $findings = $client->invocations[0]['payload']['findings'];

        // IC-011 shape: flat `usernames` list next to counts.
        self::assertSame(
            ['stale_count' => 2, 'total_active' => 5, 'threshold_days' => 90],
            $findings[0]['evidence']
        );
        // IC-012 shape: `username` nested in per-user records. The
        // record list keeps its shape and its admin user IDs.
        self::assertSame(
            ['total_active' => 5, 'unenrolled_privileged' => [['user_id' => 3], ['user_id' => 7]]],
            $findings[1]['evidence']
        );
        // IC-014 shape: counts only. The truncated hashes go as well
        // as the plaintext; nothing derived from a username is sent.
        self::assertSame(['count' => 1], $findings[2]['evidence']);
        self::assertStringNotContainsString(
            '0123456789abcdef',
            json_encode($client->invocations[0]['payload'], JSON_THROW_ON_ERROR)
        );

        $serialised = json_encode($client->invocations[0]['payload'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('alice.admin', $serialised);
        self::assertStringNotContainsString('bob.backoffice', $serialised);
        self::assertStringNotContainsString('"username"', $serialised);
        self::assertStringNotContainsString('"usernames"', $serialised);
    }

    public function testRunTakesNoUsernameOptIn(): void
    {
        // Owner decision 2026-12-06: no opt-in. Pin the signature so a
        // second parameter cannot come back unnoticed.
        $run = new \ReflectionMethod(UploadRunner::class, 'run');
        self::assertSame(1, $run->getNumberOfParameters());

        $build = new \ReflectionMethod(UploadPayloadBuilder::class, 'build');
        self::assertSame(1, $build->getNumberOfParameters());
    }

    /**
     * Findings shaped like the four admin checks emit them under
     * `--include-usernames`.
     *
     * @return list<array{id:string,title:string,severity:string,evidence:mixed,remediation_url:string}>
     */
    private function findingsWithUsernames(): array
    {
        return [
            [
                'id' => 'IC-011',
                'title' => '2 active admin user(s) have not logged in for over 90 days',
                'severity' => Severity::MEDIUM,
                'evidence' => [
                    'stale_count' => 2,
                    'total_active' => 5,
                    'threshold_days' => 90,
                    'usernames' => ['alice.admin', 'bob.backoffice'],
                ],
                'remediation_url' => 'https://ironcart.dev/docs/checks/IC-011',
            ],
            [
                'id' => 'IC-012',
                'title' => '2FA not configured for 2 of 5 active admin user(s)',
                'severity' => Severity::CRITICAL,
                'evidence' => [
                    'total_active' => 5,
                    'unenrolled_privileged' => [
                        ['user_id' => 3, 'username' => 'alice.admin'],
                        ['user_id' => 7, 'username' => 'bob.backoffice'],
                    ],
                ],
                'remediation_url' => 'https://ironcart.dev/docs/checks/IC-012',
            ],
            [
                'id' => 'IC-014.new-admin',
                'title' => '1 new admin user(s) in the last 24h',
                'severity' => Severity::HIGH,
                'evidence' => [
                    'count' => 1,
                    'username_hashes' => ['0123456789abcdef'],
                    'usernames' => ['alice.admin'],
                ],
                'remediation_url' => 'https://ironcart.dev/docs/checks/IC-014',
            ],
        ];
    }

    public function testQuotaExceededExitsWithDedicatedCodeAndIncludesUpgradeUrl(): void
    {
        // v4 / IronCartWeb#1004 — the free-tier gate returns HTTP 402 with
        // `{ "error": "quota_exceeded", "upgrade_url": "..." }`. The
        // upload runner must surface the upgrade_url verbatim on stderr
        // and use the dedicated EXIT_QUOTA_EXCEEDED code so the cron
        // shell ({@see \IronCart\Scan\Cron\UploadScan}) can distinguish
        // it from generic 4xx misconfiguration.
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(
                402,
                null,
                UploadClientResult::CATEGORY_QUOTA_EXCEEDED,
                'https://ironcart.dev/pricing?from=cron-402'
            ),
        ];
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_QUOTA_EXCEEDED, $outcome->exitCode);
        self::assertStringContainsString('upgrade required', $outcome->stderr);
        self::assertStringContainsString('need a Recon subscription', $outcome->stderr);
        self::assertStringContainsString(
            'https://ironcart.dev/pricing?from=cron-402',
            $outcome->stderr
        );
        self::assertSame('https://ironcart.dev/pricing?from=cron-402', $outcome->upgradeUrl);
    }

    public function testQuotaExceededWithoutUpgradeUrlFallsBackToCanonicalPricingPage(): void
    {
        // Defense in depth — the server contract requires upgrade_url,
        // but if a misconfigured / older free-tier gate omits it, the
        // runner must still ship a usable URL to the operator instead of
        // a bare "upgrade required" string.
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(402, null, UploadClientResult::CATEGORY_QUOTA_EXCEEDED, null),
        ];
        $runner = $this->makeRunner(enabled: true, token: 'tok', client: $client);

        $outcome = $runner->run([]);

        self::assertSame(UploadRunnerOutcome::EXIT_QUOTA_EXCEEDED, $outcome->exitCode);
        self::assertStringContainsString('https://ironcart.dev/pricing', $outcome->stderr);
    }

    /**
     * Build a {@see UploadRunner} wired around fakes/mocks. Test
     * convenience — the production wiring lives in `etc/di.xml`.
     */
    private function makeRunner(
        bool $enabled,
        string $token,
        UploadClient $client,
        string $endpoint = 'https://ironcart.dev/api/scan/ingest',
        string $allowedHost = 'ironcart.dev',
        ?string $composerLock = null,
        string $baseUrl = 'https://shop.example.com/'
    ): UploadRunner {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturnMap([
            [UploadConfig::PATH_ENABLED, 'default', null, $enabled],
        ]);
        $scope->method('getValue')->willReturnCallback(function (string $path) use ($token, $endpoint, $allowedHost, $baseUrl) {
            return match ($path) {
                UploadConfig::PATH_TOKEN => $token === '' ? null : 'enc:' . $token,
                UploadConfig::PATH_ENDPOINT => $endpoint,
                UploadConfig::PATH_ALLOWED_HOST => $allowedHost,
                'web/secure/base_url' => $baseUrl,
                'web/unsecure/base_url' => $baseUrl,
                default => null,
            };
        });

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(static function (string $enc): string {
            // Test convention: encrypted token is `enc:<plain>`.
            return str_starts_with($enc, 'enc:') ? substr($enc, 4) : $enc;
        });

        $config = new UploadConfig($scope, $encryptor);

        $productMetadata = $this->createMock(ProductMetadataInterface::class);
        $productMetadata->method('getVersion')->willReturn('2.4.7-p3');
        $productMetadata->method('getEdition')->willReturn('Community');

        if ($composerLock === null) {
            $composerLock = $this->writeJson([
                'packages' => [
                    ['name' => 'magento/product-community-edition', 'version' => '2.4.7-p3'],
                ],
            ]);
        }
        $lockReader = new ComposerLockReader($composerLock);

        $payloadBuilder = new UploadPayloadBuilder(
            $productMetadata,
            $lockReader,
            $scope,
            $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-module-version']),
            $this->createMock(StorefrontStore::class)
        );

        return new UploadRunner(
            $config,
            $payloadBuilder,
            $client,
            $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-module-version'])
        );
    }

    /**
     * Persist a temp JSON file and remember it for tearDown cleanup.
     *
     * @param array<string,mixed> $data
     */
    private function writeJson(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'iron-upload-');
        if ($path === false) {
            self::fail('Failed to allocate temp file');
        }
        file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
        $this->tempFiles[] = $path;
        return $path;
    }
}

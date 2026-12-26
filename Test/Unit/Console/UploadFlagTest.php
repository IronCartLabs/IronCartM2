<?php

/**
 * IronCart_Scan — `bin/magento ironcart:scan --upload` CLI integration tests.
 *
 * Drives the ScanCommand end-to-end through Symfony's CommandTester to
 * verify the upload flag exposes the right exit codes and stdout/stderr
 * shape. The internal {@see UploadRunner} policy is covered exhaustively
 * by {@see \IronCart\Scan\Test\Unit\Check\Upload\UploadRunnerTest}; this
 * file focuses on the CLI shell — Symfony option wiring, command exit
 * codes, output channels.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Console;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\CheckRegistry;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Check\Upload\UploadClient;
use IronCart\Scan\Check\Upload\UploadClientResult;
use IronCart\Scan\Check\Upload\UploadConfig;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Check\Upload\UploadRunner;
use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Console\Command\ScanCommand;
use IronCart\Scan\Model\ModuleVersion;
use IronCart\Scan\Model\ScanEngineRunner;
use IronCart\Scan\Report\ReportBuilder;
use IronCart\Scan\Report\ReportRenderer;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Upload\FakeUploadClient;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \IronCart\Scan\Console\Command\ScanCommand
 */
class UploadFlagTest extends TestCase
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

    public function testUploadFlagOmittedExitsZeroAndNeverInvokesClient(): void
    {
        $client = new FakeUploadClient();
        $tester = $this->makeTester($client, enabled: true, token: 'tok');

        $exit = $tester->execute([]);

        self::assertSame(ScanCommand::EXIT_OK, $exit);
        self::assertSame([], $client->invocations, '--upload omitted MUST never open a socket');
    }

    public function testUploadDisabledExitsZeroAndSkipsCleanly(): void
    {
        $client = new FakeUploadClient();
        $tester = $this->makeTester($client, enabled: false, token: '');

        $exit = $tester->execute(['--upload' => true]);

        self::assertSame(ScanCommand::EXIT_OK, $exit);
        self::assertSame([], $client->invocations);
        self::assertStringContainsString('Upload disabled', $tester->getDisplay());
    }

    public function testUploadEnabledNoTokenExitsNonZero(): void
    {
        $client = new FakeUploadClient();
        $tester = $this->makeTester($client, enabled: true, token: '');

        $exit = $tester->execute(['--upload' => true]);

        self::assertNotSame(ScanCommand::EXIT_OK, $exit);
        self::assertSame([], $client->invocations);
    }

    public function testUploadHappyPathPrintsViewUrl(): void
    {
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(200, 'https://ironcart.dev/scan/abc', UploadClientResult::CATEGORY_OK),
        ];
        $tester = $this->makeTester($client, enabled: true, token: 'real-tok');

        $exit = $tester->execute(['--upload' => true]);

        self::assertSame(ScanCommand::EXIT_OK, $exit);
        self::assertCount(1, $client->invocations);
        self::assertStringEndsWith(
            "Scan uploaded: https://ironcart.dev/scan/abc\n",
            $tester->getDisplay(true),
            'Nothing may follow the report link after a successful upload'
        );
    }

    public function testUpload401DoesNotLeakResponseBody(): void
    {
        $client = new FakeUploadClient();
        $client->queuedResponses = [
            new UploadClientResult(401, null, UploadClientResult::CATEGORY_AUTH),
        ];
        $tester = $this->makeTester($client, enabled: true, token: 'bad-tok');

        $exit = $tester->execute(['--upload' => true]);

        self::assertNotSame(ScanCommand::EXIT_OK, $exit);
        $display = $tester->getDisplay();
        // Stable category label appears; raw response body / JSON does not.
        self::assertStringNotContainsString('{"error"', $display);
    }

    public function testIncludeUsernamesAloneDoesNotUploadUsernames(): void
    {
        // #243 — the two flags together used to send plaintext admin
        // usernames to ironcart.dev as a side effect. The local report
        // still carries them; the upload never does.
        $client = new FakeUploadClient();
        $tester = $this->makeTester($client, enabled: true, token: 'tok', withUsernameCheck: true);

        $exit = $tester->execute(['--upload' => true, '--include-usernames' => true]);

        self::assertSame(ScanCommand::EXIT_OK, $exit);
        self::assertCount(1, $client->invocations);
        $payload = $client->invocations[0]['payload'];
        self::assertSame(['stale_count' => 1], $payload['findings'][0]['evidence']);
        self::assertStringNotContainsString('alice.admin', json_encode($payload, JSON_THROW_ON_ERROR));

        $display = $tester->getDisplay();
        self::assertStringContainsString('alice.admin', $display, 'The local report keeps the usernames');
        self::assertStringContainsString('left out of the upload', $display);
    }

    public function testThereIsNoOptionThatUploadsUsernames(): void
    {
        // Owner decision 2026-12-06: the module never uploads admin
        // usernames and offers no opt-in. Every option of the command is
        // tried together with `--include-usernames --upload`; none of
        // them may put a username in the payload.
        $inputs = $this->optionInputs();
        self::assertNotEmpty($inputs);
        self::assertArrayNotHasKey('--upload-usernames', $inputs);

        foreach ($inputs as $name => $value) {
            $client = new FakeUploadClient();
            $tester = $this->makeTester($client, enabled: true, token: 'tok', withUsernameCheck: true);

            $tester->execute(['--upload' => true, '--include-usernames' => true, $name => $value]);

            self::assertCount(1, $client->invocations, sprintf('Expected one upload with option %s', $name));
            self::assertStringNotContainsString(
                'alice.admin',
                json_encode($client->invocations[0]['payload'], JSON_THROW_ON_ERROR),
                sprintf('Option %s let an admin username into the upload payload', $name)
            );
        }
    }

    public function testUploadUsernamesOptionDoesNotExist(): void
    {
        $tester = $this->makeTester(new FakeUploadClient(), enabled: true, token: 'tok');

        $this->expectException(\Symfony\Component\Console\Exception\InvalidOptionException::class);
        $tester->execute(['--upload' => true, '--upload-usernames' => true]);
    }

    /**
     * One input per option the command defines, read from the command
     * itself so a new option is covered without editing this test.
     *
     * @return array<string,mixed>
     */
    private function optionInputs(): array
    {
        $command = new ScanCommand(
            new ScanEngineRunner(
                new CheckRegistry([]),
                new ReportBuilder(),
                $this->createMock(ProductMetadataInterface::class)
            ),
            new ReportRenderer(),
            new ScanSession(),
            $this->createMock(UploadRunner::class)
        );

        $inputs = [];
        foreach ($command->getDefinition()->getOptions() as $option) {
            if (in_array($option->getName(), ['upload', 'include-usernames', 'output'], true)) {
                continue;
            }
            $value = $option->acceptValue() ? 'x' : true;
            if ($option->getName() === 'format') {
                $value = 'json';
            }
            $inputs['--' . $option->getName()] = $value;
        }

        return $inputs;
    }

    /**
     * Build a CommandTester around the ScanCommand with fakes wired
     * for ScanSession + ProductMetadata + ScopeConfig + Encryptor.
     *
     * With `$withUsernameCheck` the registry holds one check that behaves
     * like the admin pack: it adds `usernames` to its evidence only when
     * the session's include-usernames flag is set.
     */
    private function makeTester(
        FakeUploadClient $client,
        bool $enabled,
        string $token,
        bool $withUsernameCheck = false
    ): CommandTester {
        $productMetadata = $this->createMock(ProductMetadataInterface::class);
        $productMetadata->method('getVersion')->willReturn('2.4.7-p3');
        $productMetadata->method('getEdition')->willReturn('Community');

        $reportBuilder = new ReportBuilder();
        $reportRenderer = new ReportRenderer();

        // Empty registry — the CLI doesn't care about findings for these
        // tests, only that the --upload flag drives the runner.
        $session = new ScanSession();
        $usernameCheck = new class implements CheckInterface {
            public ?ScanSession $session = null;

            public function run(): array
            {
                $evidence = ['stale_count' => 1];
                if ($this->session !== null && $this->session->includeUsernames()) {
                    $evidence['usernames'] = ['alice.admin'];
                }

                return [[
                    'id' => 'IC-011',
                    'title' => '1 active admin user(s) have not logged in for over 90 days',
                    'severity' => Severity::MEDIUM,
                    'evidence' => $evidence,
                    'remediation_url' => 'https://ironcart.dev/docs/checks/IC-011',
                ]];
            }
        };
        $usernameCheck->session = $session;
        $registry = new CheckRegistry($withUsernameCheck ? ['IC-011' => $usernameCheck] : []);

        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('isSetFlag')->willReturnMap([
            [UploadConfig::PATH_ENABLED, 'default', null, $enabled],
        ]);
        $scope->method('getValue')->willReturnCallback(static function (string $path) use ($token) {
            return match ($path) {
                UploadConfig::PATH_TOKEN => $token === '' ? null : 'enc:' . $token,
                UploadConfig::PATH_ENDPOINT => 'https://ironcart.dev/api/scan/ingest',
                UploadConfig::PATH_ALLOWED_HOST => 'ironcart.dev',
                'web/secure/base_url' => 'https://shop.example.com/',
                'web/unsecure/base_url' => 'http://shop.example.com/',
                default => null,
            };
        });

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willReturnCallback(static function (string $enc): string {
            return str_starts_with($enc, 'enc:') ? substr($enc, 4) : $enc;
        });

        $config = new UploadConfig($scope, $encryptor);

        $lockPath = tempnam(sys_get_temp_dir(), 'iron-cli-');
        if ($lockPath === false) {
            self::fail('Failed to allocate temp file');
        }
        file_put_contents($lockPath, json_encode([
            'packages' => [['name' => 'magento/product-community-edition', 'version' => '2.4.7-p3']],
        ], JSON_THROW_ON_ERROR));
        $this->tempFiles[] = $lockPath;

        $payloadBuilder = new UploadPayloadBuilder(
            $productMetadata,
            new ComposerLockReader($lockPath),
            $scope,
            $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-cli-module-version']),
            $this->createMock(StorefrontStore::class)
        );

        $runner = new UploadRunner($config, $payloadBuilder, $client, $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-cli-module-version']));

        $command = new ScanCommand(
            new ScanEngineRunner($registry, $reportBuilder, $productMetadata),
            $reportRenderer,
            $session,
            $runner
        );

        return new CommandTester($command);
    }
}

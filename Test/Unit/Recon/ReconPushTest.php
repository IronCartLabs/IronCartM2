<?php

/**
 * IronCart_Scan — Recon push tests, through the command and the cron job.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Console\Command\ReconPushCommand;
use IronCart\Scan\Cron\ReconPush;
use IronCart\Scan\Recon\ConnectionConfig;
use IronCart\Scan\Recon\EventBuilder;
use IronCart\Scan\Recon\EventResult;
use IronCart\Scan\Recon\Pusher;
use IronCart\Scan\Recon\PushException;
use IronCart\Scan\Test\Unit\Cron\RecordingLogger;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @covers \IronCart\Scan\Recon\Pusher
 * @covers \IronCart\Scan\Console\Command\ReconPushCommand
 * @covers \IronCart\Scan\Cron\ReconPush
 */
class ReconPushTest extends ReconTestCase
{
    public function testWithoutAKeyNothingIsCollectedOrSent(): void
    {
        $builder = $this->createMock(EventBuilder::class);
        $builder->expects(self::never())->method('build');
        $client = new ScriptedEventClient();
        $pusher = $this->pusher($client, $builder, '');
        $logger = new RecordingLogger();

        (new ReconPush($pusher, $logger))->execute();
        self::assertSame([], $logger->lines);

        foreach ([[], ['--dry-run' => true]] as $input) {
            $tester = new CommandTester(new ReconPushCommand($pusher));
            self::assertSame(ReconPushCommand::EXIT_NOT_CONFIGURED, $tester->execute($input));
            self::assertStringContainsString('No Recon connection key is configured', $tester->getDisplay());
        }

        self::assertSame([], $client->requests);
    }

    public function testAMalformedKeyIsReportedBeforeAnythingIsCollected(): void
    {
        $builder = $this->createMock(EventBuilder::class);
        $builder->expects(self::never())->method('build');
        $client = new ScriptedEventClient();
        $tester = new CommandTester(new ReconPushCommand($this->pusher($client, $builder, self::SECRET)));

        self::assertSame(ReconPushCommand::EXIT_FAILURE, $tester->execute([]));
        self::assertStringContainsString('connection key cannot be read', $tester->getDisplay());
        self::assertStringNotContainsString(self::SECRET, $tester->getDisplay());
        self::assertSame([], $client->requests);
    }

    public function testSendsTheInventoryThenTheHealthEvent(): void
    {
        $client = new ScriptedEventClient([EventResult::fromStatus(202), EventResult::fromStatus(202)]);
        $logger = new RecordingLogger();

        (new ReconPush($this->pusher($client), $logger))->execute();

        self::assertSame(
            ['magento_recon.modules.reported', 'magento_recon.health.reported'],
            array_map(
                static fn (array $request): string => json_decode($request['body'], true)['eventType'],
                $client->requests
            )
        );
        self::assertSame('https://ironcart.dev/api/magento-recon/events', $client->requests[0]['url']);
        self::assertSame('ironcart-magento-scan/9.8.7', $client->requests[0]['userAgent']);
        self::assertSame(['info'], array_column($logger->lines, 'level'));
    }

    public function testDryRunPrintsTheEventsAndSendsNothing(): void
    {
        $client = new ScriptedEventClient();
        $tester = new CommandTester(new ReconPushCommand($this->pusher($client)));

        self::assertSame(ReconPushCommand::EXIT_OK, $tester->execute(['--dry-run' => true]));
        self::assertSame([], $client->requests);

        $lines = explode("\n", trim(str_replace("\r\n", "\n", $tester->getDisplay())));
        self::assertCount(2, $lines);
        self::assertSame(
            ['magento_recon.modules.reported', 'magento_recon.health.reported'],
            array_map(
                static fn (string $line): string => json_decode($line, true, 16, JSON_THROW_ON_ERROR)['eventType'],
                $lines
            )
        );
        $this->assertNoSecret($tester->getDisplay());
    }

    /**
     * The formatter must not touch the JSON, or it is not the exact JSON.
     */
    public function testDryRunOutputIsRaw(): void
    {
        $body = '{"name":"<info>acme/a</info>"}';
        $builder = $this->createMock(EventBuilder::class);
        $builder->method('build')->willReturn(['type' => $body]);
        $tester = new CommandTester(new ReconPushCommand($this->pusher(new ScriptedEventClient(), $builder)));

        $tester->execute(['--dry-run' => true]);

        self::assertSame($body, trim($tester->getDisplay()));
    }

    /**
     * @dataProvider failures
     */
    public function testAFailureStopsThePushAndLeaksNothing(EventResult|\Throwable $answer, string $expected): void
    {
        // A retryable answer is given twice: the client tries again once.
        $answers = $answer instanceof EventResult && $answer->isRetryable() ? [$answer, $answer] : [$answer];

        $client = new ScriptedEventClient($answers);
        $tester = new CommandTester(new ReconPushCommand($this->pusher($client)));
        self::assertSame(ReconPushCommand::EXIT_FAILURE, $tester->execute([]));
        self::assertStringContainsString($expected, $tester->getDisplay());
        $this->assertNoSecret($tester->getDisplay(), $client);
        self::assertCount(count($answers), $client->requests, 'the health event must not follow a failure');

        $client = new ScriptedEventClient($answers);
        $logger = new RecordingLogger();
        try {
            (new ReconPush($this->pusher($client), $logger))->execute();
            self::fail('cron must see a failure as an exception');
        } catch (PushException $e) {
            // Magento stores the message in cron_schedule.messages.
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertNull($e->getPrevious());
            $this->assertNoSecret((string) $e, $client);
        }
        self::assertSame(['error'], array_column($logger->lines, 'level'));
        $this->assertNoSecret((string) json_encode($logger->lines), $client);
    }

    /**
     * @return array<string,array{EventResult|\Throwable,string}>
     */
    public static function failures(): array
    {
        return [
            '401' => [EventResult::fromStatus(401), 'did not accept the connection key'],
            '402' => [EventResult::fromStatus(402), 'no active Recon subscription'],
            '403' => [EventResult::fromStatus(403), 'paused or disabled'],
            '409' => [EventResult::fromStatus(409), 'not a base URL of this Magento install'],
            '422' => [EventResult::fromStatus(422), 'rejected the payload'],
            '429' => [EventResult::fromStatus(429, 17), 'retry after 17 seconds'],
            '503' => [EventResult::fromStatus(503), 'server error (HTTP 503)'],
            'timeout' => [new EventResult(EventResult::TIMEOUT), 'timed out'],
            'transport' => [new EventResult(EventResult::TRANSPORT), 'connection failed'],
            'exception' => [
                new RuntimeException('cannot use ' . self::CONNECTION_KEY),
                'unexpected RuntimeException at ReconPushTest.php',
            ],
        ];
    }

    public function testAnUnexpectedCollectorErrorKeepsItsMessageToItself(): void
    {
        $builder = $this->createMock(EventBuilder::class);
        $builder->method('build')->willThrowException(new RuntimeException('SQLSTATE at db.internal'));
        $client = new ScriptedEventClient();

        try {
            $this->pusher($client, $builder)->push();
            self::fail('expected a PushException');
        } catch (PushException $e) {
            self::assertStringNotContainsString('db.internal', (string) $e);
        }
        self::assertSame([], $client->requests);
    }

    private function pusher(
        ScriptedEventClient $client,
        ?EventBuilder $builder = null,
        string $key = self::CONNECTION_KEY
    ): Pusher {
        $config = $key === ''
            ? []
            : ['default' => [ConnectionConfig::PATH_CONNECTION_KEY => $this->encrypted($key)]];

        return new Pusher(
            new ConnectionConfig($this->scopeConfig($config), $this->encryptor()),
            $builder ?? $this->eventBuilder(),
            $client,
            $this->moduleVersion()
        );
    }

    /**
     * Neither the key, nor the start of the secret as a stack trace would
     * print it, nor a signature.
     */
    private function assertNoSecret(string $text, ?ScriptedEventClient $client = null): void
    {
        self::assertStringNotContainsString(substr(self::SECRET, 0, 10), $text);
        self::assertStringNotContainsString('sha256=', $text);
        foreach ($client?->requests ?? [] as $request) {
            self::assertStringNotContainsString(substr($request['signature'], -64), $text);
        }
    }
}

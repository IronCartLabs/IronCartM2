<?php

/**
 * IronCart_Scan — module-owned drain unit tests.
 *
 * Covers the invariants documented on IronCartLabs/IronCartM2#140:
 *
 *   - `ConsumerFactory::get()` is called with the `ironcartScanRunConsumer`
 *     handle so a typo on the consumer name can never silently make
 *     the cron a no-op.
 *   - When nothing is queued, the handler does one lookup and never
 *     builds the consumer (#249).
 *   - When the named lock is held (another process is running a scan),
 *     the handler logs a skip line and exits without touching the
 *     consumer factory.
 *   - The handler never takes the lock itself: the consumer's own
 *     handler does, and most Magento lock providers are not re-entrant
 *     (#249).
 *   - When the consumer's process() throws, the handler catches and
 *     logs the exception — it must NEVER re-throw, because a poison
 *     message must not freeze the whole `ironcart_scan` cron group.
 *
 * That the drain really returns on an empty queue depends on Magento's
 * consumer, so tests/sandbox/queue-drain-integration.sh proves it on a
 * real install.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Cron;

use IronCart\Scan\Cron\DrainScanConsumer;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\MessageQueue\ConsumerFactory;
use Magento\Framework\MessageQueue\ConsumerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @covers \IronCart\Scan\Cron\DrainScanConsumer
 */
class DrainScanConsumerTest extends TestCase
{
    public function testHappyPathCallsConsumerFactoryWithExpectedHandle(): void
    {
        $consumer = $this->createMock(ConsumerInterface::class);
        $consumer->expects(self::once())
            ->method('process')
            ->with(DrainScanConsumer::MAX_MESSAGES);

        $factory = $this->createMock(ConsumerFactory::class);
        $factory->expects(self::once())
            ->method('get')
            ->with(DrainScanConsumer::CONSUMER_NAME, DrainScanConsumer::MAX_MESSAGES)
            ->willReturn($consumer);

        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects(self::once())
            ->method('isLocked')
            ->with(DrainScanConsumer::LOCK_NAME)
            ->willReturn(false);
        // #249 — ScanRunConsumer takes this lock while process() runs.
        // With the file, cache or zookeeper lock provider a second lock()
        // in the same process fails, so taking it here would make the
        // handler put every message back on the queue.
        $lockManager->expects(self::never())->method('lock');
        $lockManager->expects(self::never())->method('unlock');

        $logger = new RecordingLogger();

        $cron = new DrainScanConsumer($this->runTable('7'), $factory, $lockManager, $logger);
        $cron->execute();

        // The happy path is intentionally quiet — no skip log, no
        // exception log, no overrun warning (process() returned
        // instantly in the mock).
        self::assertSame([], $logger->lines, 'Happy path must not log anything: ' . print_r($logger->lines, true));
    }

    public function testNothingQueuedDoesNotBuildTheConsumer(): void
    {
        $factory = $this->createMock(ConsumerFactory::class);
        $factory->expects(self::never())->method('get');

        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects(self::never())->method(self::anything());

        $logger = new RecordingLogger();

        $cron = new DrainScanConsumer($this->runTable(false), $factory, $lockManager, $logger);
        $cron->execute();

        self::assertSame([], $logger->lines, 'An idle tick runs every minute and must not log');
    }

    public function testFailingLookupIsLoggedAndNotRethrown(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new RuntimeException('db down'));

        $factory = $this->createMock(ConsumerFactory::class);
        $factory->expects(self::never())->method('get');

        $logger = new RecordingLogger();

        $cron = new DrainScanConsumer(
            $resource,
            $factory,
            $this->createMock(LockManagerInterface::class),
            $logger
        );
        $cron->execute();

        self::assertCount(1, $logger->lines);
        self::assertSame('error', $logger->lines[0]['level']);
    }

    public function testLockHeldPathSkipsConsumerFactoryAndLogsOnce(): void
    {
        $factory = $this->createMock(ConsumerFactory::class);
        // The lock-held path must not construct the consumer: it would
        // only take a message and put it back.
        $factory->expects(self::never())->method('get');

        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->expects(self::once())
            ->method('isLocked')
            ->with(DrainScanConsumer::LOCK_NAME)
            ->willReturn(true);
        // Releasing someone else's lock would defeat the whole point.
        $lockManager->expects(self::never())->method('unlock');

        $logger = new RecordingLogger();

        $cron = new DrainScanConsumer($this->runTable('7'), $factory, $lockManager, $logger);
        $cron->execute();

        self::assertCount(1, $logger->lines, 'Lock-held path must log exactly one line');
        self::assertSame('info', $logger->lines[0]['level']);
        self::assertStringContainsString('skipped', $logger->lines[0]['message']);
        self::assertSame(
            DrainScanConsumer::LOCK_NAME,
            $logger->lines[0]['context']['lock_name'] ?? null
        );
        self::assertSame(
            DrainScanConsumer::CONSUMER_NAME,
            $logger->lines[0]['context']['consumer'] ?? null
        );
    }

    public function testConsumerProcessExceptionIsCaughtAndLogged(): void
    {
        $consumer = $this->createMock(ConsumerInterface::class);
        $consumer->method('process')->willThrowException(new RuntimeException('boom'));

        $factory = $this->createMock(ConsumerFactory::class);
        $factory->method('get')->willReturn($consumer);

        $lockManager = $this->createMock(LockManagerInterface::class);
        $lockManager->method('isLocked')->willReturn(false);

        $logger = new RecordingLogger();

        $cron = new DrainScanConsumer($this->runTable('7'), $factory, $lockManager, $logger);

        // Must NOT re-throw — Magento would otherwise mark the
        // schedule row as `error` and the operator would have a noisy
        // failure every minute.
        $cron->execute();

        $errorLines = array_filter(
            $logger->lines,
            static fn(array $l): bool => $l['level'] === 'error'
        );
        self::assertCount(1, $errorLines, 'Exception path must log exactly one error line');
        $line = array_values($errorLines)[0];
        self::assertStringContainsString('failed', $line['message']);
        self::assertInstanceOf(RuntimeException::class, $line['context']['exception'] ?? null);
        self::assertSame(
            DrainScanConsumer::CONSUMER_NAME,
            $line['context']['consumer'] ?? null
        );
    }

    public function testConstantsMatchPublishedQueueConsumerName(): void
    {
        // Belt-and-braces. The consumer name lives in three places
        // (etc/queue_consumer.xml, this handler, the README) and the
        // string MUST match `etc/queue_consumer.xml` exactly or the
        // ConsumerFactory throws and the cron logs an error forever.
        self::assertSame('ironcartScanRunConsumer', DrainScanConsumer::CONSUMER_NAME);
        self::assertSame('ironcart_scan_consumer_drain', DrainScanConsumer::LOCK_NAME);
        self::assertLessThan(60, DrainScanConsumer::MAX_RUNTIME_SECONDS, 'The slow-tick warning must fire before the next tick is due');
        self::assertGreaterThan(0, DrainScanConsumer::MAX_MESSAGES);
    }

    public function testMaxMessagesIsOneSoEachTickHandlesAtMostOneScan(): void
    {
        // Regression guard for IronCartLabs/IronCartM2#160. Each
        // `ironcart.scan.run` message drives the full check registry
        // (5–30s wall-clock on a moderate Magento install) and holds
        // {@see DrainScanConsumer::LOCK_NAME} for the duration. If a
        // future refactor restores the burst behaviour (e.g. MAX_MESSAGES
        // = 100) the lock would be held for 500–3000s, every subsequent
        // cron tick in the minute cadence would no-op on the
        // lock-held path, and the 60-second freshness threshold in
        // ConsumerStalledPredicate would misfire while the queue drains.
        //
        // The right lever for operators with a persistent backlog is the
        // Option A supervisor (long-lived
        // `bin/magento queue:consumers:start ironcartScanRunConsumer`),
        // NOT cranking this constant up.
        self::assertSame(
            1,
            DrainScanConsumer::MAX_MESSAGES,
            'MAX_MESSAGES must stay 1 — see IronCartLabs/IronCartM2#160. ' .
            'If you need higher throughput, run the Option A supervisor instead of ' .
            'increasing this constant; the lock-hold expectations elsewhere in the ' .
            'module (ConsumerStalledPredicate freshness threshold, cron tick cadence) ' .
            'assume per-tick = per-scan.'
        );
    }

    /**
     * `ironcart_scan_run` lookup returning the given entity_id, or false
     * for "no queued run", as Magento's fetchOne() does.
     *
     * @param string|false $queuedRunId
     */
    private function runTable($queuedRunId): ResourceConnection
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->with('ironcart_scan_run', ['entity_id'])->willReturnSelf();
        $select->method('where')->with('status = ?', 'queued')->willReturnSelf();
        $select->method('limit')->with(1)->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->with($select)->willReturn($queuedRunId);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }
}

<?php

/**
 * IronCart_Scan — module-owned drain for the `ironcartScanRunConsumer`
 * queue consumer.
 *
 * Magento cron entry point declared in `etc/crontab.xml` as
 * `ironcart_scan_consumer_drain`. Runs every minute and drives the
 * `ironcartScanRunConsumer` consumer (declared in
 * `etc/queue_consumer.xml`) directly so a fresh
 * `composer require ironcartlabs/magento-scan` + `bin/magento setup:upgrade`
 * is enough for **Run Scan Now** clicks to flip from QUEUED to a terminal
 * state.
 *
 * Before this handler existed the README asked operators to choose
 * between a long-lived supervisor process or a `cron_consumers_runner`
 * edit in `app/etc/env.php`. Neither is required now — see
 * IronCartLabs/IronCartM2#140.
 *
 * Execution semantics (IronCartLabs/IronCartM2#249):
 *
 *   - Nothing queued: one indexed SELECT on `ironcart_scan_run` and out.
 *     The consumer, and with it the check registry, is not even built.
 *   - Something queued: at most {@see self::MAX_MESSAGES} message is
 *     processed. If the message is not there (another consumer took it,
 *     or it was lost), the consumer gives up after the `maxIdleTime` in
 *     `etc/queue_consumer.xml`, about one second. Without that limit
 *     Magento's consumer waits for a message forever by default
 *     (`Magento\Framework\MessageQueue\CallbackInvoker`).
 *   - The only long part of a tick is therefore the scan itself. It is
 *     not interrupted; {@see self::MAX_RUNTIME_SECONDS} only logs. If
 *     another process starts a scan in the moment between our lock check
 *     and our message, the handler first waits for that scan, up to
 *     {@see \IronCart\Scan\Model\ScanRunConsumer::LOCK_WAIT_SECONDS}.
 *   - Ticks do not overlap: Magento's cron runs one instance of a job at
 *     a time, and {@see \IronCart\Scan\Model\ScanRunConsumer::process()}
 *     takes {@see self::LOCK_NAME} around every scan, whichever process
 *     drives the consumer (this cron, a supervisor, or Magento core's
 *     `consumers_runner`). See IronCartLabs/IronCartM2#155.
 *   - This class only looks at that lock and skips the tick while a scan
 *     is running elsewhere. It must not hold it: Magento's `file`,
 *     `cache` and `zookeeper` lock providers are not re-entrant, so the
 *     handler would find the lock taken by its own process and put the
 *     message back on the queue, every tick.
 *   - All exceptions are caught and logged via the existing
 *     `ironcart_scan_cron` Monolog channel (wired in `etc/di.xml`).
 *     The handler never throws — a single bad message in the queue
 *     must not poison the cron schedule and stop future ticks.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Cron;

use IronCart\Scan\Model\Notification\ConsumerStalledPredicate;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\MessageQueue\ConsumerFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Magento cron handler that drains the `ironcartScanRunConsumer` queue
 * once per minute.
 *
 * Bound to {@see \IronCart\Scan\Cron\DrainScanConsumer::execute()} from
 * `etc/crontab.xml` under the `ironcart_scan` cron group.
 */
class DrainScanConsumer
{
    /**
     * Name of the consumer to drive, as declared in
     * `etc/queue_consumer.xml`.
     */
    public const CONSUMER_NAME = 'ironcartScanRunConsumer';

    /**
     * Hard cap on messages processed per tick. Pinned at **one** scan run
     * per cron tick because each `ironcart.scan.run` message drives the
     * full check registry (file-integrity walk over `app/code/**` and
     * `vendor/magento/**`, CSP probe, OSV proxy round-trip, etc.) and
     * costs 5–30 seconds on a moderate Magento install.
     *
     * The earlier value (100) was a copy-paste of Magento core's generic
     * `consumers_runner` default and was wrong for this workload — at
     * 5–30s per message it could hold {@see self::LOCK_NAME} for
     * 500–3000s, far past the cron group's minute cadence, and would
     * trip the 60-second freshness threshold in
     * {@see \IronCart\Scan\Model\Notification\ConsumerStalledPredicate}
     * while a backlog was draining. See IronCartLabs/IronCartM2#160.
     *
     * With MAX_MESSAGES=1 each cron tick handles exactly one scan, the
     * lock is released within a single scan's duration, and Magento's
     * standard one-tick-per-minute cadence becomes the throughput rate.
     * A backlog therefore drains at one scan/minute by design — operators
     * with a persistent backlog should run a dedicated long-lived
     * `bin/magento queue:consumers:start ironcartScanRunConsumer`
     * supervisor (the documented Option A path in the README).
     */
    public const MAX_MESSAGES = 1;

    /**
     * A tick that takes longer than this many seconds is logged as a
     * warning. It is not a limit: a running scan is never interrupted.
     * Magento's cron interval is one minute, so a longer tick makes the
     * next one skip.
     */
    public const MAX_RUNTIME_SECONDS = 55;

    /**
     * Named lock that {@see \IronCart\Scan\Model\ScanRunConsumer} holds
     * while a scan runs. Only checked here, never taken; see the file
     * docblock.
     */
    public const LOCK_NAME = 'ironcart_scan_consumer_drain';

    private const RUN_TABLE = 'ironcart_scan_run';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ConsumerFactory $consumerFactory,
        private readonly LockManagerInterface $lockManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Magento cron entry point. Bound from `etc/crontab.xml`.
     *
     * Returns `void` — and never re-throws — so a single bad message in
     * the queue cannot mark every subsequent minute's `cron_schedule`
     * row as `error` and starve other jobs in the `ironcart_scan`
     * group.
     */
    public function execute(): void
    {
        try {
            if (!$this->hasQueuedRun()) {
                return;
            }

            if ($this->lockManager->isLocked(self::LOCK_NAME)) {
                $this->logger->info(
                    'IronCart_Scan: cron consumer drain skipped — another process is running a scan.',
                    ['lock_name' => self::LOCK_NAME, 'consumer' => self::CONSUMER_NAME]
                );
                return;
            }

            $this->drain();
        } catch (Throwable $e) {
            // Catch-all: the consumer's own handler is responsible for
            // marking individual messages as failed. Anything that
            // escapes that far is infrastructure-level (DB unreachable,
            // DI wiring exploded, etc.) — log it once and let the next
            // tick try again.
            $this->logger->error(
                'IronCart_Scan: cron consumer drain failed',
                ['exception' => $e, 'consumer' => self::CONSUMER_NAME]
            );
        }
    }

    /**
     * Is any run waiting? {@see \IronCart\Scan\Model\ScanRunPublisher}
     * saves the row before it publishes the message, so a waiting message
     * for a new run always has a `queued` row. Reading the row works the
     * same whatever queue connection the store uses.
     */
    private function hasQueuedRun(): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName(self::RUN_TABLE), ['entity_id'])
            ->where('status = ?', ConsumerStalledPredicate::STATUS_QUEUED)
            ->limit(1);

        return $connection->fetchOne($select) !== false;
    }

    /**
     * Process at most {@see self::MAX_MESSAGES} message. `process()`
     * returns after that message, or after the consumer's `maxIdleTime`
     * if there is none.
     */
    private function drain(): void
    {
        $deadline = microtime(true) + self::MAX_RUNTIME_SECONDS;

        $consumer = $this->consumerFactory->get(self::CONSUMER_NAME, self::MAX_MESSAGES);
        $consumer->process(self::MAX_MESSAGES);

        // Informational: tells the operator that scans on this store
        // take longer than the cron interval.
        if (microtime(true) > $deadline) {
            $this->logger->warning(
                'IronCart_Scan: cron consumer drain exceeded wall-clock budget',
                [
                    'consumer' => self::CONSUMER_NAME,
                    'budget_seconds' => self::MAX_RUNTIME_SECONDS,
                    'max_messages' => self::MAX_MESSAGES,
                ]
            );
        }
    }
}

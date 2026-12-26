<?php

/**
 * IronCart_Scan — daily Recon push.
 *
 * Cron job `ironcart_scan_recon_push` in `etc/crontab.xml`. Does nothing
 * until a Recon connection key is configured.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Cron;

use IronCart\Scan\Recon\Pusher;
use IronCart\Scan\Recon\PushException;
use Psr\Log\LoggerInterface;

/**
 * Magento cron handler for the Recon sender.
 */
class ReconPush
{
    public function __construct(
        private readonly Pusher $pusher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @throws PushException When the push failed, so that Magento marks the
     *                       cron_schedule row as an error. Magento stores the
     *                       message; see {@see PushException}.
     */
    public function execute(): void
    {
        if (!$this->pusher->isConfigured()) {
            return;
        }

        try {
            $delivered = $this->pusher->push();
        } catch (PushException $e) {
            $this->logger->error('IronCart_Scan: Recon push failed. ' . $e->getMessage());
            throw $e;
        }

        $this->logger->info('IronCart_Scan: Recon push delivered.', $delivered);
    }
}

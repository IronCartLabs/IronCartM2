<?php

/**
 * IronCart_Scan — one Recon push.
 *
 * Shared by `bin/magento ironcart:recon:push` and the daily cron job.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

use IronCart\Scan\Model\ModuleVersion;
use Throwable;

/**
 * Builds the events and sends them in order, stopping at the first failure.
 */
class Pusher
{
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly EventBuilder $eventBuilder,
        private readonly EventClient $eventClient,
        private readonly ModuleVersion $moduleVersion
    ) {
    }

    /**
     * Callers must return without doing anything else when this is false.
     */
    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    /**
     * What {@see push()} would send. Opens no connection.
     *
     * @return array<string,string> Event type => JSON body.
     *
     * @throws PushException
     */
    public function preview(): array
    {
        $this->connectionKey();

        return $this->events();
    }

    /**
     * Send every event.
     *
     * @return array<string,string> Event type => fixed result text.
     *
     * @throws PushException When an event was not delivered.
     */
    public function push(): array
    {
        $key = $this->connectionKey();

        $delivered = [];
        foreach ($this->events() as $type => $body) {
            $result = $this->send($key, $body);
            if (!$result->isDelivered()) {
                throw new PushException(sprintf('Recon did not take %s: %s.', $type, $result->message()));
            }
            $delivered[$type] = $result->message();
        }

        return $delivered;
    }

    private function connectionKey(): ConnectionKey
    {
        $key = $this->config->connectionKey();
        if ($key === null) {
            throw new PushException(
                'The Recon connection key cannot be read. Copy it again from ironcart.dev; it starts with "icr1.". '
                . 'Nothing was sent.'
            );
        }

        return $key;
    }

    /**
     * @return array<string,string>
     */
    private function events(): array
    {
        try {
            return $this->eventBuilder->build();
        } catch (PushException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw self::unexpected($e);
        }
    }

    private function send(ConnectionKey $key, string $body): EventResult
    {
        try {
            return $this->eventClient->send(
                $key,
                $body,
                $this->config->endpoint(),
                $this->config->allowedHost(),
                'ironcart-magento-scan/' . $this->moduleVersion->get()
            );
        } catch (Throwable $e) {
            throw self::unexpected($e);
        }
    }

    /**
     * Report where an unforeseen error came from without its message, which
     * this module did not write and cannot vouch for.
     */
    private static function unexpected(Throwable $e): PushException
    {
        return new PushException(sprintf(
            'The Recon push stopped on an unexpected %s at %s:%d.',
            get_debug_type($e),
            basename($e->getFile()),
            $e->getLine()
        ));
    }
}

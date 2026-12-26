<?php

/**
 * IronCart_Scan — a Recon push that did not complete.
 *
 * The message is fixed text written in this module and is safe to log, print
 * and store in `cron_schedule.messages`. Never put a key, a signature, a
 * response body or another exception's message in it, and never chain a
 * previous exception: loggers print the whole chain.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

use RuntimeException;

/**
 * Thrown by {@see Pusher} with a message that is safe to show.
 */
class PushException extends RuntimeException
{
}

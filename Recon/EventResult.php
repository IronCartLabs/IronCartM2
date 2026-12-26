<?php

/**
 * IronCart_Scan — outcome of posting one Recon event.
 *
 * Carries a category and, where useful, the HTTP status and Retry-After
 * seconds. It has no field for the response body, so nothing the server
 * writes can reach a log or a terminal through it.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

/**
 * Categorised result of one event.
 */
final class EventResult
{
    public const ACCEPTED = 'accepted';
    public const DUPLICATE = 'duplicate';
    public const BAD_KEY = 'bad_key';
    public const SUBSCRIPTION_INACTIVE = 'subscription_inactive';
    public const STORE_INACTIVE = 'store_inactive';
    public const STORE_URL_MISMATCH = 'store_url_mismatch';
    public const REJECTED = 'rejected';
    public const RATE_LIMITED = 'rate_limited';
    public const SERVER_ERROR = 'server_error';
    public const TIMEOUT = 'timeout';
    public const TRANSPORT = 'transport';
    public const ENDPOINT_REFUSED = 'endpoint_refused';
    public const UNEXPECTED = 'unexpected';

    public function __construct(
        public readonly string $category,
        public readonly ?int $httpCode = null,
        public readonly ?int $retryAfter = null
    ) {
    }

    /**
     * Categorise a response by its status code alone.
     *
     * 409 has two meanings on the server: the store URL does not match, or
     * the nonce was seen before. Every request carries a fresh random
     * nonce, so here it means the URL.
     */
    public static function fromStatus(int $httpCode, ?int $retryAfter = null): self
    {
        $category = match (true) {
            $httpCode === 202 => self::ACCEPTED,
            $httpCode === 200 => self::DUPLICATE,
            $httpCode === 401 => self::BAD_KEY,
            $httpCode === 402 => self::SUBSCRIPTION_INACTIVE,
            $httpCode === 403 => self::STORE_INACTIVE,
            $httpCode === 409 => self::STORE_URL_MISMATCH,
            in_array($httpCode, [400, 413, 422], true) => self::REJECTED,
            $httpCode === 429 => self::RATE_LIMITED,
            $httpCode >= 500 && $httpCode < 600 => self::SERVER_ERROR,
            default => self::UNEXPECTED,
        };

        return new self($category, $httpCode, $category === self::RATE_LIMITED ? $retryAfter : null);
    }

    public function isDelivered(): bool
    {
        return $this->category === self::ACCEPTED || $this->category === self::DUPLICATE;
    }

    /**
     * Only a 5xx or a timeout is worth a second attempt.
     */
    public function isRetryable(): bool
    {
        return $this->category === self::SERVER_ERROR || $this->category === self::TIMEOUT;
    }

    /**
     * Fixed text for the operator.
     */
    public function message(): string
    {
        return match ($this->category) {
            self::ACCEPTED => 'accepted',
            self::DUPLICATE => 'already received',
            self::BAD_KEY => 'ironcart.dev did not accept the connection key (HTTP 401). It may have been rotated '
                . 'or revoked, or this server\'s clock may be more than five minutes off',
            self::SUBSCRIPTION_INACTIVE => 'no active Recon subscription for this store (HTTP 402)',
            self::STORE_INACTIVE => 'this store is paused or disabled in Recon (HTTP 403)',
            self::STORE_URL_MISMATCH => 'the store URL registered in Recon is not a base URL of this Magento '
                . 'install (HTTP 409)',
            self::REJECTED => sprintf('ironcart.dev rejected the payload (HTTP %d)', (int) $this->httpCode),
            self::RATE_LIMITED => $this->retryAfter !== null
                ? sprintf('too many requests (HTTP 429), retry after %d seconds', $this->retryAfter)
                : 'too many requests (HTTP 429)',
            self::SERVER_ERROR => sprintf('ironcart.dev had a server error (HTTP %d)', (int) $this->httpCode),
            self::TIMEOUT => 'the request timed out',
            self::TRANSPORT => 'the connection failed',
            self::ENDPOINT_REFUSED => 'the configured endpoint is not an https:// URL on the allowed host, '
                . 'so no connection was opened',
            default => sprintf('unexpected response (HTTP %d)', (int) $this->httpCode),
        };
    }
}

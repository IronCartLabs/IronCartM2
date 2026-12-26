<?php

/**
 * IronCart_Scan — Recon connection key.
 *
 * The key a merchant copies from ironcart.dev has the form
 * `icr1.<store uuid>.<secret>`. This class splits it. The secret is the
 * HMAC key as it stands: it looks like base64url, but the server signs with
 * the text itself, so it must not be decoded.
 *
 * Pass this object around, never the secret as a string. A string argument
 * shows up (first 15 characters) in a PHP stack trace; an object does not.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

/**
 * A parsed connection key: the store it belongs to and its signing secret.
 */
final class ConnectionKey
{
    /**
     * The UUID part is the check the server applies to the signature header
     * (`STORE_ID_PATTERN` in IronCartWeb `lib/magento-recon/module-ingest.ts`).
     */
    private const PATTERN = '/^icr1\.'
        . '((?i)[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}(?-i))'
        . '\.([A-Za-z0-9_-]{20,128})$/D';

    public function __construct(
        public readonly string $storeId,
        private readonly string $secret
    ) {
    }

    /**
     * Parse the pasted text, or return null when it is not a connection key.
     */
    public static function parse(string $text): ?self
    {
        if (preg_match(self::PATTERN, trim($text), $parts) !== 1) {
            return null;
        }

        return new self($parts[1], $parts[2]);
    }

    /**
     * The HMAC-SHA256 key. Only {@see EventSigner} should call this.
     */
    public function secret(): string
    {
        return $this->secret;
    }

    /**
     * Keep the secret out of var_dump() and print_r().
     *
     * @return array<string,string>
     */
    public function __debugInfo(): array
    {
        return ['storeId' => $this->storeId, 'secret' => '(hidden)'];
    }
}

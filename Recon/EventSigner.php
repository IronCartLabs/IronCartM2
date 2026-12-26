<?php

/**
 * IronCart_Scan — Recon event signature.
 *
 * Counterpart of `signModuleIngestPayload()` in IronCartWeb
 * `lib/magento-recon/module-ingest.ts`. EventSignerTest pins a vector
 * computed with the server's algorithm.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

/**
 * Builds the value of the `X-Ironcart-Module-Signature` header.
 */
class EventSigner
{
    public const HEADER = 'X-Ironcart-Module-Signature';

    /**
     * @param string $body The exact bytes that will be posted.
     */
    public function sign(ConnectionKey $key, string $body, int $timestamp, string $nonce): string
    {
        $digest = hash_hmac(
            'sha256',
            sprintf('%s.%d.%s.', $key->storeId, $timestamp, $nonce) . $body,
            $key->secret()
        );

        return sprintf('v1,store=%s,t=%d,nonce=%s,sha256=%s', $key->storeId, $timestamp, $nonce, $digest);
    }
}

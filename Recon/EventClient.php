<?php

/**
 * IronCart_Scan — HTTPS client for Recon events.
 *
 *   - HTTPS only, exact host match and no credentials in the URL, all
 *     checked before a socket is opened. Full TLS verification.
 *   - No redirects and no cookies ({@see HardenedCurlClientTrait}).
 *   - The response body is counted, limited and thrown away. Only the
 *     status code and a numeric Retry-After header are read.
 *   - One retry, on a 5xx or a timeout. The retry posts the same bytes, so
 *     the same `eventId`, with a new timestamp and nonce: the server answers
 *     409 to a repeated nonce and 200 to a repeated `eventId`.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

use CurlHandle;
use IronCart\Scan\Check\Http\HardenedCurlClientTrait;

/**
 * Signs and posts one event at a time.
 */
class EventClient
{
    use HardenedCurlClientTrait;

    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const TIMEOUT_SECONDS = 30;
    private const RETRY_DELAY_SECONDS = 2;

    /**
     * The server answers with a few dozen bytes of JSON.
     */
    private const MAX_RESPONSE_BYTES = 64 * 1024;

    public function __construct(private readonly EventSigner $signer)
    {
    }

    /**
     * Post one event, retrying once if that can help.
     *
     * @param string $body The JSON to send, byte for byte.
     */
    public function send(
        ConnectionKey $key,
        string $body,
        string $url,
        string $allowedHost,
        string $userAgent
    ): EventResult {
        if (!self::isAllowedUrl($url, $allowedHost)) {
            return new EventResult(EventResult::ENDPOINT_REFUSED);
        }

        $result = $this->post($url, $body, $this->signature($key, $body), $userAgent);
        if ($result->isRetryable()) {
            $this->waitBeforeRetry();
            $result = $this->post($url, $body, $this->signature($key, $body), $userAgent);
        }

        return $result;
    }

    /**
     * Issue one HTTPS POST. Protected so tests can replace the network.
     */
    protected function post(string $url, string $body, string $signature, string $userAgent): EventResult
    {
        $ch = curl_init();
        if (!$ch instanceof CurlHandle) {
            return new EventResult(EventResult::TRANSPORT);
        }

        $retryAfter = null;
        $this->applyHardenedOptions($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                EventSigner::HEADER . ': ' . $signature,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => $userAgent,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $_handle, string $line) use (&$retryAfter): int {
                if (preg_match('/^retry-after:\s*(\d{1,6})\s*$/i', $line, $match) === 1) {
                    $retryAfter = (int) $match[1];
                }
                return strlen($line);
            },
        ]);

        // Set after applyHardenedOptions(), not in the list above: the trait
        // sets CURLOPT_RETURNTRANSFER last, and in ext-curl whichever of
        // RETURNTRANSFER and WRITEFUNCTION is set last decides where the
        // body goes. In the list, this limit would never run.
        $received = 0;
        curl_setopt(
            $ch,
            CURLOPT_WRITEFUNCTION,
            static function (CurlHandle $_handle, string $chunk) use (&$received): int {
                $received += strlen($chunk);
                // A return value other than the chunk length aborts the transfer.
                return $received > self::MAX_RESPONSE_BYTES ? 0 : strlen($chunk);
            }
        );

        curl_exec($ch);
        $errno = curl_errno($ch);
        if ($errno !== 0) {
            return new EventResult(
                $errno === CURLE_OPERATION_TIMEDOUT ? EventResult::TIMEOUT : EventResult::TRANSPORT
            );
        }

        return EventResult::fromStatus((int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $retryAfter);
    }

    /**
     * Protected so tests do not have to sleep.
     */
    protected function waitBeforeRetry(): void
    {
        sleep(self::RETRY_DELAY_SECONDS);
    }

    /**
     * Sign the body with the current time and a new random nonce. The server
     * wants 22 to 128 base64url characters; 24 bytes give 32.
     */
    private function signature(ConnectionKey $key, string $body): string
    {
        $nonce = strtr(base64_encode(random_bytes(24)), '+/', '-_');

        return $this->signer->sign($key, $body, time(), $nonce);
    }

    private static function isAllowedUrl(string $url, string $allowedHost): bool
    {
        $parts = parse_url($url);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && self::hostMatches($url, $allowedHost);
    }
}

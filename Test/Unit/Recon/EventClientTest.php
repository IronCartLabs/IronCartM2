<?php

/**
 * IronCart_Scan — Recon HTTP client tests.
 *
 * The cURL transfer itself (TLS, response limit, Retry-After) is covered by
 * tests/sandbox/recon-push-integration.sh against a local HTTPS server.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Recon\ConnectionConfig;
use IronCart\Scan\Recon\ConnectionKey;
use IronCart\Scan\Recon\EventResult;
use IronCart\Scan\Recon\EventSigner;

/**
 * @covers \IronCart\Scan\Recon\EventClient
 * @covers \IronCart\Scan\Recon\EventResult
 */
class EventClientTest extends ReconTestCase
{
    private const BODY = '{"eventId":"0123456789abcdef"}';

    public function testSignsTheExactBody(): void
    {
        $client = new ScriptedEventClient([EventResult::fromStatus(202)]);

        self::assertSame(EventResult::ACCEPTED, $this->send($client)->category);
        self::assertCount(1, $client->requests);
        self::assertSame(self::BODY, $client->requests[0]['body']);

        $signature = $this->parse($client->requests[0]['signature']);
        self::assertEqualsWithDelta(time(), (int) $signature['t'], 5);
        self::assertSame(
            (new EventSigner())->sign(
                new ConnectionKey(self::STORE_ID, self::SECRET),
                self::BODY,
                (int) $signature['t'],
                $signature['nonce']
            ),
            $client->requests[0]['signature']
        );
    }

    /**
     * @dataProvider retryableResults
     */
    public function testRetriesOnceWithTheSameBodyAndANewNonce(EventResult $first): void
    {
        $client = new ScriptedEventClient([$first, EventResult::fromStatus(200)]);

        self::assertSame(EventResult::DUPLICATE, $this->send($client)->category);
        self::assertCount(2, $client->requests);
        self::assertSame($client->requests[0]['body'], $client->requests[1]['body']);
        self::assertNotSame(
            $this->parse($client->requests[0]['signature'])['nonce'],
            $this->parse($client->requests[1]['signature'])['nonce']
        );
    }

    /**
     * @return array<string,array{EventResult}>
     */
    public static function retryableResults(): array
    {
        return [
            '500' => [EventResult::fromStatus(500)],
            '503' => [EventResult::fromStatus(503)],
            'timeout' => [new EventResult(EventResult::TIMEOUT)],
        ];
    }

    public function testGivesUpAfterOneRetry(): void
    {
        $client = new ScriptedEventClient([EventResult::fromStatus(500), EventResult::fromStatus(502)]);

        self::assertSame(EventResult::SERVER_ERROR, $this->send($client)->category);
        self::assertCount(2, $client->requests);
    }

    /**
     * @dataProvider finalResults
     */
    public function testDoesNotRetryAnythingElse(EventResult $result): void
    {
        $client = new ScriptedEventClient([$result]);

        self::assertSame($result, $this->send($client));
        self::assertCount(1, $client->requests);
    }

    /**
     * @return iterable<array{EventResult}>
     */
    public static function finalResults(): iterable
    {
        foreach ([200, 202, 301, 400, 401, 402, 403, 404, 409, 413, 422, 429] as $status) {
            yield (string) $status => [EventResult::fromStatus($status)];
        }
        yield 'transport' => [new EventResult(EventResult::TRANSPORT)];
    }

    /**
     * @dataProvider refusedUrls
     */
    public function testRefusesOtherEndpointsWithoutARequest(string $url): void
    {
        $client = new ScriptedEventClient([]);

        self::assertSame(EventResult::ENDPOINT_REFUSED, $this->send($client, $url)->category);
        self::assertSame([], $client->requests);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function refusedUrls(): array
    {
        return [
            'http' => ['http://ironcart.dev/api/magento-recon/events'],
            'other host' => ['https://example.com/api/magento-recon/events'],
            'suffix' => ['https://ironcart.dev.example.com/'],
            'subdomain' => ['https://www.ironcart.dev/'],
            'user info' => ['https://ironcart.dev@example.com/'],
            'user info on the allowed host' => ['https://user:pw@ironcart.dev/'],
            'other scheme' => ['ftp://ironcart.dev/'],
            'not a url' => ['ironcart.dev'],
            'empty' => [''],
        ];
    }

    /**
     * @dataProvider statusCategories
     */
    public function testCategorisesByStatus(int $status, string $category, bool $delivered): void
    {
        $result = EventResult::fromStatus($status);

        self::assertSame($category, $result->category);
        self::assertSame($delivered, $result->isDelivered());
        self::assertNotSame('', $result->message());
    }

    /**
     * @return list<array{int,string,bool}>
     */
    public static function statusCategories(): array
    {
        return [
            [202, EventResult::ACCEPTED, true],
            [200, EventResult::DUPLICATE, true],
            [201, EventResult::UNEXPECTED, false],
            [302, EventResult::UNEXPECTED, false],
            [400, EventResult::REJECTED, false],
            [401, EventResult::BAD_KEY, false],
            [402, EventResult::SUBSCRIPTION_INACTIVE, false],
            [403, EventResult::STORE_INACTIVE, false],
            [404, EventResult::UNEXPECTED, false],
            [409, EventResult::STORE_URL_MISMATCH, false],
            [413, EventResult::REJECTED, false],
            [422, EventResult::REJECTED, false],
            [429, EventResult::RATE_LIMITED, false],
            [500, EventResult::SERVER_ERROR, false],
            [503, EventResult::SERVER_ERROR, false],
        ];
    }

    public function testRetryAfterIsReported(): void
    {
        self::assertStringContainsString('retry after 17 seconds', EventResult::fromStatus(429, 17)->message());
        self::assertStringNotContainsString('retry after', EventResult::fromStatus(429)->message());
    }

    private function send(
        ScriptedEventClient $client,
        string $url = ConnectionConfig::DEFAULT_ENDPOINT
    ): EventResult {
        return $client->send(
            new ConnectionKey(self::STORE_ID, self::SECRET),
            self::BODY,
            $url,
            ConnectionConfig::DEFAULT_ALLOWED_HOST,
            'ironcart-magento-scan/9.8.7'
        );
    }

    /**
     * @return array{store:string,t:string,nonce:string,sha256:string}
     */
    private function parse(string $signature): array
    {
        self::assertSame(
            1,
            preg_match(
                '/^v1,store=(?<store>[0-9a-f-]{36}),t=(?<t>\d+),nonce=(?<nonce>[A-Za-z0-9_-]{22,128}),'
                . 'sha256=(?<sha256>[0-9a-f]{64})$/',
                $signature,
                $parts
            )
        );

        return $parts;
    }
}

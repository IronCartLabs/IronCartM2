<?php

/**
 * IronCart_Scan — Recon signature and connection key format tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Recon\ConnectionKey;
use IronCart\Scan\Recon\EventSigner;

/**
 * @covers \IronCart\Scan\Recon\EventSigner
 * @covers \IronCart\Scan\Recon\ConnectionKey
 */
class EventSignerTest extends ReconTestCase
{
    /**
     * Vector from IronCartM2#254, computed with the server's algorithm.
     */
    public function testMatchesTheServersVector(): void
    {
        $header = (new EventSigner())->sign(
            new ConnectionKey(self::STORE_ID, 'test-secret-not-a-real-key'),
            '{"eventType":"magento_recon.health.reported"}',
            1765000000,
            'AAAAAAAAAAAAAAAAAAAAAA'
        );

        self::assertSame(
            'v1,store=11111111-2222-4333-8444-555555555555,t=1765000000,nonce=AAAAAAAAAAAAAAAAAAAAAA,'
            . 'sha256=0f7ff49362d7e1b0c0ec8a531f9a78448e62a62858edb9a569bcc769a3b7f3d0',
            $header
        );
    }

    public function testParsesAKeyAndUsesTheSecretAsItIs(): void
    {
        $key = ConnectionKey::parse("  " . self::CONNECTION_KEY . "\n");

        self::assertNotNull($key);
        self::assertSame(self::STORE_ID, $key->storeId);
        self::assertSame(self::SECRET, $key->secret());
    }

    /**
     * @dataProvider malformedKeys
     */
    public function testRejectsAMalformedKey(string $text): void
    {
        self::assertNull(ConnectionKey::parse($text));
    }

    /**
     * @return array<string,array{string}>
     */
    public static function malformedKeys(): array
    {
        return [
            'empty' => [''],
            'secret only' => [self::SECRET],
            'other version' => ['icr2.' . self::STORE_ID . '.' . self::SECRET],
            'not a uuid' => ['icr1.store.' . self::SECRET],
            'uuid version the server refuses' => ['icr1.11111111-2222-7333-8444-555555555555.' . self::SECRET],
            'no secret' => ['icr1.' . self::STORE_ID . '.'],
            'short secret' => ['icr1.' . self::STORE_ID . '.short'],
            'line break inside' => ['icr1.' . self::STORE_ID . ".aaaaaaaaaaaaaaaaaaaaaaaa\nX-Injected: 1"],
        ];
    }

    public function testDumpingAKeyHidesTheSecret(): void
    {
        self::assertStringNotContainsString(
            self::SECRET,
            print_r(new ConnectionKey(self::STORE_ID, self::SECRET), true)
        );
    }
}

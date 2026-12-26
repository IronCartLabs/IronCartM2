<?php

/**
 * Guards the committed license public key (#251).
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\License;

use IronCart\Scan\Check\License\LicensePublicKey;
use IronCart\Scan\Check\License\LicenseVerifier;
use PHPUnit\Framework\TestCase;

class LicensePublicKeyTest extends TestCase
{
    /**
     * An Ed25519 private key is 64 bytes. Pasting it here instead of the
     * public key would publish it. The value is never put in the message.
     */
    public function testCommittedKeyIsEmptyOrAPublicKey(): void
    {
        $length = strlen((string) base64_decode(LicensePublicKey::PUBLIC_KEY_BASE64, true));

        self::assertNotSame(64, $length, 'This looks like a PRIVATE key. Treat it as leaked and replace the keypair.');
        self::assertTrue(
            LicensePublicKey::PUBLIC_KEY_BASE64 === '' || $length === 32,
            'PUBLIC_KEY_BASE64 must be empty or the base64 of a 32-byte Ed25519 public key.'
        );
    }

    /**
     * The verifier as Magento builds it, with no key passed in, must reject
     * a license signed by anyone else, whether or not a key is committed.
     */
    public function testDefaultVerifierRejectsALicenseFromAnotherKey(): void
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            self::markTestSkipped('ext-sodium is required');
        }
        $now = time();
        $json = json_encode([
            'accountId' => 'test-account',
            'sku' => 'recon-pro',
            'issuedAt' => ($now - 60) * 1000,
            'expiresAt' => ($now + 3600) * 1000,
            'nonce' => base64_encode(random_bytes(16)),
            'sigVersion' => 1,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $signature = sodium_crypto_sign_detached(
            $json,
            sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())
        );
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');

        $result = (new LicenseVerifier())->verify($encode($json) . '.' . $encode($signature));

        self::assertFalse($result['ok']);
        self::assertSame(
            LicensePublicKey::PUBLIC_KEY_BASE64 === ''
                ? LicenseVerifier::REASON_NO_KEY
                : LicenseVerifier::REASON_BAD_SIGNATURE,
            $result['reason']
        );
    }
}

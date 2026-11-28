<?php

/**
 * IronCart_Scan — IC-021 secure cookie flags check unit tests.
 *
 * `Secure` has no config path in Magento (#240): the flag follows from the
 * two base URLs, so the fixtures set those.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Runtime;

use IronCart\Scan\Check\Runtime\SecureCookieCheck;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;

class SecureCookieCheckTest extends TestCase
{
    private const HTTPS = 'https://shop.example.com/';
    private const HTTP = 'http://shop.example.com/';

    public function testHttpsStoreWithHttpOnlyOnIsNotFlagged(): void
    {
        // The reported false positive (#240): HttpOnly on, both base URLs
        // the same https:// URL, and nothing sets web/cookie/cookie_secure
        // because the path does not exist. The mock answers false for any
        // flag it is not told about, as an unset path does.
        $check = new SecureCookieCheck($this->config(true, self::HTTPS, self::HTTPS));

        $this->assertSame([], $check->run());
    }

    public function testHighFindingWhenHttpOnlyOff(): void
    {
        $check = new SecureCookieCheck($this->config(false, self::HTTPS, self::HTTPS));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(SecureCookieCheck::ID, $findings[0]['id']);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['web/cookie/cookie_httponly']);
        $this->assertTrue($findings[0]['evidence']['session_cookie_secure']);
    }

    public function testHighFindingWhenBaseUrlsAreHttp(): void
    {
        $check = new SecureCookieCheck($this->config(true, self::HTTP, self::HTTP));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertTrue($findings[0]['evidence']['web/cookie/cookie_httponly']);
        $this->assertFalse($findings[0]['evidence']['session_cookie_secure']);
        $this->assertTrue($findings[0]['evidence']['base_urls_match']);
        $this->assertSame('http', $findings[0]['evidence']['unsecure_base_url_scheme']);
    }

    public function testHighFindingWhenUnsecureBaseUrlIsHttpAndSecureIsHttps(): void
    {
        // Mixed base URLs: Magento never marks the cookie Secure, even on
        // the HTTPS requests.
        $check = new SecureCookieCheck($this->config(true, self::HTTP, self::HTTPS));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['session_cookie_secure']);
        $this->assertFalse($findings[0]['evidence']['base_urls_match']);
    }

    public function testHighFindingWhenBothFlagsMissing(): void
    {
        $check = new SecureCookieCheck($this->config(false, self::HTTP, self::HTTP));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['web/cookie/cookie_httponly']);
        $this->assertFalse($findings[0]['evidence']['session_cookie_secure']);
    }

    public function testSchemeComparisonIsCaseInsensitive(): void
    {
        $check = new SecureCookieCheck($this->config(true, 'HTTPS://shop.example.com/', 'HTTPS://shop.example.com/'));

        $this->assertSame([], $check->run());
    }

    public function testPlaceholderBaseUrlIsReportedAsNotChecked(): void
    {
        $check = new SecureCookieCheck($this->config(true, '{{base_url}}', '{{base_url}}'));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(SecureCookieCheck::ID, $findings[0]['id']);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('base_url_unresolved', $findings[0]['evidence']['status']);
        $this->assertNull($findings[0]['evidence']['session_cookie_secure']);
        $this->assertNull($findings[0]['evidence']['unsecure_base_url_scheme']);
    }

    public function testHttpOnlyOffStillHighWhenSecureIsUndetermined(): void
    {
        $check = new SecureCookieCheck($this->config(false, '{{base_url}}', '{{base_url}}'));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertNull($findings[0]['evidence']['session_cookie_secure']);
    }

    public function testUnsetBaseUrlsAreHigh(): void
    {
        $check = new SecureCookieCheck($this->config(true, null, null));

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertFalse($findings[0]['evidence']['base_urls_match']);
    }

    public function testEvidenceDoesNotCarryTheBaseUrl(): void
    {
        $check = new SecureCookieCheck($this->config(true, self::HTTP, self::HTTP));

        $serialised = json_encode($check->run()[0]['evidence']);

        $this->assertNotFalse($serialised);
        $this->assertStringNotContainsString('shop.example.com', $serialised);
    }

    private function config(bool $httpOnly, ?string $unsecureUrl, ?string $secureUrl): ScopeConfigInterface
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturnCallback(
            static fn (string $path): bool => $path === SecureCookieCheck::CONFIG_HTTP_ONLY && $httpOnly
        );
        $config->method('getValue')->willReturnCallback(
            static fn (string $path): ?string => match ($path) {
                SecureCookieCheck::CONFIG_UNSECURE_BASE_URL => $unsecureUrl,
                SecureCookieCheck::CONFIG_SECURE_BASE_URL => $secureUrl,
                default => null,
            }
        );

        return $config;
    }
}

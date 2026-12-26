<?php

/**
 * IronCart_Scan — IC-021 secure cookie flags check.
 *
 * Flags stores whose storefront session cookie will not carry `HttpOnly`
 * and `Secure`. Without either flag, session hijack via XSS or sniffed
 * plaintext is significantly easier.
 *
 * Where each flag comes from in Magento 2.4.4 through 2.4.7
 * (`Magento\Framework\Session\Config::__construct()`):
 *
 *   - `HttpOnly` is the config value `web/cookie/cookie_httponly`
 *     (Stores > Configuration > General > Web > Default Cookie Settings;
 *     default on).
 *   - `Secure` has no setting. There is no `web/cookie/cookie_secure` path:
 *     no `system.xml` field, no `config.xml` default, and nothing reads it.
 *     Magento sets the flag when `web/secure/base_url` equals
 *     `web/unsecure/base_url` and the request is HTTPS. So the cookie is
 *     always `Secure` only when both base URLs are the same `https://` URL.
 *
 * The check reads the three config values and applies that rule. Both URLs
 * come through `ScopeConfigInterface`, the same way Magento reads them, so
 * the default `web/secure/base_url` of `{{unsecure_base_url}}` arrives
 * already resolved. When the two match but are not an absolute http(s) URL
 * the outcome depends on the request, which a CLI scan cannot see; that
 * case is reported as "not checked" at `info`.
 *
 * Not covered: the admin session cookie (`Secure` whenever the admin
 * request is HTTPS; see IC-022) and stores other than the default one.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Runtime;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * IC-021 — the storefront session cookie must be `HttpOnly` and `Secure`.
 */
class SecureCookieCheck implements CheckInterface
{
    public const ID = 'IC-021';

    public const CONFIG_HTTP_ONLY = 'web/cookie/cookie_httponly';
    public const CONFIG_UNSECURE_BASE_URL = 'web/unsecure/base_url';
    public const CONFIG_SECURE_BASE_URL = 'web/secure/base_url';

    private const TITLE = 'Session cookies not enforcing HttpOnly and Secure flags';
    private const TITLE_NOT_CHECKED = 'Session cookie Secure flag not checked (base URL is not an absolute URL)';
    private const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-021';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StorefrontStore $storefrontStore
    ) {
    }

    /**
     * @inheritDoc
     */
    public function run(): array
    {
        // The admin store is current in a scheduled scan (#272).
        $storeId = $this->storefrontStore->get()->getId();
        $httpOnly = $this->scopeConfig->isSetFlag(
            self::CONFIG_HTTP_ONLY,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $unsecureUrl = $this->scopeConfig->getValue(
            self::CONFIG_UNSECURE_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
        $secureUrl = $this->scopeConfig->getValue(
            self::CONFIG_SECURE_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        $baseUrlsMatch = is_string($unsecureUrl) && $unsecureUrl !== '' && $unsecureUrl === $secureUrl;
        $scheme = $this->scheme($unsecureUrl);
        $secure = $this->secureFlag($baseUrlsMatch, $scheme);

        if ($httpOnly && $secure === true) {
            return [];
        }

        $evidence = [
            self::CONFIG_HTTP_ONLY => $httpOnly,
            'session_cookie_secure' => $secure,
            'base_urls_match' => $baseUrlsMatch,
            'unsecure_base_url_scheme' => $scheme,
        ];

        if ($httpOnly && $secure === null) {
            return [[
                'id' => self::ID,
                'title' => self::TITLE_NOT_CHECKED,
                'severity' => Severity::INFO,
                'evidence' => ['status' => 'base_url_unresolved'] + $evidence,
                'remediation_url' => self::REMEDIATION_URL,
            ]];
        }

        return [[
            'id' => self::ID,
            'title' => self::TITLE,
            'severity' => Severity::HIGH,
            'evidence' => $evidence,
            'remediation_url' => self::REMEDIATION_URL,
        ]];
    }

    /**
     * Whether Magento will mark the storefront session cookie `Secure`:
     * true / false when the config settles it, null when it depends on the
     * request (matching base URLs that are not absolute http(s) URLs).
     */
    private function secureFlag(bool $baseUrlsMatch, ?string $scheme): ?bool
    {
        if (!$baseUrlsMatch) {
            return false;
        }

        return match ($scheme) {
            'https' => true,
            'http' => false,
            default => null,
        };
    }

    /**
     * Lower-cased URL scheme, or null when the value is not an absolute
     * http(s) URL (unset, or a `{{base_url}}` placeholder).
     */
    private function scheme(mixed $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return null;
        }

        $scheme = strtolower($scheme);

        return in_array($scheme, ['http', 'https'], true) ? $scheme : null;
    }
}

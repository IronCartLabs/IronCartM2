<?php

/**
 * IronCart_Scan — Recon connection settings.
 *
 * Reads the connection key from the env var `IRONCART_RECON_CONNECTION_KEY`,
 * else from `ironcart_scan/recon/connection_key` (encrypted at rest, same
 * backend model as `ironcart_scan/license/blob`). A configured key is the
 * opt-in for the Recon sender; there is no second switch.
 *
 * Everything is read at default scope. One Magento install has one key.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Recon;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Throwable;

/**
 * Read-only view of `ironcart_scan/recon/*`.
 */
class ConnectionConfig
{
    public const PATH_CONNECTION_KEY = 'ironcart_scan/recon/connection_key';
    public const PATH_ENDPOINT = 'ironcart_scan/recon/endpoint';
    public const PATH_ALLOWED_HOST = 'ironcart_scan/recon/allowed_host';

    public const ENV_CONNECTION_KEY = 'IRONCART_RECON_CONNECTION_KEY';

    /**
     * Mirrored in `etc/config.xml`; used here when the setting is blank.
     */
    public const DEFAULT_ENDPOINT = 'https://ironcart.dev/api/magento-recon/events';
    public const DEFAULT_ALLOWED_HOST = 'ironcart.dev';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Has anything been entered as a key? True for a key that turns out to
     * be malformed, so that the operator is told instead of nothing
     * happening.
     */
    public function isConfigured(): bool
    {
        return $this->envKey() !== '' || $this->storedKey() !== '';
    }

    /**
     * The configured key, or null when it is missing, malformed or cannot
     * be decrypted. The env var wins over the stored value.
     */
    public function connectionKey(): ?ConnectionKey
    {
        $text = $this->envKey();
        if ($text === '') {
            $stored = $this->storedKey();
            if ($stored === '') {
                return null;
            }
            try {
                $text = (string) $this->encryptor->decrypt($stored);
            } catch (Throwable) {
                return null;
            }
        }

        return ConnectionKey::parse($text);
    }

    public function endpoint(): string
    {
        return $this->configValue(self::PATH_ENDPOINT) ?: self::DEFAULT_ENDPOINT;
    }

    /**
     * The only host {@see EventClient} may connect to.
     */
    public function allowedHost(): string
    {
        return $this->configValue(self::PATH_ALLOWED_HOST) ?: self::DEFAULT_ALLOWED_HOST;
    }

    private function envKey(): string
    {
        $value = getenv(self::ENV_CONNECTION_KEY);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * The stored value as Magento returns it: ciphertext.
     */
    private function storedKey(): string
    {
        return $this->configValue(self::PATH_CONNECTION_KEY);
    }

    private function configValue(string $path): string
    {
        $value = $this->scopeConfig->getValue($path);

        return is_string($value) ? trim($value) : '';
    }
}

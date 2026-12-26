<?php

/**
 * IronCart_Scan — Recon connection settings tests.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Recon;

use IronCart\Scan\Cron\ReconPush;
use IronCart\Scan\Recon\ConnectionConfig;
use Magento\Framework\Encryption\EncryptorInterface;
use RuntimeException;

/**
 * @covers \IronCart\Scan\Recon\ConnectionConfig
 */
class ConnectionConfigTest extends ReconTestCase
{
    private const MODULE_ROOT = __DIR__ . '/../../..';

    public function testNothingIsConfiguredByDefault(): void
    {
        $config = new ConnectionConfig($this->scopeConfig([]), $this->encryptor());

        self::assertFalse($config->isConfigured());
        self::assertNull($config->connectionKey());
        self::assertSame('https://ironcart.dev/api/magento-recon/events', $config->endpoint());
        self::assertSame('ironcart.dev', $config->allowedHost());
    }

    public function testReadsTheEncryptedKeyFromConfig(): void
    {
        $config = $this->configWithStoredKey($this->encrypted(self::CONNECTION_KEY));

        self::assertTrue($config->isConfigured());
        self::assertSame(self::STORE_ID, $config->connectionKey()?->storeId);
        self::assertSame(self::SECRET, $config->connectionKey()?->secret());
    }

    public function testEnvVarWinsOverConfig(): void
    {
        $config = $this->configWithStoredKey($this->encrypted(self::CONNECTION_KEY));
        putenv(ConnectionConfig::ENV_CONNECTION_KEY . '=icr1.' . self::STORE_ID . '.from-the-environment-123');

        self::assertSame('from-the-environment-123', $config->connectionKey()?->secret());
    }

    public function testAnUnreadableKeyIsConfiguredButNull(): void
    {
        $garbled = $this->configWithStoredKey('not ciphertext');
        self::assertTrue($garbled->isConfigured());
        self::assertNull($garbled->connectionKey());

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('decrypt')->willThrowException(new RuntimeException('wrong crypt key'));
        $failing = new ConnectionConfig(
            $this->scopeConfig(['default' => [ConnectionConfig::PATH_CONNECTION_KEY => 'x']]),
            $encryptor
        );
        self::assertTrue($failing->isConfigured());
        self::assertNull($failing->connectionKey());
    }

    /**
     * The opt-in: a fresh install must have no key, at any scope.
     */
    public function testConfigXmlShipsNoKeyAndTheProductionEndpoint(): void
    {
        $xml = $this->xml('etc/config.xml');

        self::assertSame([], $xml->xpath('//recon/connection_key'));
        self::assertSame(
            ConnectionConfig::DEFAULT_ENDPOINT,
            (string) $xml->xpath('/config/default/ironcart_scan/recon/endpoint')[0]
        );
        self::assertSame(
            ConnectionConfig::DEFAULT_ALLOWED_HOST,
            (string) $xml->xpath('/config/default/ironcart_scan/recon/allowed_host')[0]
        );
    }

    public function testTheKeyIsStoredEncryptedAndTreatedAsSensitive(): void
    {
        self::assertSame(
            'Magento\Config\Model\Config\Backend\Encrypted',
            (string) $this->xml('etc/adminhtml/system.xml')->xpath(
                '//group[@id="recon"]/field[@id="connection_key"]/backend_model'
            )[0]
        );
        self::assertCount(1, $this->xml('etc/di.xml')->xpath(sprintf(
            '//type[@name="Magento\Config\Model\Config\TypePool"]//argument[@name="sensitive"]/item[@name="%s"]',
            ConnectionConfig::PATH_CONNECTION_KEY
        )));
    }

    public function testTheCronJobRunsDailyInTheModuleGroup(): void
    {
        $jobs = $this->xml('etc/crontab.xml')->xpath(
            '/config/group[@id="ironcart_scan"]/job[@name="ironcart_scan_recon_push"]'
        );

        self::assertCount(1, $jobs);
        self::assertSame(ReconPush::class, (string) $jobs[0]['instance']);
        self::assertSame('execute', (string) $jobs[0]['method']);
        self::assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', (string) $jobs[0]->schedule);
    }

    private function configWithStoredKey(string $stored): ConnectionConfig
    {
        return new ConnectionConfig(
            $this->scopeConfig(['default' => [ConnectionConfig::PATH_CONNECTION_KEY => $stored]]),
            $this->encryptor()
        );
    }

    private function xml(string $path): \SimpleXMLElement
    {
        $xml = simplexml_load_file(self::MODULE_ROOT . '/' . $path);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);

        return $xml;
    }
}

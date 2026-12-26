<?php

/**
 * IronCart_Scan — secrets stay out of `app/etc/config.php` (#277).
 *
 * `bin/magento app:config:dump` writes every setting to `config.php`, a file
 * most stores commit to Git, unless its path is declared sensitive in
 * `etc/di.xml`.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Model;

use IronCart\Scan\Check\License\LicenseConfig;
use IronCart\Scan\Check\Upload\UploadConfig;
use IronCart\Scan\Recon\ConnectionConfig;
use PHPUnit\Framework\TestCase;

final class SensitiveSettingsTest extends TestCase
{
    /**
     * Reads the encrypted fields from `system.xml`, so that a new one fails
     * here until it is declared sensitive as well.
     */
    public function testEveryEncryptedSettingIsDeclaredSensitive(): void
    {
        $encrypted = [];
        foreach ($this->xml('etc/adminhtml/system.xml')->xpath('//section/group/field') as $field) {
            $isEncrypted = (string) $field->backend_model === 'Magento\Config\Model\Config\Backend\Encrypted';
            if ($isEncrypted || in_array((string) $field['type'], ['obscure', 'password'], true)) {
                $group = $field->xpath('..')[0];
                $section = $group->xpath('..')[0];
                $encrypted[] = $section['id'] . '/' . $group['id'] . '/' . $field['id'];
            }
        }

        $sensitive = [];
        $items = $this->xml('etc/di.xml')->xpath(
            '//type[@name="Magento\Config\Model\Config\TypePool"]//argument[@name="sensitive"]/item[.="1"]'
        );
        foreach ($items as $item) {
            $sensitive[] = (string) $item['name'];
        }

        $expected = [UploadConfig::PATH_TOKEN, LicenseConfig::PATH_BLOB, ConnectionConfig::PATH_CONNECTION_KEY];
        self::assertEqualsCanonicalizing($expected, $encrypted);
        self::assertEqualsCanonicalizing($expected, $sensitive);
    }

    private function xml(string $path): \SimpleXMLElement
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/' . $path);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml);

        return $xml;
    }
}

<?php

/**
 * IronCart_Scan — no hard-coded check count in admin strings.
 *
 * IronCartLabs/IronCartM2#243: the Pro License help text said "All 43
 * checks" long after the registry in `etc/di.xml` had grown past 43. A
 * count typed into a static string goes stale with the next check pack.
 * The module's admin strings therefore state no count at all; the number
 * of checks is whatever `etc/di.xml` registers on
 * {@see \IronCart\Scan\Check\CheckRegistry}.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Report;

use PHPUnit\Framework\TestCase;

class CheckCountLiteralTest extends TestCase
{
    private const MODULE_ROOT = __DIR__ . '/../../..';

    public function testAdminStringsStateNoCheckCount(): void
    {
        $files = glob(self::MODULE_ROOT . '/i18n/*.csv');
        self::assertNotEmpty($files, 'i18n/*.csv must exist');
        $files[] = self::MODULE_ROOT . '/etc/adminhtml/system.xml';

        foreach ($files as $file) {
            $contents = file_get_contents($file);
            self::assertIsString($contents);
            self::assertDoesNotMatchRegularExpression(
                '/\b\d+\+?\s+(?:read-only\s+)?checks\b/i',
                $contents,
                sprintf(
                    '%s states a number of checks. Do not hard-code the count: it is whatever etc/di.xml '
                    . 'registers on CheckRegistry, and a literal goes stale with the next check pack.',
                    basename($file)
                )
            );
        }
    }
}

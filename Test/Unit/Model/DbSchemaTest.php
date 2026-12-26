<?php

/**
 * IronCart_Scan — `etc/db_schema.xml` comment test.
 *
 * MySQL drops a backslash when it saves a table or column comment. The
 * comment in the database then never equals the one in the file, and
 * `bin/magento setup:db:status` asks for `setup:upgrade` forever
 * (IronCartLabs/IronCartM2#298).
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Model;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class DbSchemaTest extends TestCase
{
    public function testNoCommentContainsABackslash(): void
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../etc/db_schema.xml');
        self::assertInstanceOf(\SimpleXMLElement::class, $schema);

        $comments = array_map('strval', $schema->xpath('//@comment') ?: []);
        self::assertNotEmpty($comments);

        foreach ($comments as $comment) {
            self::assertStringNotContainsString('\\', $comment);
        }
    }
}

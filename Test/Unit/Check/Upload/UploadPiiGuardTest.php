<?php

/**
 * IronCart_Scan — upload PII guard tests.
 *
 * Owner decision, 2026-12-06 (IronCartLabs/IronCartM2#243): the module
 * never uploads admin usernames, with no opt-in. Before that decision the
 * guard reject-listed `admin_username` while the checks wrote `username`
 * and `usernames`, so it never matched anything a check emitted.
 *
 * These tests pin the guard to what the checks really write:
 *
 *   - every username-shaped key that appears in a check's source is run
 *     through the real payload builder and must not reach the payload;
 *   - a real check (IC-011) is run with `--include-usernames` on, and the
 *     usernames it reports locally must be absent from the payload;
 *   - the only username-shaped key allowed through is the hash key the
 *     guard names explicitly.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Upload;

use IronCart\Scan\Check\Admin\AdminUserInventoryCheck;
use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Check\Upload\UploadPiiGuard;
use IronCart\Scan\Model\ModuleVersion;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Admin\Fixture\StubUserCollection;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\DataObject;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use PHPUnit\Framework\TestCase;

/**
 * @covers \IronCart\Scan\Check\Upload\UploadPiiGuard
 * @covers \IronCart\Scan\Check\Upload\UploadPayloadBuilder
 */
class UploadPiiGuardTest extends TestCase
{
    private const MODULE_ROOT = __DIR__ . '/../../../..';

    private const SENTINEL = 'sentinel.admin.user';

    /**
     * @dataProvider usernameKeys
     */
    public function testUsernameShapedKeysAreRecognised(string $key): void
    {
        self::assertTrue(UploadPiiGuard::isUsernameKey($key), $key);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function usernameKeys(): array
    {
        return [
            'IC-012 record key' => ['username'],
            'IC-011 / IC-013 / IC-014 list key' => ['usernames'],
            'the key the old guard named' => ['admin_username'],
            'upper case' => ['USERNAME'],
            'camel case' => ['staleUsernames'],
            'split word' => ['user_name'],
            'kebab case' => ['admin-user-names'],
            'prefixed and suffixed' => ['stale_admin_usernames_plain'],
            'hash key not on the allow-list' => ['username_hash'],
        ];
    }

    /**
     * @dataProvider otherKeys
     */
    public function testOtherKeysAreNotUsernameKeys(string $key): void
    {
        self::assertFalse(UploadPiiGuard::isUsernameKey($key), $key);
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function otherKeys(): array
    {
        return [
            'IC-014 truncated hashes' => ['username_hashes'],
            'IC-012 admin user id' => ['user_id'],
            'counts' => ['stale_count'],
            'file owner' => ['owner'],
            'package name' => ['name'],
        ];
    }

    public function testWithoutUsernamesRemovesKeysAtAnyDepthAndKeepsEverythingElse(): void
    {
        $evidence = [
            'stale_count' => 2,
            'usernames' => ['alice', 'bob'],
            'username_hashes' => ['0123456789abcdef'],
            'unenrolled_privileged' => [
                ['user_id' => 3, 'username' => 'alice'],
                ['user_id' => 7, 'USERNAME' => 'bob', 'detail' => ['admin_username' => 'bob']],
            ],
        ];

        self::assertSame(
            [
                'stale_count' => 2,
                'username_hashes' => ['0123456789abcdef'],
                'unenrolled_privileged' => [
                    ['user_id' => 3],
                    ['user_id' => 7, 'detail' => []],
                ],
            ],
            UploadPiiGuard::withoutUsernames($evidence)
        );
        self::assertSame('scalar', UploadPiiGuard::withoutUsernames('scalar'));
        self::assertNull(UploadPiiGuard::withoutUsernames(null));
    }

    public function testIsCleanRefusesUsernameAndEmailKeysAtAnyDepth(): void
    {
        self::assertTrue(UploadPiiGuard::isClean(['findings' => [['evidence' => ['username_hashes' => ['ab']]]]]));
        self::assertFalse(UploadPiiGuard::isClean(['findings' => [['evidence' => ['usernames' => ['a']]]]]));
        self::assertFalse(UploadPiiGuard::isClean(['store' => ['admin_username' => 'a']]));
        self::assertFalse(UploadPiiGuard::isClean(['findings' => [['evidence' => ['Admin_Email' => 'a@b.c']]]]));
        self::assertFalse(UploadPiiGuard::isClean(['operator_email' => 'a@b.c']));
        self::assertFalse(UploadPiiGuard::isClean(['x' => ['admin_user_email' => 'a@b.c']]));
    }

    public function testNoUsernameShapedKeyAnyCheckWritesReachesTheUploadPayload(): void
    {
        // The keys come from the checks' own source, so a check that
        // starts writing a new username-shaped key is picked up here
        // without anyone remembering to extend a list.
        $keys = $this->usernameShapedLiteralsInCheckSources();

        self::assertContains('username', $keys, 'The source scan no longer finds the IC-012 key; fix the scan.');
        self::assertContains('usernames', $keys, 'The source scan no longer finds the IC-011 key; fix the scan.');

        $allowedThrough = [];
        foreach ($keys as $key) {
            $payload = $this->builder()->build([[
                'id' => 'IC-TEST',
                'title' => 'probe',
                'severity' => Severity::MEDIUM,
                'evidence' => [
                    $key => [self::SENTINEL],
                    'records' => [['user_id' => 1, $key => self::SENTINEL]],
                ],
                'remediation_url' => 'https://ironcart.dev/docs/checks/IC-TEST',
            ]]);

            self::assertTrue(UploadPiiGuard::isClean($payload), sprintf('Payload not clean for key "%s"', $key));

            $serialised = json_encode($payload, JSON_THROW_ON_ERROR);
            if (str_contains($serialised, self::SENTINEL)) {
                $allowedThrough[] = $key;
            }
        }

        sort($allowedThrough);
        self::assertSame(
            UploadPiiGuard::HASHED_USERNAME_KEYS,
            $allowedThrough,
            'A check writes a username-shaped evidence key that reaches the upload payload. Admin usernames '
            . 'must never be uploaded. If the key holds hashes, add it to UploadPiiGuard::HASHED_USERNAME_KEYS '
            . 'on purpose; otherwise rename it or fix the guard.'
        );
    }

    public function testUsernamesARealCheckReportsLocallyAreAbsentFromThePayload(): void
    {
        $session = new ScanSession();
        $session->setIncludeUsernames(true);

        $now = 1747000000;
        $clock = $this->createMock(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn($now);
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn(new StubUserCollection([
            new DataObject([
                'username' => self::SENTINEL,
                'is_active' => 1,
                'logdate' => gmdate('Y-m-d H:i:s', $now - (200 * 86400)),
            ]),
        ]));

        $findings = (new AdminUserInventoryCheck($factory, $clock, $session))->run();

        self::assertStringContainsString(
            self::SENTINEL,
            json_encode($findings, JSON_THROW_ON_ERROR),
            'With include-usernames on, IC-011 reports the username in the local findings'
        );

        $payload = $this->builder()->build($findings);

        self::assertStringNotContainsString(self::SENTINEL, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(1, $payload['findings'][0]['evidence']['stale_count']);
        self::assertTrue(UploadPiiGuard::isClean($payload));
    }

    /**
     * Every quoted string literal in a check's source whose name is
     * username-shaped by the guard's own normalisation. Broader than the
     * evidence keys alone (it also sees column names passed to
     * `getData()`), which only makes the test stricter.
     *
     * @return list<string>
     */
    private function usernameShapedLiteralsInCheckSources(): array
    {
        // realpath(): MODULE_ROOT is `<this dir>/../../../..`, so the raw
        // path of every file would itself contain `/Check/Upload/`.
        $checkDir = realpath(self::MODULE_ROOT . '/Check');
        self::assertIsString($checkDir, 'Check/ directory not found');
        $checkDir = str_replace('\\', '/', $checkDir);

        $found = [];
        $scanned = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($checkDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = ltrim(substr($path, strlen($checkDir)), '/');
            // The upload path itself is the guard, not a check.
            if (!str_ends_with($relative, '.php') || str_starts_with($relative, 'Upload/')) {
                continue;
            }
            $scanned++;
            preg_match_all('/([\'"])([A-Za-z0-9_.-]+)\1/', (string) file_get_contents($path), $matches);
            foreach ($matches[2] as $literal) {
                $normalised = (string) preg_replace('/[^a-z0-9]/', '', strtolower($literal));
                if (str_contains($normalised, 'username')) {
                    $found[strtolower($literal)] = true;
                }
            }
        }

        self::assertGreaterThan(20, $scanned, 'The source scan read too few check files to mean anything.');

        $keys = array_keys($found);
        sort($keys);

        return $keys;
    }

    private function builder(): UploadPayloadBuilder
    {
        $productMetadata = $this->createMock(ProductMetadataInterface::class);
        $productMetadata->method('getVersion')->willReturn('2.4.7-p3');
        $productMetadata->method('getEdition')->willReturn('Community');

        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('https://shop.example.com/');

        return new UploadPayloadBuilder(
            $productMetadata,
            // No lockfile at this path: the builder falls back to an
            // empty package list, which is all this test needs.
            new ComposerLockReader(self::MODULE_ROOT . '/does-not-exist.lock'),
            $scope,
            $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-module-version'])
        );
    }
}

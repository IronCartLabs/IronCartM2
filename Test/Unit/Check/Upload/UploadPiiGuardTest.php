<?php

/**
 * IronCart_Scan — upload PII guard tests.
 *
 * Owner decisions, 2026-12-06 (IronCartLabs/IronCartM2#243): the module
 * never uploads admin usernames, and uploads no value derived from one
 * either (hashes included); the admin audit reports counts and flags
 * only. No opt-in, no exception list.
 *
 * Before these decisions the guard reject-listed `admin_username` while
 * the checks wrote `username` and `usernames`, so it never matched
 * anything a check emitted, and IC-014's unsalted username hashes went
 * out with every upload.
 *
 * These tests pin the guard to what the checks really do:
 *
 *   - every username-shaped key that appears in a check's source is run
 *     through the real payload builder and must not reach the payload;
 *   - a check that reads admin usernames AND hashes or encodes anything
 *     must be on the guard's counts-only list;
 *   - the real IC-011 and IC-014 checks are run with planted usernames
 *     and login addresses, and neither those values nor common
 *     derivations of them may appear anywhere in the payload.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Upload;

use IronCart\Scan\Check\Admin\AdminUserInventoryCheck;
use IronCart\Scan\Check\AdminAudit\RecentActionsCheck;
use IronCart\Scan\Check\Cve\ComposerCveCheck;
use IronCart\Scan\Check\PatchLevel\ComposerLockReader;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Check\Support\StorefrontStore;
use IronCart\Scan\Check\Upload\UploadPayloadBuilder;
use IronCart\Scan\Check\Upload\UploadPiiGuard;
use IronCart\Scan\Model\ModuleVersion;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Admin\Fixture\StubUserCollection;
use IronCart\Scan\Test\Unit\Check\Cve\FakeCveProxyClient;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Module\ModuleListInterface;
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

    private const NOW_TS = 1747000000;

    private const SENTINEL = 'sentinel.admin.user';

    private const SENTINEL_IP = '203.0.113.77';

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
            'IC-014 truncated hashes' => ['username_hashes'],
            'singular hash key' => ['username_hash'],
            'hash named first' => ['hashed_usernames'],
            'algorithm suffix' => ['usernameSha256'],
            'digest of a split word' => ['user_name_digest'],
            'the key the old guard named' => ['admin_username'],
            'upper case' => ['USERNAME'],
            'camel case' => ['staleUsernames'],
            'kebab case' => ['admin-user-names'],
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
            'IC-012 admin user id' => ['user_id'],
            'counts' => ['stale_count'],
            'file owner' => ['owner'],
            'package name' => ['name'],
            'file hash in an integrity check' => ['expected_sha256'],
        ];
    }

    public function testCountsOnlyAppliesToTheAdminAuditAndItsSubFindings(): void
    {
        self::assertTrue(UploadPiiGuard::isCountsOnlyCheck('IC-014'));
        self::assertTrue(UploadPiiGuard::isCountsOnlyCheck('IC-014.new-admin'));
        self::assertFalse(UploadPiiGuard::isCountsOnlyCheck('IC-0140'));
        self::assertFalse(UploadPiiGuard::isCountsOnlyCheck('IC-012'));
        self::assertFalse(UploadPiiGuard::isCountsOnlyCheck(''));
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

    public function testCountsAndFlagsKeepsOnlyNumbersAndBooleans(): void
    {
        self::assertSame(
            ['count' => 2, 'lookback_seconds' => 86400, 'ratio' => 0.5, 'any_new_address' => true],
            UploadPiiGuard::countsAndFlags([
                'count' => 2,
                'lookback_seconds' => 86400,
                'ratio' => 0.5,
                'any_new_address' => true,
                // A derived value does not have to sit under a telling
                // key name: every string and every list goes.
                'actor_refs' => ['0123456789abcdef'],
                'fingerprint' => '0123456789abcdef',
                'ip_prefixes' => ['203.0.113.0/24'],
                'note' => 'free text',
                'records' => [['n' => 1]],
                // A number under a username key goes too.
                'username_crc' => 123456,
                0 => 7,
            ])
        );
        self::assertSame([], UploadPiiGuard::countsAndFlags('a string'));
        self::assertSame([], UploadPiiGuard::countsAndFlags(null));
    }

    public function testEvidenceForUploadPicksTheRuleByCheck(): void
    {
        $evidence = ['count' => 1, 'username_hashes' => ['ab'], 'ip_prefixes' => ['203.0.113.0/24'], 'path' => '/x'];

        self::assertSame(['count' => 1], UploadPiiGuard::evidenceForUpload('IC-014.login-ips', $evidence));
        self::assertSame(
            ['count' => 1, 'ip_prefixes' => ['203.0.113.0/24'], 'path' => '/x'],
            UploadPiiGuard::evidenceForUpload('IC-033', $evidence)
        );
    }

    public function testIsCleanRefusesWhatTheRulesForbid(): void
    {
        self::assertTrue(UploadPiiGuard::isClean([
            'findings' => [
                ['check_id' => 'IC-014.new-admin', 'evidence' => ['count' => 1]],
                ['check_id' => 'IC-012', 'evidence' => ['unenrolled_privileged' => [['user_id' => 3]]]],
            ],
        ]));

        // Username keys, hashes included, in any finding.
        self::assertFalse(UploadPiiGuard::isClean(['findings' => [['evidence' => ['usernames' => ['a']]]]]));
        self::assertFalse(UploadPiiGuard::isClean(['findings' => [['evidence' => ['username_hashes' => ['ab']]]]]));
        self::assertFalse(UploadPiiGuard::isClean(['store' => ['admin_username' => 'a']]));

        // Email keys.
        self::assertFalse(UploadPiiGuard::isClean(['findings' => [['evidence' => ['Admin_Email' => 'a@b.c']]]]));
        self::assertFalse(UploadPiiGuard::isClean(['operator_email' => 'a@b.c']));
        self::assertFalse(UploadPiiGuard::isClean(['x' => ['admin_user_email' => 'a@b.c']]));

        // Anything but numbers and booleans in an admin-audit finding.
        self::assertFalse(UploadPiiGuard::isClean([
            'findings' => [['check_id' => 'IC-014.login-ips', 'evidence' => ['ip_prefixes' => ['203.0.113.0/24']]]],
        ]));
        self::assertFalse(UploadPiiGuard::isClean([
            'findings' => [['check_id' => 'IC-014', 'evidence' => ['actor_ref' => '0123456789abcdef']]],
        ]));
    }

    public function testNoUsernameShapedKeyAnyCheckWritesReachesTheUploadPayload(): void
    {
        // The keys come from the checks' own source, so a check that
        // starts writing a new username-shaped key (a hash key
        // included) is picked up here without anyone extending a list.
        $keys = $this->usernameShapedLiteralsInCheckSources();

        self::assertContains('username', $keys, 'The source scan no longer finds the IC-012 key; fix the scan.');
        self::assertContains('usernames', $keys, 'The source scan no longer finds the IC-011 key; fix the scan.');
        self::assertContains(
            'username_hashes',
            $keys,
            'The source scan no longer finds the IC-014 hash key. If IC-014 renamed it, make sure the new name '
            . 'is still covered, then update this assertion.'
        );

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
            self::assertStringNotContainsString(
                self::SENTINEL,
                json_encode($payload, JSON_THROW_ON_ERROR),
                sprintf(
                    'A check writes the username-shaped evidence key "%s" and it reaches the upload payload. '
                    . 'Nothing derived from an admin username may be uploaded, and there is no exception list.',
                    $key
                )
            );
        }
    }

    public function testChecksThatReadUsernamesAndDeriveValuesAreCountsOnly(): void
    {
        // The rule is about derivation, not key names: a hash can be
        // written under any key. So any check whose source reads the
        // admin username column and also calls a hashing or encoding
        // function must have its uploads reduced to counts and flags.
        $deriving = [];
        $readers = 0;
        foreach ($this->checkSources() as $relative => $source) {
            if (!preg_match('/([\'"])username\1/', $source)) {
                continue;
            }
            $readers++;
            $callsDerivation = preg_match(
                '/\b(hash|hash_hmac|md5|sha1|crc32|base64_encode|bin2hex|password_hash|crypt'
                . '|sodium_crypto_generichash|openssl_digest)\s*\(/',
                $source
            );
            if ($callsDerivation !== 1) {
                continue;
            }
            self::assertSame(
                1,
                preg_match('/const ID = \'([A-Z]+-[0-9]+)\'/', $source, $id),
                sprintf('%s hashes or encodes next to admin usernames but declares no check ID', $relative)
            );
            $deriving[$relative] = $id[1];
        }

        self::assertGreaterThanOrEqual(4, $readers, 'The scan found too few checks that read admin usernames.');
        self::assertContains('IC-014', $deriving, 'The scan no longer sees IC-014 hashing usernames; fix the scan.');

        foreach ($deriving as $relative => $checkId) {
            self::assertTrue(
                UploadPiiGuard::isCountsOnlyCheck($checkId),
                sprintf(
                    '%s (%s) reads admin usernames and hashes or encodes a value. Add %s to '
                    . 'UploadPiiGuard::COUNTS_ONLY_CHECKS so its uploads carry counts and flags only.',
                    $relative,
                    $checkId,
                    $checkId
                )
            );
        }
    }

    public function testNamesOfUncheckedPackagesStayInTheLocalReport(): void
    {
        $lock = (string) tempnam(sys_get_temp_dir(), 'ironcart-guard-');
        file_put_contents($lock, json_encode(['packages' => [
            ['name' => 'acme/client-project', 'version' => 'dev-feature/x'],
            ['name' => 'acme/client-project-main', 'version' => 'dev-main'],
            ['name' => 'acme/client-project-2x', 'version' => '2.x-dev'],
            ['name' => 'vendor/pkg', 'version' => '1.0.0'],
        ]], JSON_THROW_ON_ERROR));
        $findings = (new ComposerCveCheck(
            new ComposerLockReader($lock),
            new FakeCveProxyClient([['findings' => [
                ['package' => 'vendor/pkg', 'advisory_id' => 'CVE-2099-0001', 'severity' => 'high'],
            ]]]),
            $this->createConfiguredMock(ScopeConfigInterface::class, ['isSetFlag' => true]),
            $this->createMock(ModuleListInterface::class)
        ))->run();
        unlink($lock);

        self::assertSame(['IC-060', 'IC-061'], array_column($findings, 'id'));
        self::assertSame(
            ['acme/client-project', 'acme/client-project-main', 'acme/client-project-2x'],
            $findings[1]['evidence']['packages']
        );

        $uploaded = $this->builder()->build($findings)['findings'];

        self::assertStringNotContainsString('client-project', json_encode($uploaded, JSON_THROW_ON_ERROR));
        self::assertSame(3, $uploaded[1]['evidence']['packages_not_checked']);
        self::assertSame('incomplete', $uploaded[1]['evidence']['status']);
        // An advisory names its package in the upload, as it always has.
        self::assertSame('vendor/pkg', $uploaded[0]['evidence']['package']);
    }

    public function testUsernamesARealCheckReportsLocallyAreAbsentFromThePayload(): void
    {
        $session = new ScanSession();
        $session->setIncludeUsernames(true);

        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn(new StubUserCollection([
            new DataObject([
                'username' => self::SENTINEL,
                'is_active' => 1,
                'logdate' => gmdate('Y-m-d H:i:s', self::NOW_TS - (200 * 86400)),
            ]),
        ]));

        $findings = (new AdminUserInventoryCheck($factory, $this->clock(), $session))->run();

        self::assertStringContainsString(
            self::SENTINEL,
            json_encode($findings, JSON_THROW_ON_ERROR),
            'With include-usernames on, IC-011 reports the username in the local findings'
        );

        $payload = $this->builder()->build($findings);

        $this->assertNothingDerivedFromTheSentinel($payload);
        self::assertSame(1, $payload['findings'][0]['evidence']['stale_count']);
        self::assertTrue(UploadPiiGuard::isClean($payload));
    }

    public function testTheAdminAuditUploadsCountsAndFlagsOnly(): void
    {
        // Real IC-014, every sub-finding firing, include-usernames on:
        // the worst case for what the local findings contain.
        $session = new ScanSession();
        $session->setIncludeUsernames(true);

        $findings = (new RecentActionsCheck(
            $this->adminUsers(),
            $this->adminTables(),
            $this->businessHours('9', '17'),
            $this->clock(),
            $session
        ))->run();

        $local = json_encode($findings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        self::assertCount(5, $findings, 'Expected all five IC-014 sub-findings: ' . $local);
        // Local report unchanged: usernames, their hashes and the login
        // IP prefix are all there.
        self::assertStringContainsString(self::SENTINEL, $local);
        self::assertStringContainsString(substr(hash('sha256', self::SENTINEL), 0, 16), $local);
        self::assertStringContainsString('203.0.113.0/24', $local);

        $payload = $this->builder()->build($findings);

        $this->assertNothingDerivedFromTheSentinel($payload);
        self::assertTrue(UploadPiiGuard::isClean($payload));

        $uploaded = [];
        foreach ($payload['findings'] as $finding) {
            $uploaded[$finding['check_id']] = $finding['evidence'];
            // The title carries the count, so the finding stays usable.
            self::assertMatchesRegularExpression('/\b1\b/', $finding['title']);
        }
        self::assertSame(
            [
                'IC-014.new-admin' => ['count' => 1, 'lookback_seconds' => 86400],
                'IC-014.role-change' => ['count' => 1, 'lookback_seconds' => 86400],
                'IC-014.password-reset' => ['count' => 1, 'lookback_seconds' => 86400],
                'IC-014.login-ips' => ['count' => 1, 'lookback_seconds' => 86400],
                'IC-014.off-hours' => [
                    'count' => 1,
                    'lookback_seconds' => 86400,
                    'business_hours_start' => 9,
                    'business_hours_end' => 17,
                ],
            ],
            $uploaded
        );
    }

    /**
     * Fail if the serialised payload contains the planted username, the
     * planted login address or its prefix, or a common derivation of
     * the username (hex digests and their 16-character prefixes,
     * base64, reversed, CRC32).
     *
     * @param array<string,mixed> $payload
     */
    private function assertNothingDerivedFromTheSentinel(array $payload): void
    {
        $serialised = json_encode($payload, JSON_THROW_ON_ERROR);

        $forbidden = [
            'the username' => self::SENTINEL,
            'the username upper-cased' => strtoupper(self::SENTINEL),
            'the username reversed' => strrev(self::SENTINEL),
            'base64 of the username' => base64_encode(self::SENTINEL),
            'sha256 prefix' => substr(hash('sha256', self::SENTINEL), 0, 16),
            'sha1 prefix' => substr(hash('sha1', self::SENTINEL), 0, 16),
            'md5 prefix' => substr(hash('md5', self::SENTINEL), 0, 16),
            'crc32 (hex)' => hash('crc32b', self::SENTINEL),
            'crc32 (decimal)' => (string) crc32(self::SENTINEL),
            'the login address' => self::SENTINEL_IP,
            'the login address prefix' => '203.0.113.',
        ];
        foreach ($forbidden as $label => $needle) {
            self::assertStringNotContainsStringIgnoringCase(
                $needle,
                $serialised,
                sprintf('The upload payload contains %s', $label)
            );
        }
    }

    /**
     * Every quoted string literal in a check's source whose name is
     * username-shaped by the guard's own rule. Broader than the
     * evidence keys alone (it also sees column names passed to
     * `getData()`), which only makes the test stricter.
     *
     * @return list<string>
     */
    private function usernameShapedLiteralsInCheckSources(): array
    {
        $found = [];
        foreach ($this->checkSources() as $source) {
            preg_match_all('/([\'"])([A-Za-z0-9_.-]+)\1/', $source, $matches);
            foreach ($matches[2] as $literal) {
                if (UploadPiiGuard::isUsernameKey($literal)) {
                    $found[strtolower($literal)] = true;
                }
            }
        }

        $keys = array_keys($found);
        sort($keys);

        return $keys;
    }

    /**
     * Source of every check class, keyed by its path relative to
     * `Check/`. The upload path itself is the guard, not a check.
     *
     * @return array<string,string>
     */
    private function checkSources(): array
    {
        // realpath(): MODULE_ROOT is `<this dir>/../../../..`, so the raw
        // path of every file would itself contain `/Check/Upload/`.
        $checkDir = realpath(self::MODULE_ROOT . '/Check');
        self::assertIsString($checkDir, 'Check/ directory not found');
        $checkDir = str_replace('\\', '/', $checkDir);

        $sources = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($checkDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = ltrim(substr($path, strlen($checkDir)), '/');
            if (!str_ends_with($relative, '.php') || str_starts_with($relative, 'Upload/')) {
                continue;
            }
            $sources[$relative] = (string) file_get_contents($path);
        }

        self::assertGreaterThan(20, count($sources), 'The source scan read too few check files to mean anything.');

        return $sources;
    }

    private function clock(): DateTime
    {
        $clock = $this->createMock(DateTime::class);
        $clock->method('gmtTimestamp')->willReturn(self::NOW_TS);

        return $clock;
    }

    /**
     * Two admin rows: one created an hour ago (new admin), one created
     * long ago and modified an hour ago (role-change proxy).
     */
    private function adminUsers(): CollectionFactory
    {
        $hourAgo = gmdate('Y-m-d H:i:s', self::NOW_TS - 3600);
        $longAgo = gmdate('Y-m-d H:i:s', self::NOW_TS - (400 * 86400));
        $rows = [
            new DataObject(['username' => self::SENTINEL, 'created' => $hourAgo, 'modified' => $hourAgo]),
            new DataObject(['username' => self::SENTINEL, 'created' => $longAgo, 'modified' => $hourAgo]),
        ];

        $factory = $this->createMock(CollectionFactory::class);
        // A fresh collection per call: the check filters it in place.
        $factory->method('create')->willReturnCallback(
            static fn(): StubUserCollection => new StubUserCollection($rows)
        );

        return $factory;
    }

    /**
     * `admin_passwords` and `admin_user_session` rows for the same
     * admin: one password reset, one login at 03:00 UTC (outside a
     * 9-17 window) from the planted address.
     */
    private function adminTables(): ResourceConnection
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('joinLeft')->willReturnSelf();
        $select->method('where')->willReturnSelf();

        $offHoursLogin = gmdate('Y-m-d', self::NOW_TS) . ' 03:00:00';

        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        // Used by the password-reset and the off-hours detectors; one
        // row shape serves both.
        $adapter->method('fetchAll')->willReturn([[
            'user_id' => 5,
            'username' => self::SENTINEL,
            'last_updated' => self::NOW_TS - 3600,
            'updated_at' => $offHoursLogin,
        ]]);
        $adapter->method('fetchCol')->willReturn([self::SENTINEL_IP]);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }

    private function businessHours(string $start, string $end): ScopeConfigInterface
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            static fn(string $path): ?string => match ($path) {
                RecentActionsCheck::CONFIG_BUSINESS_HOURS_START => $start,
                RecentActionsCheck::CONFIG_BUSINESS_HOURS_END => $end,
                default => null,
            }
        );

        return $config;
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
            $this->createConfiguredMock(ModuleVersion::class, ['get' => 'test-module-version']),
            $this->createMock(StorefrontStore::class)
        );
    }
}

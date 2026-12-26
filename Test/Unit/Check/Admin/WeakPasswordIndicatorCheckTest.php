<?php

/**
 * IronCart_Scan — IC-013 unit tests.
 *
 * The date of the last change comes from `admin_passwords.last_updated`
 * (#240); `admin_user` has no `password_changed` column.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Admin;

use IronCart\Scan\Check\Admin\WeakPasswordIndicatorCheck;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Admin\Fixture\StubUserCollection;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class WeakPasswordIndicatorCheckTest extends TestCase
{
    private const NOW_TS = 1747000000;

    public function testRecentRotationsEmitNoFinding(): void
    {
        $check = $this->check(
            [$this->user(1, 'alice'), $this->user(2, 'bob')],
            [$this->historyRow(1, daysAgo: 10), $this->historyRow(2, daysAgo: 90)]
        );

        $this->assertSame([], $check->run());
    }

    public function testStalePasswordsAreFlaggedMedium(): void
    {
        $check = $this->check(
            [$this->user(1, 'alice'), $this->user(2, 'stale1'), $this->user(3, 'stale2')],
            [
                $this->historyRow(1, daysAgo: 10),
                $this->historyRow(2, daysAgo: 200),
                $this->historyRow(3, daysAgo: 365),
            ]
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame('IC-013', $findings[0]['id']);
        $this->assertSame(Severity::MEDIUM, $findings[0]['severity']);
        $this->assertSame(2, $findings[0]['evidence']['stale_count']);
        $this->assertSame(3, $findings[0]['evidence']['total_active']);
        $this->assertSame(180, $findings[0]['evidence']['threshold_days']);
        $this->assertSame(2, $findings[0]['evidence']['stale_from_change_history']);
        $this->assertSame(0, $findings[0]['evidence']['stale_from_account_age']);
        $this->assertArrayNotHasKey('usernames', $findings[0]['evidence']);
    }

    public function testNewestHistoryRowWinsWhateverTheRowOrder(): void
    {
        // Three changes for one user; the newest is recent, so not stale.
        $check = $this->check(
            [$this->user(1, 'alice')],
            [
                $this->historyRow(1, daysAgo: 400),
                $this->historyRow(1, daysAgo: 5),
                $this->historyRow(1, daysAgo: 250),
            ]
        );

        $this->assertSame([], $check->run());
    }

    public function testOldAccountWithRecentChangeIsNotStale(): void
    {
        // The reported defect (#240): with no `password_changed` column the
        // check measured account age. A three-year-old account whose
        // password changed last week is fine.
        $check = $this->check(
            [$this->user(1, 'veteran', createdDaysAgo: 1100)],
            [$this->historyRow(1, daysAgo: 7)]
        );

        $this->assertSame([], $check->run());
    }

    public function testAccountWithoutHistoryFallsBackToCreatedTimestamp(): void
    {
        $check = $this->check(
            [
                $this->user(1, 'old-no-history', createdDaysAgo: 400),
                $this->user(2, 'new-no-history', createdDaysAgo: 20),
            ],
            []
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(1, $findings[0]['evidence']['stale_count']);
        $this->assertSame(0, $findings[0]['evidence']['stale_from_change_history']);
        $this->assertSame(1, $findings[0]['evidence']['stale_from_account_age']);
    }

    public function testAccountWithNoUsableDateIsTreatedAsStale(): void
    {
        $user = new DataObject(['id' => 1, 'user_id' => 1, 'username' => 'undated', 'is_active' => 1]);

        $findings = $this->check([$user], [])->run();

        $this->assertCount(1, $findings);
        $this->assertSame(1, $findings[0]['evidence']['stale_from_account_age']);
    }

    public function testMalformedHistoryRowsAreIgnored(): void
    {
        $check = $this->check(
            [$this->user(1, 'alice', createdDaysAgo: 30)],
            [
                ['user_id' => 1, 'last_updated' => null],
                ['user_id' => 'x', 'last_updated' => self::NOW_TS],
                ['last_updated' => self::NOW_TS],
            ]
        );

        // No usable row, so the 30-day-old creation date decides.
        $this->assertSame([], $check->run());
    }

    public function testUnreadableHistoryIsReportedAsNotChecked(): void
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willThrowException(new RuntimeException('connection refused'));

        $check = new WeakPasswordIndicatorCheck(
            $this->factory([$this->user(1, 'alice', createdDaysAgo: 400)]),
            $this->clock(),
            new ScanSession(),
            $resource,
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame('IC-013', $findings[0]['id']);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('history_unavailable', $findings[0]['evidence']['status']);
    }

    public function testOnlyNonSecretColumnsAreRequested(): void
    {
        $select = $this->createMock(Select::class);
        $select->expects($this->once())
            ->method('from')
            ->with('admin_passwords', ['user_id', 'last_updated'])
            ->willReturnSelf();

        $check = new WeakPasswordIndicatorCheck(
            $this->factory([$this->user(1, 'alice')]),
            $this->clock(),
            new ScanSession(),
            $this->resource($select, [$this->historyRow(1, daysAgo: 1)]),
        );

        $this->assertSame([], $check->run());
    }

    public function testUsernamesIncludedOnlyWhenOptedIn(): void
    {
        $session = new ScanSession();
        $session->setIncludeUsernames(true);

        $check = $this->check(
            [$this->user(1, 'fresh'), $this->user(2, 'stale')],
            [$this->historyRow(1, daysAgo: 3), $this->historyRow(2, daysAgo: 300)],
            $session
        );

        $findings = $check->run();

        $this->assertSame(['stale'], $findings[0]['evidence']['usernames']);
    }

    public function testEvidenceContainsNoPasswordMaterial(): void
    {
        $session = new ScanSession();
        $session->setIncludeUsernames(true);

        $check = $this->check(
            [$this->user(1, 'victim')],
            [$this->historyRow(1, daysAgo: 365) + ['password_hash' => 'should-never-surface']],
            $session
        );

        $findings = $check->run();
        $evidence = $findings[0]['evidence'];

        // The IronCartM2 v0 invariant: no password material of any kind.
        $serialised = json_encode($evidence);
        $this->assertNotFalse($serialised);
        $this->assertStringNotContainsString('password', strtolower($serialised));
        $this->assertStringNotContainsString('hash', strtolower($serialised));
        $this->assertStringNotContainsString('should-never-surface', $serialised);
    }

    /**
     * @param list<DataObject>           $users
     * @param list<array<string, mixed>> $historyRows rows of `admin_passwords`
     */
    private function check(array $users, array $historyRows, ?ScanSession $session = null): WeakPasswordIndicatorCheck
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();

        return new WeakPasswordIndicatorCheck(
            $this->factory($users),
            $this->clock(),
            $session ?? new ScanSession(),
            $this->resource($select, $historyRows),
        );
    }

    /**
     * @param list<array<string, mixed>> $historyRows
     */
    private function resource(Select $select, array $historyRows): ResourceConnection
    {
        $adapter = $this->createMock(AdapterInterface::class);
        $adapter->method('select')->willReturn($select);
        $adapter->method('fetchAll')->willReturn($historyRows);

        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($adapter);
        $resource->method('getTableName')->willReturnArgument(0);

        return $resource;
    }

    /**
     * @param list<DataObject> $rows
     */
    private function factory(array $rows): CollectionFactory
    {
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn(new StubUserCollection($rows));

        return $factory;
    }

    private function clock(): DateTime
    {
        $stub = $this->createMock(DateTime::class);
        $stub->method('gmtTimestamp')->willReturn(self::NOW_TS);

        return $stub;
    }

    private function user(int $id, string $username, int $createdDaysAgo = 1000): DataObject
    {
        // The stub DataObject resolves getId() from `id`; Magento's user
        // model resolves it from `user_id`. Carry both.
        return new DataObject([
            'id' => $id,
            'user_id' => $id,
            'username' => $username,
            'is_active' => 1,
            'created' => gmdate('Y-m-d H:i:s', self::NOW_TS - ($createdDaysAgo * 86400)),
        ]);
    }

    /**
     * @return array{user_id:int, last_updated:int}
     */
    private function historyRow(int $userId, int $daysAgo): array
    {
        return ['user_id' => $userId, 'last_updated' => self::NOW_TS - ($daysAgo * 86400)];
    }
}

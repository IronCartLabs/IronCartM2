<?php

/**
 * IronCart_Scan — IC-013: weak/default password indicators.
 *
 * The scanner cannot (and must not) read password hashes — that's an explicit
 * v0 invariant. What it can do is surface a proxy signal: active admin users
 * whose password has not changed in over 180 days. A long-lived password is
 * a strong correlate of weak/reused/default credentials in Magento estates,
 * and Adobe Commerce's own hardening guide lists rotation cadence as the
 * first lever.
 *
 * Where the date lives. `admin_user` has no `password_changed` column in
 * Magento 2.4.4 through 2.4.7. Magento records each admin password change as
 * a row in `admin_passwords` with a `last_updated` unix timestamp
 * (`Magento\User\Model\ResourceModel\User::trackPassword()`), so the newest
 * row per user is the date of the last change. The check selects `user_id`
 * and `last_updated` only; the `password_hash` column is never requested.
 *
 * Magento writes that history when a password is saved in the Admin (the
 * `admin_user_save_after` observer) and when an account is created or
 * updated from the CLI (`Magento\Setup\Model\AdminAccount`, used by
 * `setup:install` and `admin:user:create`). An account with no row at all,
 * for example one inserted by a script or carried over by a data migration,
 * falls back to `admin_user.created`: its password is at least as old as
 * the account. The evidence says how many flagged accounts rest on each
 * basis.
 *
 * No password material of any kind is read or emitted. Severity is medium.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Admin;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Report\Severity;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use Throwable;

/**
 * IC-013: long-lived admin passwords as a weak-credential proxy.
 */
class WeakPasswordIndicatorCheck implements CheckInterface
{
    public const ID = 'IC-013';

    public const STALE_THRESHOLD_DAYS = 180;

    private const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-013';

    public function __construct(
        private readonly CollectionFactory $userCollectionFactory,
        private readonly DateTime $dateTime,
        private readonly ScanSession $session,
        private readonly ResourceConnection $resource,
    ) {
    }

    public function run(): array
    {
        try {
            $lastChangeByUser = $this->lastChangeByUser();
        } catch (Throwable $e) {
            // Without the history table every account would be judged on
            // its creation date alone, which is account age, not rotation.
            return [[
                'id' => self::ID,
                'title' => 'Admin credential rotation not checked (change history could not be read)',
                'severity' => Severity::INFO,
                'evidence' => [
                    'status' => 'history_unavailable',
                    'error' => get_class($e),
                ],
                'remediation_url' => self::REMEDIATION_URL,
            ]];
        }

        $collection = $this->userCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);

        $now = $this->dateTime->gmtTimestamp();
        $thresholdSeconds = self::STALE_THRESHOLD_DAYS * 86400;
        $includeUsernames = $this->session->includeUsernames();

        $usernames = [];
        $staleFromHistory = 0;
        $staleFromAccountAge = 0;
        $totalActive = 0;

        /** @var \Magento\User\Model\User $user */
        foreach ($collection as $user) {
            $totalActive++;

            $changedTs = $lastChangeByUser[(int) $user->getId()] ?? null;
            $fromHistory = $changedTs !== null;

            if (!$fromHistory) {
                $created = $user->getData('created');
                $createdTs = is_string($created) && $created !== '' ? strtotime($created) : false;
                $changedTs = $createdTs === false ? null : $createdTs;
            }

            // No usable date at all is treated as stale, as before.
            if ($changedTs !== null && ($now - $changedTs) <= $thresholdSeconds) {
                continue;
            }

            if ($fromHistory) {
                $staleFromHistory++;
            } else {
                $staleFromAccountAge++;
            }

            if ($includeUsernames) {
                $username = $user->getData('username');
                if (is_string($username) && $username !== '') {
                    $usernames[] = $username;
                }
            }
        }

        $staleCount = $staleFromHistory + $staleFromAccountAge;
        if ($staleCount === 0) {
            return [];
        }

        $evidence = [
            'stale_count' => $staleCount,
            'total_active' => $totalActive,
            'threshold_days' => self::STALE_THRESHOLD_DAYS,
            'stale_from_change_history' => $staleFromHistory,
            'stale_from_account_age' => $staleFromAccountAge,
        ];
        if ($includeUsernames) {
            $evidence['usernames'] = $usernames;
        }

        return [[
            'id' => self::ID,
            'title' => sprintf(
                '%d active admin user(s) have not rotated their password in over %d days',
                $staleCount,
                self::STALE_THRESHOLD_DAYS
            ),
            'severity' => Severity::MEDIUM,
            'evidence' => $evidence,
            'remediation_url' => self::REMEDIATION_URL,
        ]];
    }

    /**
     * Newest `admin_passwords.last_updated` per admin user id.
     *
     * Uses the framework Select builder — no raw SQL — and asks for the two
     * non-secret columns only. The newest row is picked in PHP; the table
     * holds a handful of rows per admin.
     *
     * @return array<int, int> user id => unix timestamp of the last change
     */
    private function lastChangeByUser(): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('admin_passwords'), ['user_id', 'last_updated']);

        $latest = [];
        foreach ($connection->fetchAll($select) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowUserId = $row['user_id'] ?? null;
            $rowUpdated = $row['last_updated'] ?? null;
            if (!is_numeric($rowUserId) || !is_numeric($rowUpdated)) {
                continue;
            }
            $userId = (int) $rowUserId;
            $updated = (int) $rowUpdated;
            if ($updated > ($latest[$userId] ?? 0)) {
                $latest[$userId] = $updated;
            }
        }

        return $latest;
    }
}

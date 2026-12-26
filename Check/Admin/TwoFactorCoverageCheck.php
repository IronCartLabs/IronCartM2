<?php

/**
 * IronCart_Scan — IC-012: 2FA coverage.
 *
 * Reports the share of active admin users with 2FA configured. Magento 2.4+
 * ships the `Magento_TwoFactorAuth` module enabled, but per-user enrolment
 * is enforced at first login — so a store can have the module on while half
 * its admins have never configured a provider.
 *
 * Where enrolment lives. `admin_user` has no 2FA column in Magento 2.4.4
 * through 2.4.7. `Magento_TwoFactorAuth` keeps per-user state in
 * `tfa_user_config`, and the "provider activated" flag sits inside the
 * `encoded_config` column, which is encrypted and also holds the user's TOTP
 * secret. This check therefore does not read the table. It asks the module's
 * own service contract, `Magento\TwoFactorAuth\Api\TfaInterface`:
 *
 *   - `getForcedProviders()` — the providers the store requires
 *     (`twofactorauth/general/force_providers`);
 *   - `getProvidersToActivate($userId)` — the required providers this user
 *     has not activated yet.
 *
 * A user is enrolled when the store requires at least one provider and the
 * user has none left to activate. That is the same test Magento applies
 * before letting an admin past the 2FA gate. No secret passes through this
 * class.
 *
 * `Magento_TwoFactorAuth` is optional (it can be disabled, and has to be for
 * Adobe IMS admin login), so the service is resolved by name through the
 * injected object manager, and only when the module is enabled. When it is
 * not, or the service cannot be used, the check reports "not checked" at
 * `info` instead of guessing.
 *
 * Severity ladder:
 *   - `critical` when coverage is below 100%, **and** at least one of the
 *     unenrolled accounts has any admin role assigned (i.e. privileged).
 *   - `high` when only unprivileged (no-role) accounts lack 2FA.
 *   - no finding emitted when coverage is 100% (the all-clear case).
 *
 * Username inclusion is gated on `--include-usernames` per the IronCartM2
 * PII policy.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Check\Admin;

use IronCart\Scan\Check\CheckInterface;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Report\Severity;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use Throwable;

/**
 * IC-012: 2FA coverage for active admin users.
 */
class TwoFactorCoverageCheck implements CheckInterface
{
    public const ID = 'IC-012';

    public const TFA_MODULE = 'Magento_TwoFactorAuth';

    /**
     * FQCN of the TwoFactorAuth service contract. Kept as a string so DI
     * compilation never has to resolve a class from an optional module.
     */
    public const TFA_SERVICE = 'Magento\\TwoFactorAuth\\Api\\TfaInterface';

    private const REMEDIATION_URL = 'https://ironcart.dev/docs/checks/IC-012';

    public function __construct(
        private readonly CollectionFactory $userCollectionFactory,
        private readonly ScanSession $session,
        private readonly ModuleListInterface $moduleList,
        private readonly ObjectManagerInterface $objectManager,
    ) {
    }

    public function run(): array
    {
        if (!$this->moduleList->has(self::TFA_MODULE)) {
            return [$this->notChecked(
                '2FA coverage not checked (Magento_TwoFactorAuth is not enabled)',
                'tfa_module_disabled'
            )];
        }

        try {
            $tfa = $this->objectManager->get(self::TFA_SERVICE);
            if (
                !is_object($tfa)
                || !method_exists($tfa, 'getForcedProviders')
                || !method_exists($tfa, 'getProvidersToActivate')
            ) {
                return [$this->notChecked(
                    '2FA coverage not checked (Magento_TwoFactorAuth service is not usable)',
                    'tfa_service_unavailable'
                )];
            }

            return $this->evaluate($tfa);
        } catch (Throwable $e) {
            return [$this->notChecked(
                '2FA coverage not checked (Magento_TwoFactorAuth lookup failed)',
                'tfa_lookup_failed',
                ['error' => get_class($e)]
            )];
        }
    }

    /**
     * @param object $tfa Instance of the TwoFactorAuth service contract.
     * @return list<array<string, mixed>>
     */
    private function evaluate(object $tfa): array
    {
        $forcedProviders = $tfa->getForcedProviders();
        $forcedProviderCount = is_countable($forcedProviders) ? count($forcedProviders) : 0;

        $collection = $this->userCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);

        $includeUsernames = $this->session->includeUsernames();

        $total = 0;
        $enrolled = 0;
        $unenrolledPrivileged = [];
        $unenrolledUnprivileged = [];

        /** @var \Magento\User\Model\User $user */
        foreach ($collection as $user) {
            $total++;

            $userId = (int) $user->getId();
            $username = (string) ($user->getData('username') ?? '');

            // With no required provider nobody can be enrolled, whatever is
            // left over in tfa_user_config.
            if ($forcedProviderCount > 0 && $tfa->getProvidersToActivate($userId) === []) {
                $enrolled++;
                continue;
            }

            $record = [
                'user_id' => $userId,
            ];
            if ($includeUsernames && $username !== '') {
                $record['username'] = $username;
            }

            if ($this->userIsPrivileged($user)) {
                $unenrolledPrivileged[] = $record;
            } else {
                $unenrolledUnprivileged[] = $record;
            }
        }

        if ($total === 0) {
            return [];
        }

        $unenrolled = $total - $enrolled;
        if ($unenrolled === 0) {
            return [];
        }

        $privilegedGap = count($unenrolledPrivileged) > 0;
        $severity = $privilegedGap ? Severity::CRITICAL : Severity::HIGH;

        return [[
            'id' => self::ID,
            'title' => sprintf(
                '2FA not configured for %d of %d active admin user(s)',
                $unenrolled,
                $total
            ),
            'severity' => $severity,
            'evidence' => [
                'total_active' => $total,
                'enrolled' => $enrolled,
                'unenrolled' => $unenrolled,
                'coverage_pct' => (int) round(($enrolled / $total) * 100),
                'forced_provider_count' => $forcedProviderCount,
                'unenrolled_privileged' => $unenrolledPrivileged,
                'unenrolled_unprivileged' => $unenrolledUnprivileged,
            ],
            'remediation_url' => self::REMEDIATION_URL,
        ]];
    }

    /**
     * Build the `info` finding used when enrolment cannot be measured.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function notChecked(string $title, string $status, array $extra = []): array
    {
        return [
            'id' => self::ID,
            'title' => $title,
            'severity' => Severity::INFO,
            'evidence' => ['status' => $status] + $extra,
            'remediation_url' => self::REMEDIATION_URL,
        ];
    }

    /**
     * Treat any active admin user with at least one role assignment as
     * privileged. (Magento's admin user model exposes the joined role data
     * via `getRole()`; we fall back to the raw `role_id` column for tests
     * that do not stub the role lookup.)
     */
    private function userIsPrivileged(\Magento\Framework\DataObject $user): bool
    {
        if (method_exists($user, 'getRole')) {
            $role = $user->getRole();
            if (is_object($role) && method_exists($role, 'getId') && (int) $role->getId() > 0) {
                return true;
            }
        }

        $roleId = $user->getData('role_id');
        return is_numeric($roleId) && (int) $roleId > 0;
    }
}

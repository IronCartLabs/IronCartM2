<?php

/**
 * IronCart_Scan — IC-012 unit tests.
 *
 * Enrolment comes from the `Magento\TwoFactorAuth\Api\TfaInterface` service
 * contract (#240). The tests stand in for it with a duck-typed object that
 * exposes the two methods the check calls, with Magento's signatures.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Test\Unit\Check\Admin;

use IronCart\Scan\Check\Admin\TwoFactorCoverageCheck;
use IronCart\Scan\Check\ScanSession;
use IronCart\Scan\Report\Severity;
use IronCart\Scan\Test\Unit\Check\Admin\Fixture\StubUserCollection;
use Magento\Framework\DataObject;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class TwoFactorCoverageCheckTest extends TestCase
{
    public function testFullCoverageEmitsNoFinding(): void
    {
        $check = $this->check(
            [
                $this->user(1, 'alice', roleId: 1),
                $this->user(2, 'bob', roleId: 2),
            ],
            $this->tfa(forcedProviders: ['google'], pendingByUser: [])
        );

        $this->assertSame([], $check->run());
    }

    public function testUnenrolledPrivilegedUserIsCritical(): void
    {
        $check = $this->check(
            [
                $this->user(1, 'alice', roleId: 1),
                $this->user(2, 'bob', roleId: 1),
            ],
            $this->tfa(forcedProviders: ['google'], pendingByUser: [2 => ['google']])
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame('IC-012', $findings[0]['id']);
        $this->assertSame(Severity::CRITICAL, $findings[0]['severity']);
        $this->assertSame(2, $findings[0]['evidence']['total_active']);
        $this->assertSame(1, $findings[0]['evidence']['enrolled']);
        $this->assertSame(1, $findings[0]['evidence']['unenrolled']);
        $this->assertSame(50, $findings[0]['evidence']['coverage_pct']);
        $this->assertSame(1, $findings[0]['evidence']['forced_provider_count']);
        $this->assertSame([['user_id' => 2]], $findings[0]['evidence']['unenrolled_privileged']);
        $this->assertSame([], $findings[0]['evidence']['unenrolled_unprivileged']);
    }

    public function testUnprivilegedOnlyGapIsHigh(): void
    {
        $check = $this->check(
            [
                $this->user(1, 'alice', roleId: 1),
                $this->user(2, 'orphan', roleId: null),
            ],
            $this->tfa(forcedProviders: ['google'], pendingByUser: [2 => ['google']])
        );

        $findings = $check->run();

        $this->assertSame(Severity::HIGH, $findings[0]['severity']);
        $this->assertSame([], $findings[0]['evidence']['unenrolled_privileged']);
        $this->assertCount(1, $findings[0]['evidence']['unenrolled_unprivileged']);
    }

    public function testUserMissingOneOfTwoRequiredProvidersIsUnenrolled(): void
    {
        $check = $this->check(
            [$this->user(1, 'alice', roleId: 1)],
            $this->tfa(forcedProviders: ['google', 'duo_security'], pendingByUser: [1 => ['duo_security']])
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::CRITICAL, $findings[0]['severity']);
        $this->assertSame(0, $findings[0]['evidence']['enrolled']);
        $this->assertSame(2, $findings[0]['evidence']['forced_provider_count']);
    }

    public function testNoRequiredProviderMeansNobodyIsEnrolled(): void
    {
        // `twofactorauth/general/force_providers` is empty: the service
        // reports nothing left to activate, but nothing is enforced either.
        $check = $this->check(
            [
                $this->user(1, 'alice', roleId: 1),
                $this->user(2, 'bob', roleId: 1),
            ],
            $this->tfa(forcedProviders: [], pendingByUser: [])
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::CRITICAL, $findings[0]['severity']);
        $this->assertSame(0, $findings[0]['evidence']['enrolled']);
        $this->assertSame(2, $findings[0]['evidence']['unenrolled']);
        $this->assertSame(0, $findings[0]['evidence']['coverage_pct']);
        $this->assertSame(0, $findings[0]['evidence']['forced_provider_count']);
    }

    public function testNoActiveUsersEmitsNoFinding(): void
    {
        $check = $this->check([], $this->tfa(forcedProviders: ['google'], pendingByUser: []));

        $this->assertSame([], $check->run());
    }

    public function testDisabledTwoFactorModuleIsReportedAsNotChecked(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->expects($this->never())->method('get');

        $check = new TwoFactorCoverageCheck(
            $this->factory([$this->user(1, 'alice', roleId: 1)]),
            new ScanSession(),
            $this->moduleList(false),
            $objectManager,
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame('IC-012', $findings[0]['id']);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('tfa_module_disabled', $findings[0]['evidence']['status']);
    }

    public function testUnusableServiceIsReportedAsNotChecked(): void
    {
        $check = $this->check([$this->user(1, 'alice', roleId: 1)], new \stdClass());

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('tfa_service_unavailable', $findings[0]['evidence']['status']);
    }

    public function testServiceFailureIsReportedAsNotChecked(): void
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->willThrowException(new RuntimeException('no preference'));

        $check = new TwoFactorCoverageCheck(
            $this->factory([$this->user(1, 'alice', roleId: 1)]),
            new ScanSession(),
            $this->moduleList(true),
            $objectManager,
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(Severity::INFO, $findings[0]['severity']);
        $this->assertSame('tfa_lookup_failed', $findings[0]['evidence']['status']);
        $this->assertSame(RuntimeException::class, $findings[0]['evidence']['error']);
    }

    public function testUserRowColumnsAreNotAnEnrolmentSignal(): void
    {
        // The columns the check used to read do not exist on admin_user.
        // A stray value there must not count as enrolment.
        $user = new DataObject([
            'id' => 7,
            'user_id' => 7,
            'username' => 'legacy',
            'is_active' => 1,
            'role_id' => 1,
            'tfa_providers_codes' => '["google"]',
            'twofactorauth_provider_data' => 'authy:configured',
        ]);

        $check = $this->check(
            [$user],
            $this->tfa(forcedProviders: ['google'], pendingByUser: [7 => ['google']])
        );

        $findings = $check->run();

        $this->assertCount(1, $findings);
        $this->assertSame(1, $findings[0]['evidence']['unenrolled']);
    }

    public function testUsernamesOmittedByDefault(): void
    {
        $check = $this->check(
            [$this->user(2, 'bob', roleId: 1)],
            $this->tfa(forcedProviders: ['google'], pendingByUser: [2 => ['google']])
        );

        $findings = $check->run();

        foreach ($findings[0]['evidence']['unenrolled_privileged'] as $record) {
            $this->assertArrayNotHasKey('username', $record);
        }
    }

    public function testUsernamesIncludedWhenOptedIn(): void
    {
        $session = new ScanSession();
        $session->setIncludeUsernames(true);

        $check = $this->check(
            [$this->user(2, 'bob', roleId: 1)],
            $this->tfa(forcedProviders: ['google'], pendingByUser: [2 => ['google']]),
            $session
        );

        $findings = $check->run();

        $this->assertSame('bob', $findings[0]['evidence']['unenrolled_privileged'][0]['username']);
    }

    /**
     * @param list<DataObject> $rows
     */
    private function check(array $rows, object $tfa, ?ScanSession $session = null): TwoFactorCoverageCheck
    {
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')
            ->with(TwoFactorCoverageCheck::TFA_SERVICE)
            ->willReturn($tfa);

        return new TwoFactorCoverageCheck(
            $this->factory($rows),
            $session ?? new ScanSession(),
            $this->moduleList(true),
            $objectManager,
        );
    }

    /**
     * Duck-typed stand-in for `Magento\TwoFactorAuth\Api\TfaInterface`.
     *
     * @param list<string>             $forcedProviders
     * @param array<int, list<string>> $pendingByUser   providers each user still has to activate
     */
    private function tfa(array $forcedProviders, array $pendingByUser): object
    {
        return new class ($forcedProviders, $pendingByUser) {
            /**
             * @param list<string>             $forcedProviders
             * @param array<int, list<string>> $pendingByUser
             */
            public function __construct(
                private readonly array $forcedProviders,
                private readonly array $pendingByUser
            ) {
            }

            /**
             * @return list<string>
             */
            public function getForcedProviders(): array
            {
                return $this->forcedProviders;
            }

            /**
             * @return list<string>
             */
            public function getProvidersToActivate(int $userId): array
            {
                return $this->pendingByUser[$userId] ?? [];
            }
        };
    }

    private function moduleList(bool $tfaEnabled): ModuleListInterface
    {
        $moduleList = $this->createMock(ModuleListInterface::class);
        $moduleList->method('has')->willReturnCallback(
            static fn (string $name): bool => $name === TwoFactorCoverageCheck::TFA_MODULE && $tfaEnabled
        );

        return $moduleList;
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

    private function user(int $id, string $username, ?int $roleId): DataObject
    {
        // The stub DataObject resolves getId() from `id`; Magento's user
        // model resolves it from `user_id`. Carry both.
        return new DataObject([
            'id' => $id,
            'user_id' => $id,
            'username' => $username,
            'is_active' => 1,
            'role_id' => $roleId,
        ]);
    }
}

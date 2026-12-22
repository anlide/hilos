<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Auth\WebAuthn\PasskeyAlgorithm;
use Hilos\Database\Database;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\View\Collection\Users;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Database\View\Item\Identity;
use Hilos\Database\View\Item\LegalAcceptance;
use Hilos\Database\View\Item\NotificationPreference;
use Hilos\Database\View\Item\PasskeyCredential;
use Hilos\Database\View\Item\PushSubscription;
use Hilos\Database\View\Item\SecondFactor;
use Hilos\Database\View\Item\SecondFactorBackupCode;
use Hilos\Database\View\Item\SecondFactorReset;
use Hilos\Hilos;
use Hilos\Legal\LegalDocument;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemory;

final class UserProfileMemoryIntegrationTest extends HilosSessionIntegrationTestCase
{
    /** A missing required row refuses each attempt before the agent can read dependent data. */
    public function testMissingPersonRefusesAfterOneSelectOnEveryAttempt(): void
    {
        $existingUserId = 41;
        $missingUserId = 42;
        Database::sqlRun('INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, ?)', [$existingUserId, 'Fixture person']);
        $missingRowMessage = (new ItemNotFoundException(Users::class, $missingUserId))->getMessage();

        $existingAgent = new ProfileMemoryIntegrationUserAgent((string)$existingUserId);
        $before = self::selectCount();
        $existingAgent->onStart();
        self::assertSame(3, self::selectCount() - $before, 'Startup reads merge finishing, open receipts and trust debt');

        $before = self::selectCount();
        $hasWorkInFlight = $existingAgent->hasWorkInFlight();
        self::assertSame(0, self::selectCount() - $before, 'Checking idle needs no SELECT');
        self::assertFalse($hasWorkInFlight);

        $missingAgent = new ProfileMemoryIntegrationUserAgent((string)$missingUserId);
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $before = self::selectCount();
            try {
                $missingAgent->readProfileMemory();
                self::fail('The required person row is missing');
            } catch (ItemNotFoundException $failure) {
                self::assertSame(1, self::selectCount() - $before, "Only the required person lookup runs on attempt {$attempt}");
                self::assertSame($missingRowMessage, $failure->getMessage());
            }
        }
    }

    /** A partial ORM cache still yields a complete set, and each set costs one SELECT on first use. */
    public function testProfileReadsCompleteSignInMethodsAndCredentialsOnDemand(): void
    {
        $stubs = dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/';
        Database::sqlRun(file_get_contents($stubs . 'create_hilos_passkey_credential.sql'));
        try {
            $userA = 41;
            $userB = 42;
            $passwordId = self::seedProfileIdentity($userA, IdentityType::PASSWORD, 'first@example.test');
            $passkeyIdentityId = self::seedProfileIdentity($userA, IdentityType::PASSKEY, 'profile-passkey-id');
            $magicLinkId = self::seedProfileIdentity($userB, IdentityType::MAGIC_LINK, 'second@example.test');
            $label = 'Desk key';
            Database::sql(
                'INSERT INTO `hilos_passkey_credential` '
                . '(`identity_id`, `user_id`, `credential_id`, `public_key`, `algorithm`, `user_handle`, `label`, `created_at`) '
                . "VALUES (?, ?, 'profile-passkey-id', 'PUBLIC_KEY', ?, 'fixture-user-handle', ?, 1735689600000)",
                [$passkeyIdentityId, $userA, PasskeyAlgorithm::Es256->value, $label],
            );
            $credentialId = Database::lastInsertId();
            $warmIdentity = Hilos::$db->identities[$passwordId];

            $agentA = new ProfileMemoryIntegrationUserAgent((string)$userA);
            $agentB = new ProfileMemoryIntegrationUserAgent((string)$userB);
            $profileA = self::readWithSelects(1, $agentA->readProfileMemory(...));
            $identitiesA = self::readWithSelects(1, $profileA->identities(...));
            $profileB = self::readWithSelects(1, $agentB->readProfileMemory(...));
            self::assertSame([], self::readWithSelects(1, $profileB->passkeyCredentials(...)));
            $credentialsA = self::readWithSelects(1, $profileA->passkeyCredentials(...));
            self::assertSame($identitiesA, self::readWithSelects(0, $profileA->identities(...)));
            $identitiesB = self::readWithSelects(1, $profileB->identities(...));
            self::assertSame($identitiesB, self::readWithSelects(0, $profileB->identities(...)));
            self::assertSame([], self::readWithSelects(0, $profileB->passkeyCredentials(...)));
            self::assertSame($credentialsA, self::readWithSelects(0, $profileA->passkeyCredentials(...)));
            self::assertSame($profileA, self::readWithSelects(0, $agentA->readProfileMemory(...)));
            self::assertSame($profileB, self::readWithSelects(0, $agentB->readProfileMemory(...)));

            self::assertSame($userA, $profileA->user()->id);
            self::assertSame($userB, $profileB->user()->id);
            self::assertContains($warmIdentity, $identitiesA);
            $identityRowsA = array_map(static fn (Identity $row): array => [$row->id, $row->userId, $row->type], $identitiesA);
            sort($identityRowsA);
            self::assertSame([
                [$passwordId, $userA, IdentityType::PASSWORD],
                [$passkeyIdentityId, $userA, IdentityType::PASSKEY],
            ], $identityRowsA);
            self::assertSame(
                [[$magicLinkId, $userB, IdentityType::MAGIC_LINK]],
                array_map(static fn (Identity $row): array => [$row->id, $row->userId, $row->type], $identitiesB),
            );
            self::assertSame(
                [[$credentialId, $userA, $passkeyIdentityId, $label]],
                array_map(static fn (PasskeyCredential $row): array => [$row->id, $row->userId, $row->identityId, $row->label], $credentialsA),
            );
        } finally {
            Database::sqlRun(file_get_contents($stubs . 'create_hilos_passkey_credential_down.sql'));
        }
    }

    /** Measures complete second-factor data and request histories, including absent and closed records. */
    public function testProfileReadsCompleteSecondFactorDataOnDemand(): void
    {
        $userA = 41;
        $userB = 42;
        self::seedIdentity($userA, IdentityType::PASSWORD, 'first@example.test');
        self::seedIdentity($userB, IdentityType::PASSWORD, 'second@example.test');
        $createdAt = 1735689600000;
        $confirmedAt = 1735689601000;
        $usedAt = 1735689602000;
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor` (`id`, `user_id`, `label`, `secret`, `created_at`, `confirmed_at`) '
            . 'VALUES (11, ?, ?, ?, ?, ?), (12, ?, ?, ?, ?, NULL), (13, ?, ?, ?, ?, ?)',
            [
                $userA, 'Phone', 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $createdAt, $confirmedAt,
                $userA, 'New tablet', 'MFRGGZDFMZTWQ2LK', $usedAt,
                $userB, 'Desk phone', 'ONSWG4TFOQ', $createdAt, $confirmedAt,
            ],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor_backup_code` (`id`, `user_id`, `code`, `created_at`, `used_at`) '
            . 'VALUES (21, ?, ?, ?, ?), (22, ?, ?, ?, NULL)',
            [$userA, 'abcdefghjk', $confirmedAt, $usedAt, $userA, 'bcdefghjkm', $confirmedAt],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor_setting` (`user_id`, `reset_wait_days`, `updated_at`) VALUES (?, ?, ?)',
            [$userB, 10, $createdAt],
        );
        $earlierRequestedAt = 1735516800000;
        $earlierNotifiedAt = 1735516801000;
        $earlierEffectiveAt = 1735603200000;
        $canceledAt = 1735516802000;
        $completedAt = 1735603201000;
        $requestedAt = 1735689603000;
        $notifiedAt = 1735689604000;
        $effectiveAt = 1735776003000;
        Database::sqlRun(
            'INSERT INTO `hilos_second_factor_reset` '
            . '(`id`, `user_id`, `requested_at`, `effective_at`, `notified_at`, `canceled_at`, `completed_at`) '
            . 'VALUES (31, ?, ?, ?, ?, ?, NULL), (32, ?, ?, ?, ?, NULL, NULL), (33, ?, ?, ?, ?, NULL, ?)',
            [
                $userA, $earlierRequestedAt, $earlierEffectiveAt, $earlierNotifiedAt, $canceledAt,
                $userA, $requestedAt, $effectiveAt, $notifiedAt,
                $userB, $earlierRequestedAt, $earlierEffectiveAt, $earlierNotifiedAt, $completedAt,
            ],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_account_deletion` (`id`, `user_id`, `requested_at`, `effective_at`, `canceled_at`) '
            . 'VALUES (41, ?, ?, ?, ?), (42, ?, ?, ?, NULL)',
            [$userA, $earlierRequestedAt, $earlierEffectiveAt, $canceledAt, $userA, $requestedAt, $effectiveAt],
        );
        $warmFactor = Hilos::$db->secondFactors[12];
        $warmReset = Hilos::$db->secondFactorResets[32];
        $warmDeletion = Hilos::$db->accountDeletions[42];

        $agentA = new ProfileMemoryIntegrationUserAgent((string)$userA);
        $agentB = new ProfileMemoryIntegrationUserAgent((string)$userB);
        $profileA = self::readWithSelects(1, $agentA->readProfileMemory(...));
        $profileB = self::readWithSelects(1, $agentB->readProfileMemory(...));
        $factorsA = self::readWithSelects(1, $profileA->secondFactors(...));
        $codesA = self::readWithSelects(1, $profileA->secondFactorBackupCodes(...));
        self::assertNull(self::readWithSelects(1, $profileA->secondFactorSettings(...)));
        $settingsB = self::readWithSelects(1, $profileB->secondFactorSettings(...));
        $factorsB = self::readWithSelects(1, $profileB->secondFactors(...));
        self::assertSame([], self::readWithSelects(1, $profileB->secondFactorBackupCodes(...)));
        $resetsA = self::readWithSelects(1, $profileA->secondFactorResets(...));
        self::assertSame([], self::readWithSelects(1, $profileB->accountDeletions(...)));
        $deletionsA = self::readWithSelects(1, $profileA->accountDeletions(...));
        $resetsB = self::readWithSelects(1, $profileB->secondFactorResets(...));

        self::assertSame($factorsA, self::readWithSelects(0, $profileA->secondFactors(...)));
        self::assertSame($codesA, self::readWithSelects(0, $profileA->secondFactorBackupCodes(...)));
        self::assertNull(self::readWithSelects(0, $profileA->secondFactorSettings(...)));
        self::assertSame($settingsB, self::readWithSelects(0, $profileB->secondFactorSettings(...)));
        self::assertSame($factorsB, self::readWithSelects(0, $profileB->secondFactors(...)));
        self::assertSame([], self::readWithSelects(0, $profileB->secondFactorBackupCodes(...)));
        self::assertSame($resetsA, self::readWithSelects(0, $profileA->secondFactorResets(...)));
        self::assertSame($resetsB, self::readWithSelects(0, $profileB->secondFactorResets(...)));
        self::assertSame($deletionsA, self::readWithSelects(0, $profileA->accountDeletions(...)));
        self::assertSame([], self::readWithSelects(0, $profileB->accountDeletions(...)));
        self::assertSame($profileA, self::readWithSelects(0, $agentA->readProfileMemory(...)));
        self::assertSame($profileB, self::readWithSelects(0, $agentB->readProfileMemory(...)));

        self::assertSame($userA, $profileA->user()->id);
        self::assertSame($userB, $profileB->user()->id);
        self::assertSame($warmFactor, $factorsA[1]);
        self::assertSame(
            [[11, $userA, 'Phone', $createdAt, $confirmedAt], [12, $userA, 'New tablet', $usedAt, null]],
            array_map(static fn (SecondFactor $row): array => [$row->id, $row->userId, $row->label, $row->createdAt, $row->confirmedAt], $factorsA),
        );
        self::assertSame(
            [[13, $userB, 'Desk phone', $createdAt, $confirmedAt]],
            array_map(static fn (SecondFactor $row): array => [$row->id, $row->userId, $row->label, $row->createdAt, $row->confirmedAt], $factorsB),
        );
        self::assertSame(
            [[21, $userA, $confirmedAt, $usedAt], [22, $userA, $confirmedAt, null]],
            array_map(static fn (SecondFactorBackupCode $row): array => [$row->id, $row->userId, $row->createdAt, $row->usedAt], $codesA),
        );
        self::assertNotNull($settingsB);
        self::assertSame([$userB, 10, null, $createdAt], [
            $settingsB->userId, $settingsB->resetWaitDays, $settingsB->pendingResetWaitDays, $settingsB->updatedAt,
        ]);

        self::assertContains($warmReset, $resetsA);
        $resetFields = static fn (SecondFactorReset $row): array => [
            $row->id, $row->userId, $row->requestedAt, $row->effectiveAt, $row->notifiedAt, $row->canceledAt, $row->completedAt,
        ];
        $resetRowsA = array_map($resetFields, $resetsA);
        sort($resetRowsA);
        self::assertSame([
            [31, $userA, $earlierRequestedAt, $earlierEffectiveAt, $earlierNotifiedAt, $canceledAt, null],
            [32, $userA, $requestedAt, $effectiveAt, $notifiedAt, null, null],
        ], $resetRowsA);
        self::assertSame(
            [[33, $userB, $earlierRequestedAt, $earlierEffectiveAt, $earlierNotifiedAt, null, $completedAt]],
            array_map($resetFields, $resetsB),
        );

        self::assertContains($warmDeletion, $deletionsA);
        $deletionRowsA = array_map(static fn (AccountDeletion $row): array => [
            $row->id, $row->userId, $row->requestedAt, $row->effectiveAt, $row->startedAt, $row->canceledAt, $row->completedAt,
        ], $deletionsA);
        sort($deletionRowsA);
        self::assertSame([
            [41, $userA, $earlierRequestedAt, $earlierEffectiveAt, null, $canceledAt, null],
            [42, $userA, $requestedAt, $effectiveAt, null, null, null],
        ], $deletionRowsA);
    }

    /** Measures independent, complete profile reads for notification preferences, devices and accepted revisions. */
    public function testProfileReadsPreferencesDevicesAndAcceptancesOnDemand(): void
    {
        $stubs = dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/';
        try {
            Database::sqlRun(file_get_contents($stubs . 'create_hilos_notification_preference.sql'));
            Database::sqlRun(file_get_contents($stubs . 'create_hilos_push_subscription.sql'));

            $userA = 41;
            $userB = 42;
            $earlier = 1735689600000;
            $later = 1735776000000;
            Database::sqlRun(
                'INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, ?), (?, ?)',
                [$userA, 'First person', $userB, 'Second person'],
            );
            Database::sqlRun(
                'INSERT INTO `hilos_notification_preference` (`id`, `user_id`, `channel`, `enabled`, `created_at`, `updated_at`) '
                . 'VALUES (11, ?, ?, 0, ?, ?), (12, ?, ?, 0, ?, ?), (13, ?, ?, 0, ?, ?)',
                [$userA, 'email', $earlier, $earlier, $userA, 'sms', $earlier, $later, $userB, 'push', $earlier, $earlier],
            );
            Database::sqlRun(
                'INSERT INTO `hilos_push_subscription` '
                . '(`id`, `user_id`, `endpoint`, `p256dh`, `auth`, `endpoint_hash`, `device_name`, `gone_at`, `created_at`, `revision`) '
                . "VALUES (21, ?, ?, 'fixture-key', 'fixture-auth', REPEAT('a', 64), ?, NULL, ?, 1), "
                . "(22, ?, ?, 'fixture-key', 'fixture-auth', REPEAT('b', 64), ?, ?, ?, 1)",
                [
                    $userA, 'https://push.example.test/desk', 'Desk browser', $earlier,
                    $userA, 'https://push.example.test/phone', 'Old phone', $later, $earlier,
                ],
            );
            Database::sqlRun(
                'INSERT INTO `hilos_legal_acceptance` (`id`, `user_id`, `document`, `revision_id`, `accepted_at`) '
                . 'VALUES (32, ?, ?, ?, ?), (31, ?, ?, ?, ?), (33, ?, ?, ?, ?), (34, ?, ?, ?, ?)',
                [
                    $userA, LegalDocument::PRIVACY->value, 'privacy-first', $later,
                    $userA, LegalDocument::TERMS->value, 'terms-updated', $later,
                    $userA, LegalDocument::TERMS->value, 'terms-original', $earlier,
                    $userB, LegalDocument::TERMS->value, 'terms-original', $later,
                ],
            );
            $warmSubscription = Hilos::$db->pushSubscriptions[22];

            $agentA = new ProfileMemoryIntegrationUserAgent((string)$userA);
            $agentB = new ProfileMemoryIntegrationUserAgent((string)$userB);
            $profileA = self::readWithSelects(1, $agentA->readProfileMemory(...));
            $profileB = self::readWithSelects(1, $agentB->readProfileMemory(...));
            $acceptancesA = self::readWithSelects(1, $profileA->legalAcceptances(...));
            $preferencesB = self::readWithSelects(1, $profileB->notificationPreferences(...));
            self::assertSame($acceptancesA, self::readWithSelects(0, $profileA->legalAcceptances(...)));
            $preferencesA = self::readWithSelects(1, $profileA->notificationPreferences(...));
            $subscriptionsA = self::readWithSelects(1, $profileA->pushSubscriptions(...));
            self::assertSame([], self::readWithSelects(1, $profileB->pushSubscriptions(...)));
            $acceptancesB = self::readWithSelects(1, $profileB->legalAcceptances(...));

            self::assertSame($preferencesA, self::readWithSelects(0, $profileA->notificationPreferences(...)));
            self::assertSame($preferencesB, self::readWithSelects(0, $profileB->notificationPreferences(...)));
            self::assertSame($subscriptionsA, self::readWithSelects(0, $profileA->pushSubscriptions(...)));
            self::assertSame([], self::readWithSelects(0, $profileB->pushSubscriptions(...)));
            self::assertSame($acceptancesB, self::readWithSelects(0, $profileB->legalAcceptances(...)));
            self::assertSame($profileA, self::readWithSelects(0, $agentA->readProfileMemory(...)));
            self::assertSame($profileB, self::readWithSelects(0, $agentB->readProfileMemory(...)));
            self::assertSame([$userA, 'First person'], [$profileA->user()->id, $profileA->user()->name]);
            self::assertSame([$userB, 'Second person'], [$profileB->user()->id, $profileB->user()->name]);

            $preferenceFields = static fn (NotificationPreference $row): array => [$row->id, $row->userId, $row->channel, $row->enabled];
            $preferenceRowsA = array_map($preferenceFields, $preferencesA);
            sort($preferenceRowsA);
            self::assertSame([[11, $userA, 'email', false], [12, $userA, 'sms', false]], $preferenceRowsA);
            self::assertSame([[13, $userB, 'push', false]], array_map($preferenceFields, $preferencesB));

            self::assertContains($warmSubscription, $subscriptionsA);
            $subscriptionRowsA = array_map(static fn (PushSubscription $row): array => [
                $row->id, $row->userId, $row->deviceName, $row->goneAt,
            ], $subscriptionsA);
            sort($subscriptionRowsA);
            self::assertSame([[21, $userA, 'Desk browser', null], [22, $userA, 'Old phone', $later]], $subscriptionRowsA);

            $acceptanceFields = static fn (LegalAcceptance $row): array => [
                $row->id, $row->userId, $row->document, $row->revisionId, $row->acceptedAt,
            ];
            self::assertSame([
                [33, $userA, LegalDocument::TERMS->value, 'terms-original', $earlier],
                [31, $userA, LegalDocument::TERMS->value, 'terms-updated', $later],
                [32, $userA, LegalDocument::PRIVACY->value, 'privacy-first', $later],
            ], array_map($acceptanceFields, $acceptancesA));
            self::assertSame(
                [[34, $userB, LegalDocument::TERMS->value, 'terms-original', $later]],
                array_map($acceptanceFields, $acceptancesB),
            );
        } finally {
            try {
                Database::sqlRun(file_get_contents($stubs . 'create_hilos_push_subscription_down.sql'));
            } finally {
                Database::sqlRun(file_get_contents($stubs . 'create_hilos_notification_preference_down.sql'));
            }
        }
    }

    /**
     * @param int $userId Fixture person
     * @param string $type Sign-in method type
     * @param string $identifier Sign-in method identifier
     * @return int Identity id read without warming the ORM
     */
    private static function seedProfileIdentity(int $userId, string $type, string $identifier): int
    {
        self::seedIdentity($userId, $type, $identifier);

        return (int)Database::sql(
            'SELECT `id` FROM `hilos_identity` WHERE `type` = ? AND `identifier` = ?',
            [$type, $identifier],
        )->field('id');
    }

    /**
     * @template T
     * @param int $expected Number of SELECT statements the read may make
     * @param callable(): T $read Profile read to measure
     * @return T Result for assertions outside the measurement
     */
    private static function readWithSelects(int $expected, callable $read): mixed
    {
        $before = self::selectCount();
        $result = $read();
        self::assertSame($expected, self::selectCount() - $before);

        return $result;
    }

    /** @return int SELECT statements on the test connection */
    private static function selectCount(): int
    {
        return (int)Database::sql("SHOW SESSION STATUS LIKE 'Com_select'")->firstRow()['Value'];
    }
}

final class ProfileMemoryIntegrationUserAgent extends AbstractUserAgent
{
    /** @return UserProfileMemory Internal profile memory exposed to the integration cases */
    public function readProfileMemory(): UserProfileMemory
    {
        return $this->profileMemory();
    }
}

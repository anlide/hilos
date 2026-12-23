<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Auth\AccountOperation\Exception\AccountErasingException;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\WebAuthn\PasskeyAlgorithm;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DbSyncApplicator;
use Hilos\Database\Entity\Item\AccountDeletion as EntityAccountDeletion;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Entity\Item\LegalAcceptance as EntityLegalAcceptance;
use Hilos\Database\Entity\Item\PasskeyCredential as EntityPasskeyCredential;
use Hilos\Database\Entity\Item\SecondFactor as EntitySecondFactor;
use Hilos\Database\Entity\Item\SecondFactorBackupCode as EntitySecondFactorBackupCode;
use Hilos\Database\Entity\Item\SecondFactorReset as EntitySecondFactorReset;
use Hilos\Database\Entity\Item\SecondFactorSetting as EntitySecondFactorSetting;
use Hilos\Database\Entity\Item\User as EntityUser;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\View\Collection\Users;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Database\View\Item\DbItem;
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
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use Hilos\Utils\Helpers\TimeHelper;
use PHPUnit\Framework\Attributes\DataProvider;

/** Profile reads of the person's agent against the real tables, and what keeps them equal to those tables. */
final class UserProfileMemoryIntegrationTest extends AccountMergeGuardIntegrationTestCase
{
    /** The first profile read of an instance looks up the person, their merge and their started erasure. */
    private const int FIRST_READ_SELECTS = 3;

    /** Asking the admission again finds the person's row in the process and looks up the merge and the started erasure. */
    private const int ADMISSION_SELECTS = 2;

    /** Sets whose tables stand in every case: the reader that hands each out and the Entity of its rows. */
    private const array SETS = [
        HilosDbContext::identities => ['identities', EntityIdentity::class],
        HilosDbContext::passkeyCredentials => ['passkeyCredentials', EntityPasskeyCredential::class],
        HilosDbContext::secondFactors => ['secondFactors', EntitySecondFactor::class],
        HilosDbContext::secondFactorBackupCodes => ['secondFactorBackupCodes', EntitySecondFactorBackupCode::class],
        HilosDbContext::secondFactorSettings => ['secondFactorSettings', EntitySecondFactorSetting::class],
        HilosDbContext::secondFactorResets => ['secondFactorResets', EntitySecondFactorReset::class],
        HilosDbContext::accountDeletions => ['accountDeletions', EntityAccountDeletion::class],
        HilosDbContext::legalAcceptances => ['legalAcceptances', EntityLegalAcceptance::class],
    ];

    /** The memories hear the source bus of the process, as {@see Hilos::init()} wires them. */
    protected function setUp(): void
    {
        parent::setUp();
        SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
    }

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
        $profileA = self::readWithSelects(self::FIRST_READ_SELECTS, $agentA->readProfileMemory(...));
        $identitiesA = self::readWithSelects(1, $profileA->identities(...));
        $profileB = self::readWithSelects(self::FIRST_READ_SELECTS, $agentB->readProfileMemory(...));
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
        $profileA = self::readWithSelects(self::FIRST_READ_SELECTS, $agentA->readProfileMemory(...));
        $profileB = self::readWithSelects(self::FIRST_READ_SELECTS, $agentB->readProfileMemory(...));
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
            $profileA = self::readWithSelects(self::FIRST_READ_SELECTS, $agentA->readProfileMemory(...));
            $profileB = self::readWithSelects(self::FIRST_READ_SELECTS, $agentB->readProfileMemory(...));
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

    /** The agent of the case reads its profile aloud; everything else in it is the framework's. */
    protected function newPersonAgent(string $userId): AbstractUserAgent
    {
        return new ProfileMemoryIntegrationUserAgent($userId);
    }

    /** A created or deleted row costs one read of its own set; an edit, the other sets and the other people cost none. */
    public function testOwnWritesRereadOnlyTheSetTheyChange(): void
    {
        [$userId, $neighborId] = [41, 42];
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        self::seedIdentity($neighborId, IdentityType::PASSWORD, 'second@example.test');
        $profile = $this->readProfile($userId);
        $neighbor = $this->readProfile($neighborId);

        $created = Hilos::$db->identities->createMagicLinkIdentity($userId, 'link@example.test');
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertContains($created->id, self::ids($profile->identities()));
        self::assertMemoryEqualsDatabase($neighbor);

        self::assertSame(1, Hilos::$db->identities->changeEmail($userId, 'link@example.test', 'moved@example.test'));
        self::assertMemoryEqualsDatabase($profile);

        Hilos::$db->identities->deleteIdentity($userId, $created->id);
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertCount(1, $profile->identities());
        self::assertMemoryEqualsDatabase($neighbor);

        // Read by its key, the settings row just written is found in the process, and only its absence asks the table.
        Hilos::$db->secondFactorSettings->actions->setResetWait($userId, 10, null, null);
        self::assertMemoryEqualsDatabase($profile);
        self::assertSame(10, $profile->secondFactorSettings()?->resetWaitDays);
        Hilos::$db->secondFactorSettings->actions->setResetWait($userId, 12, null, null);
        self::assertMemoryEqualsDatabase($profile);
        self::assertSame(12, $profile->secondFactorSettings()?->resetWaitDays);
        Hilos::$db->secondFactorSettings->actions->deleteForUser($userId);
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::secondFactorSettings);
        self::assertMemoryEqualsDatabase($neighbor);
    }

    /** One moved sign-in method leaves one living profile and enters the other; a third person's agent reads nothing. */
    public function testAMovedSignInMethodLeavesOneProfileAndEntersTheOther(): void
    {
        [$giverId, $takerId, $neighborId] = [41, 42, 43];
        self::seedIdentity($giverId, IdentityType::PASSWORD, 'first@example.test');
        $movedId = self::seedProfileIdentity($giverId, IdentityType::MAGIC_LINK, 'moving@example.test');
        self::seedIdentity($takerId, IdentityType::PASSWORD, 'second@example.test');
        self::seedIdentity($neighborId, IdentityType::PASSWORD, 'third@example.test');
        [$giver, $taker, $neighbor] = array_map($this->readProfile(...), [$giverId, $takerId, $neighborId]);

        self::moveIdentity($movedId, $takerId);

        self::assertMemoryEqualsDatabase($giver, HilosDbContext::identities);
        self::assertMemoryEqualsDatabase($taker, HilosDbContext::identities);
        self::assertMemoryEqualsDatabase($neighbor);
        self::assertNotContains($movedId, self::ids($giver->identities()));
        self::assertContains($movedId, self::ids($taker->identities()));
    }

    /** What a transaction showed its own readers is gone with the rollback: a creation, a deletion and a move alike. */
    public function testARollbackReturnsBothProfilesToTheDatabase(): void
    {
        [$userId, $takerId] = [41, 42];
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $deletedId = self::seedProfileIdentity($userId, IdentityType::MAGIC_LINK, 'deleted@example.test');
        $movedId = self::seedProfileIdentity($userId, IdentityType::MAGIC_LINK, 'moving@example.test');
        self::seedIdentity($takerId, IdentityType::PASSWORD, 'second@example.test');
        $profile = $this->readProfile($userId);
        $taker = $this->readProfile($takerId);
        $before = self::ids($profile->identities());

        Database::transactionStart();
        try {
            $created = Hilos::$db->identities->createMagicLinkIdentity($userId, 'created@example.test');
            Hilos::$db->identities->deleteIdentity($userId, $deletedId);
            self::moveIdentity($movedId, $takerId);
            self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
            self::assertMemoryEqualsDatabase($taker, HilosDbContext::identities);
            self::assertContains($created->id, self::ids($profile->identities()));
            self::assertContains($movedId, self::ids($taker->identities()));
        } finally {
            Database::transactionRollback();
        }

        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertMemoryEqualsDatabase($taker, HilosDbContext::identities);
        self::assertEqualsCanonicalizing($before, self::ids($profile->identities()));
        self::assertCount(1, $taker->identities());
    }

    /** A copy re-read whole inside a transaction holds what never committed; its rollback is a reset of its own. */
    public function testARollbackOfAWholeRereadReturnsTheProfileToTheDatabase(): void
    {
        $userId = 41;
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $profile = $this->readProfile($userId);
        $name = $profile->user()->name;

        Database::transactionStart();
        try {
            Hilos::$db->users[$userId]->actions->rename('Renamed for a moment');
            Hilos::$db->identities->createMagicLinkIdentity($userId, 'created@example.test');
            Hilos::$db->users->listAll();
            Hilos::$db->reHydrateCollection(HilosDbContext::identities);
            self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
            self::assertSame('Renamed for a moment', $profile->user()->name);
            $epochs = [Hilos::$db->users->holdingEpoch(), Hilos::$db->identities->holdingEpoch()];
        } finally {
            Database::transactionRollback();
        }

        self::assertGreaterThan($epochs[0], Hilos::$db->users->holdingEpoch());
        self::assertGreaterThan($epochs[1], Hilos::$db->identities->holdingEpoch());
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertSame($name, $profile->user()->name);
        self::assertCount(1, $profile->identities());
    }

    /** A rollback takes away the row it first brought into the process, so a memory built on it looks the person up again. */
    public function testARollbackOfTheFirstReadLooksThePersonUpAgain(): void
    {
        $userId = 41;
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $agent = new ProfileMemoryIntegrationUserAgent((string)$userId);

        Database::transactionStart();
        try {
            // The person's row is one of the three, so the process did not hold it before the transaction.
            $profile = self::readWithSelects(self::FIRST_READ_SELECTS, $agent->readProfileMemory(...));
        } finally {
            Database::transactionRollback();
        }
        Hilos::$db->users[$userId]->actions->rename('Renamed after the rollback');

        self::assertSame('Renamed after the rollback', $profile->user()->name);
        self::assertSame($profile, $agent->readProfileMemory());
        self::assertMemoryEqualsDatabase($profile, ...array_keys(self::SETS));
    }

    /** The same after a reset: the row a transaction was the first to look up again goes with its rollback. */
    public function testARollbackOfTheFirstReadAfterAResetLooksThePersonUpAgain(): void
    {
        $userId = 41;
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $agent = $this->personAgent($userId);
        $profile = $this->readProfile($userId);
        Hilos::$db->reHydrateCollection(HilosDbContext::users);

        Database::transactionStart();
        try {
            // One SELECT: the reset copy does not hold the row, so the transaction is the one to bring it in.
            self::readWithSelects(1, $profile->user(...));
        } finally {
            Database::transactionRollback();
        }
        Hilos::$db->users[$userId]->actions->rename('Renamed after the rollback');

        self::assertSame('Renamed after the rollback', $profile->user()->name);
        self::assertSame($profile, self::readWithSelects(self::ADMISSION_SELECTS, $agent->readProfileMemory(...)));
        self::assertMemoryEqualsDatabase($profile);
    }

    /** @return array<string, array{bool}> Whether the memory hears the source bus beside the handlers of its agent */
    public static function busEntries(): array
    {
        return ['the agent alone' => [false], 'the agent beside the bus' => [true]];
    }

    /**
     * A row written elsewhere reaches the memory through the DB sync handlers of its agent, after the process
     * applied the frame to its copy. The bus stays silent about a row that copy does not hold.
     *
     * @param bool $busTells Whether the memory also hears the bus, so that some facts come twice
     */
    #[DataProvider('busEntries')]
    public function testAFactOfAnotherProcessReachesTheMemoryThroughItsAgent(bool $busTells): void
    {
        if (!$busTells) {
            SourceChangeBus::reset();
            SourceChangeBus::subscribe(new ViewCacheSubscriber());
        }
        [$userId, $otherId] = [41, 42];
        $keptId = self::seedProfileIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $leavingId = self::seedProfileIdentity($userId, IdentityType::MAGIC_LINK, 'leaving@example.test');
        $arrivingId = self::seedProfileIdentity($otherId, IdentityType::MAGIC_LINK, 'arriving@example.test');
        $profile = $this->readProfile($userId);
        $agent = $this->personAgent($userId);

        $created = self::newStoredIdentity($userId, 'created@example.test');
        $fact = new DbSyncCreatedSignalData(HilosDbContext::identities, (string)$created->id, $created->toArray());
        DbSyncApplicator::applyCreated($fact, originNodeId: 'another-node');
        self::assertCount(2, self::readWithSelects(0, $profile->identities(...)), 'The copy declines the row, so the bus says nothing');
        $agent->onSignalDbSyncCreated($fact, '', '');
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertCount(3, $profile->identities());

        $fact = self::storedMove($arrivingId, $userId);
        DbSyncApplicator::applyUpdated($fact, originNodeId: 'another-node');
        self::assertCount(3, self::readWithSelects(0, $profile->identities(...)), 'The process does not hold the arriving row');
        $agent->onSignalDbSyncUpdated($fact, '', '');
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertCount(4, $profile->identities());

        $fact = self::storedMove($leavingId, $otherId);
        DbSyncApplicator::applyUpdated($fact, originNodeId: 'another-node');
        $agent->onSignalDbSyncUpdated($fact, '', '');
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);

        $fact = new DbSyncDeletedSignalData(HilosDbContext::identities, (string)$created->id, $created->toArray());
        $created->delete();
        DbSyncApplicator::applyDeleted($fact, originNodeId: 'another-node');
        $agent->onSignalDbSyncDeleted($fact, '', '');
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertEqualsCanonicalizing([$keptId, $arrivingId], self::ids($profile->identities()));
    }

    /** Writes nobody announced are found once the process reads its copy anew, whichever way it does. */
    public function testAMissedChangeIsFoundWhenTheProcessRereadsItsCopy(): void
    {
        $userId = 41;
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $deletedId = self::seedProfileIdentity($userId, IdentityType::MAGIC_LINK, 'deleted@example.test');
        $agent = $this->personAgent($userId);
        $profile = $this->readProfile($userId);

        $createdId = self::newStoredIdentity($userId, 'created@example.test')->id;
        EntityIdentity::getById($deletedId)?->delete();
        self::assertContains($deletedId, self::ids(self::readWithSelects(0, $profile->identities(...))), 'Nothing told the memory');
        Hilos::$db->reHydrateCollection(HilosDbContext::identities);
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::identities);
        self::assertContains($createdId, self::ids($profile->identities()));

        $person = EntityUser::getById($userId);
        self::assertNotNull($person);
        $person->name = 'Renamed elsewhere';
        $person->save();
        Hilos::$db->users->listAll();
        self::assertSame($profile, self::readWithSelects(self::ADMISSION_SELECTS, $agent->readProfileMemory(...)));
        self::assertMemoryEqualsDatabase($profile);
        self::assertSame('Renamed elsewhere', $profile->user()->name);
        self::assertSame($profile, self::readWithSelects(0, $agent->readProfileMemory(...)));
    }

    /** An instance raised after a sleep, or in a process that starts over, trusts nothing its predecessor read. */
    public function testANewInstanceReadsTheProfileAnew(): void
    {
        $userId = 41;
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        $agent = new ProfileMemoryIntegrationUserAgent((string)$userId);
        $profile = $agent->readProfileMemory();
        self::assertMemoryEqualsDatabase($profile, ...array_keys(self::SETS));
        self::newStoredIdentity($userId, 'asleep@example.test');

        $awake = new ProfileMemoryIntegrationUserAgent((string)$userId);
        $rebuilt = self::readWithSelects(self::ADMISSION_SELECTS, $awake->readProfileMemory(...));
        self::assertNotSame($profile, $rebuilt);
        self::assertMemoryEqualsDatabase($rebuilt, ...array_keys(self::SETS));
        self::assertCount(2, $rebuilt->identities());

        self::newStoredIdentity($userId, 'restarted@example.test');
        Hilos::$db = new HilosSessionTestDbContext();
        Hilos::$db->configure();
        $restarted = new ProfileMemoryIntegrationUserAgent((string)$userId);
        $rebuilt = self::readWithSelects(self::FIRST_READ_SELECTS, $restarted->readProfileMemory(...));
        self::assertMemoryEqualsDatabase($rebuilt, ...array_keys(self::SETS));
        self::assertCount(3, $rebuilt->identities());
    }

    /** A merge and a begun erasure close a profile already read and drop its memory; a standing request closes nothing. */
    public function testAMergeAndABegunErasureCloseAProfileAlreadyRead(): void
    {
        [$userId, $neighborId, $survivorId] = [41, 42, 43];
        self::seedIdentity($userId, IdentityType::PASSWORD, 'first@example.test');
        self::seedIdentity($neighborId, IdentityType::PASSWORD, 'second@example.test');
        self::seedIdentity($survivorId, IdentityType::PASSWORD, 'third@example.test');
        $agent = $this->personAgent($userId);
        $profile = $this->readProfile($userId);
        $neighborAgent = $this->personAgent($neighborId);
        $neighbor = $this->readProfile($neighborId);

        $request = Hilos::$db->accountDeletions->actions->request(
            $userId,
            TimeHelper::nowMs() + TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND,
        );
        self::assertSame($profile, self::readWithSelects(self::ADMISSION_SELECTS, $agent->readProfileMemory(...)));
        self::assertSame($profile, self::readWithSelects(0, $agent->readProfileMemory(...)));
        self::assertMemoryEqualsDatabase($profile, HilosDbContext::accountDeletions);
        self::assertSame($neighbor, self::readWithSelects(0, $neighborAgent->readProfileMemory(...)), 'Another person\'s request asks nothing');

        Hilos::$db->userMerges->actions->add($userId, $survivorId);
        self::assertProfileRefused($agent, ValidationException::class, AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE);
        self::assertSame($neighbor, self::readWithSelects(0, $neighborAgent->readProfileMemory(...)), 'Another person\'s merge asks nothing');

        Hilos::$db->userMerges->actions->deleteForUser($userId);
        $rebuilt = $agent->readProfileMemory();
        self::assertNotSame($profile, $rebuilt, 'The refusal dropped the memory');
        self::assertMemoryEqualsDatabase($rebuilt, ...array_keys(self::SETS));
        self::assertSame($rebuilt, self::readWithSelects(0, $agent->readProfileMemory(...)));

        self::assertTrue($request->actions->start());
        self::assertProfileRefused($agent, AccountErasingException::class, AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE);
        self::assertSame($neighbor, $neighborAgent->readProfileMemory());
        self::assertMemoryEqualsDatabase($neighbor);
    }

    /**
     * The give of a merge stands in the database, and no fact about it has come yet, when the coordinator asks
     * the loser's agent to go on with it: from then on the admission it remembers counts for nothing.
     */
    public function testAnAgentAskedToFinishAMergeClosesTheProfileItHadAdmitted(): void
    {
        self::mergeCopyStub(true);
        self::mergeCopyStub(false);
        try {
            [$survivorId, $loserId] = [self::person(), self::person()];
            self::seedIdentity($survivorId, IdentityType::PASSWORD, 'survivor@example.test');
            self::seedIdentity($loserId, IdentityType::MAGIC_LINK, 'loser@example.test');
            $operation = $this->open($survivorId, $loserId);
            $this->reserve($operation, $survivorId);
            $this->reserve($operation, $loserId);
            $give = $this->go($operation);
            $agent = $this->personAgent($loserId);
            $profile = $this->readProfile($loserId);

            $this->inAnotherProcess(static function () use ($loserId, $give): void {
                $elsewhere = new ProfileMemoryIntegrationUserAgent((string)$loserId);
                ExecutionContext::run(new ExecutionFrame(agentId: $elsewhere->getId()), static fn () => $elsewhere->giveForMerge($give->id));
            });
            self::assertSame($profile, self::readWithSelects(0, $agent->readProfileMemory(...)), 'Nothing told this process');

            $this->asPerson($loserId, static fn (AbstractUserAgent $loser) => $loser->giveForMerge($give->id));
            self::assertTrue($agent->hasWorkInFlight());
            self::assertProfileRefused($agent, ValidationException::class, AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE);
        } finally {
            self::mergeCopyStub(true);
        }
    }

    /**
     * @param int $userId Person whose agent reads every set of {@see self::SETS} once
     * @return UserProfileMemory The agent's memory with those sets read
     */
    private function readProfile(int $userId): UserProfileMemory
    {
        $agent = $this->personAgent($userId);
        self::assertInstanceOf(ProfileMemoryIntegrationUserAgent::class, $agent);
        $profile = $agent->readProfileMemory();
        self::assertMemoryEqualsDatabase($profile, ...array_keys(self::SETS));

        return $profile;
    }

    /**
     * Runs work of another process: a copy, a queue and a bus of its own over the same database.
     *
     * @param Closure(): void $work Work this process hears nothing about
     */
    private function inAnotherProcess(Closure $work): void
    {
        [$db, $router] = [Hilos::$db, Hilos::$sr];
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
        Hilos::$db = new HilosSessionTestDbContext();
        Hilos::$db->configure();
        Hilos::$sr = new SignalRouter();
        try {
            $work();
        } finally {
            [Hilos::$db, Hilos::$sr] = [$db, $router];
            SourceChangeBus::subscribe(new UserProfileMemoryChangeSubscriber());
        }
    }

    /**
     * Compares the person's row and every set with the rows the tables hold, read past the ORM.
     *
     * @param UserProfileMemory $profile Memory under test
     * @param string ...$reread Collection keys of the sets this answer reads again, one SELECT each; the rest cost none
     */
    private static function assertMemoryEqualsDatabase(UserProfileMemory $profile, string ...$reread): void
    {
        foreach (self::SETS as $collectionKey => [$reader, $entityClass]) {
            $answer = self::readWithSelects(in_array($collectionKey, $reread, true) ? 1 : 0, $profile->{$reader}(...), $collectionKey);
            $rows = is_array($answer) ? $answer : array_filter([$answer]);
            self::assertSame(
                self::storedRows($entityClass, UserProfileMemory::PERSON_COLUMN, $profile->userId),
                self::heldRows($entityClass, $rows),
                $collectionKey,
            );
        }
        self::assertSame(
            self::storedRows(EntityUser::class, EntityUser::id, $profile->userId),
            self::heldRows(EntityUser::class, [self::readWithSelects(0, $profile->user(...), HilosDbContext::users)]),
        );
    }

    /**
     * @param class-string<Entity> $entityClass Entity of the table
     * @param string $column Column to match
     * @param int $value Value it holds
     * @return array<int, array<string, mixed>> Typed column values of the stored rows, by primary key
     */
    private static function storedRows(string $entityClass, string $column, int $value): array
    {
        $stored = [];
        foreach (Database::sql('SELECT * FROM `' . $entityClass::_table . "` WHERE `{$column}` = ?", [$value])->rows() as $row) {
            $stored[(int)$row[$entityClass::_primary]] = $entityClass::fromRow($row)->toArray();
        }
        ksort($stored);

        return $stored;
    }

    /**
     * @param class-string<Entity> $entityClass Entity of the table
     * @param array<array-key, DbItem> $rows Rows the memory answered with
     * @return array<int, array<string, mixed>> Their column values, by primary key
     */
    private static function heldRows(string $entityClass, array $rows): array
    {
        $held = [];
        foreach ($rows as $row) {
            foreach ($entityClass::_columns as $column) {
                $held[(int)$row->getIdString()][$column] = $row->getObject()->valueForColumn($column);
            }
        }
        ksort($held);

        return $held;
    }

    /**
     * @param list<DbItem> $rows Rows the memory answered with
     * @return list<int> Their ids
     */
    private static function ids(array $rows): array
    {
        return array_map(static fn (DbItem $row): int => (int)$row->getIdString(), $rows);
    }

    /**
     * @param ProfileMemoryIntegrationUserAgent $agent Agent whose person may not be read
     * @param class-string<ValidationException> $refusal Exact class of the refusal
     * @param string $message Its words
     */
    private static function assertProfileRefused(ProfileMemoryIntegrationUserAgent $agent, string $refusal, string $message): void
    {
        foreach (['first', 'second'] as $attempt) {
            try {
                $agent->readProfileMemory();
                self::fail("The profile was read on the {$attempt} attempt");
            } catch (ValidationException $failure) {
                self::assertSame([$refusal, $message], [$failure::class, $failure->getMessage()]);
            }
        }
    }

    /**
     * @param int $identityId Sign-in method to hand over
     * @param int $userId Its new owner
     */
    private static function moveIdentity(int $identityId, int $userId): void
    {
        $identity = Hilos::$db->identities[$identityId]->getObject();
        $identity->userId = $userId;
        $identity->sync();
    }

    /**
     * @param int $userId Owner of the new sign-in method
     * @param string $address Its address
     * @return EntityIdentity Row stored without telling this process
     */
    private static function newStoredIdentity(int $userId, string $address): EntityIdentity
    {
        $identity = new EntityIdentity();
        $identity->user_id = $userId;
        $identity->type = IdentityType::MAGIC_LINK;
        $identity->identifier = $address;
        $identity->verified = true;
        $identity->created_at = $identity->updated_at = TimeHelper::nowMs();
        $identity->save();

        return $identity;
    }

    /**
     * @param int $identityId Sign-in method to hand over without telling this process
     * @param int $userId Its new owner
     * @return DbSyncUpdatedSignalData Fact the writing process sends about it
     */
    private static function storedMove(int $identityId, int $userId): DbSyncUpdatedSignalData
    {
        $identity = EntityIdentity::getById($identityId);
        self::assertNotNull($identity);
        $previous = [EntityIdentity::user_id => $identity->user_id];
        $identity->user_id = $userId;
        $identity->save();

        return new DbSyncUpdatedSignalData(
            HilosDbContext::identities,
            (string)$identityId,
            [EntityIdentity::user_id => $userId],
            previous: $previous,
        );
    }

    /** @param bool $down Drop the loser's private copy of a give rather than create it */
    private static function mergeCopyStub(bool $down): void
    {
        // external-boundary: migration stub names carry the direction only on down
        $suffix = $down ? '_down' : '';
        Database::sqlRun((string)file_get_contents(
            dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_hilos_account_merge_copy{$suffix}.sql",
        ));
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
     * @param string $what What is read, for the failure message
     * @return T Result for assertions outside the measurement
     */
    private static function readWithSelects(int $expected, callable $read, string $what = 'profile read'): mixed
    {
        $before = self::selectCount();
        $result = $read();
        self::assertSame($expected, self::selectCount() - $before, "SELECT statements of {$what}");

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

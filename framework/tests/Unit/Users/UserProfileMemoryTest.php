<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Users;

use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Auth\AccountOperation\AccountOperationOwnerAddress;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Collection\SecondFactorTrusts as ObjectSecondFactorTrusts;
use Hilos\Database\Object\Item\AccountDeletion as ObjectAccountDeletion;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\Object\Item\NotificationPreference as ObjectNotificationPreference;
use Hilos\Database\Object\Item\PasskeyCredential as ObjectPasskeyCredential;
use Hilos\Database\Object\Item\PushSubscription as ObjectPushSubscription;
use Hilos\Database\Object\Item\SecondFactorReset as ObjectSecondFactorReset;
use Hilos\Database\View\Collection\AccountDeletions;
use Hilos\Database\View\Collection\AccountOperationAssignments;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Collection\Identities;
use Hilos\Database\View\Collection\LegalAcceptances;
use Hilos\Database\View\Collection\NotificationPreferences;
use Hilos\Database\View\Collection\PasskeyCredentials;
use Hilos\Database\View\Collection\PushSubscriptions;
use Hilos\Database\View\Collection\SecondFactorBackupCodes;
use Hilos\Database\View\Collection\SecondFactorResets;
use Hilos\Database\View\Collection\SecondFactorSettings;
use Hilos\Database\View\Collection\SecondFactorTrusts;
use Hilos\Database\View\Collection\SecondFactors;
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
use Hilos\Database\View\Item\SecondFactorSetting;
use Hilos\Database\View\Item\User;
use Hilos\Hilos;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemory;
use PHPUnit\Framework\TestCase;

final class UserProfileMemoryTest extends TestCase
{
    /** The normal startup path restores service work, leaving profile reads to the instance that asks. */
    public function testStartupAndIdleLeaveProfileMemoryUnread(): void
    {
        $people = [41 => $this->createStub(User::class), 42 => $this->createStub(User::class)];
        $userKeys = [];
        $users = $this->createMock(Users::class);
        $users->method('offsetGet')->willReturnCallback(static function (mixed $key) use ($people, &$userKeys): User {
            $userKeys[] = $key;

            return $people[$key];
        });

        $mergeSources = [];
        $receiptPages = [];
        $assignments = $this->createPartialMock(AccountOperationAssignments::class, ['mergeGiveOfLoser', 'openForOwner']);
        $assignments->method('mergeGiveOfLoser')->willReturnCallback(static function (int $userId) use (&$mergeSources): null {
            $mergeSources[] = $userId;

            return null;
        });
        $assignments->method('openForOwner')->willReturnCallback(static function (
            AccountOperationKind $kind,
            AccountOperationOwnerAddress $owner,
            int $afterId,
            int $limit,
        ) use ($assignments, &$receiptPages): AccountOperationAssignments {
            $receiptPages[] = [$kind, $owner->ownerType, $owner->ownerIndex, $afterId, $limit];

            return $assignments::initEmpty();
        });
        $trustOwners = [];
        $trustRows = $this->createStub(ObjectSecondFactorTrusts::class);
        $trustRows->method('owes')->willReturnCallback(static function (int $userId) use (&$trustOwners): bool {
            $trustOwners[] = $userId;

            return false;
        });
        $trusts = SecondFactorTrusts::init();
        $trusts->setObjectCollection($trustRows);

        $collections = [
            HilosDbContext::accountOperationAssignments => $assignments,
            HilosDbContext::secondFactorTrusts => $trusts,
            HilosDbContext::users => $users,
        ];
        $collectionReads = [];
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->willReturnCallback(static function (string $key) use ($collections, &$collectionReads): mixed {
            $collectionReads[] = $key;

            return $collections[$key];
        });

        $previousDb = Hilos::$db;
        Hilos::$db = $db;
        try {
            $memories = [];
            foreach ($people as $userId => $person) {
                $agent = new ProfileMemoryUnitUserAgent((string)$userId);
                self::assertSame([], $collectionReads, 'Construction leaves the database untouched');

                $agent->onStart();
                self::assertSame([
                    HilosDbContext::accountOperationAssignments,
                    HilosDbContext::accountOperationAssignments,
                    HilosDbContext::secondFactorTrusts,
                ], $collectionReads, 'Startup reads merge finishing, open receipts and trust debt');
                $collectionReads = [];

                self::assertFalse($agent->hasWorkInFlight());
                self::assertSame([], $collectionReads, 'Checking idle before a profile read leaves the database untouched');

                $memories[$userId] = $agent->readProfileMemory();
                self::assertSame($person, $memories[$userId]->user());
                self::assertSame([HilosDbContext::users], $collectionReads);
                $collectionReads = [];

                self::assertSame($memories[$userId], $agent->readProfileMemory());
                self::assertSame($person, $agent->readProfileMemory()->user());
                self::assertSame([], $collectionReads, 'Repeat reads use the retained row');
                self::assertFalse($agent->hasWorkInFlight());
                self::assertSame([], $collectionReads, 'Checking idle with a retained row leaves the database untouched');
            }
            self::assertSame([41, 42], $mergeSources);
            self::assertSame([
                [AccountOperationKind::Merge, HilosAgentType::HILOS_USER, '41', 0, 100],
                [AccountOperationKind::Merge, HilosAgentType::HILOS_USER, '42', 0, 100],
            ], $receiptPages);
            self::assertSame([41, 42], $trustOwners);

            $newAgent = new ProfileMemoryUnitUserAgent('41');
            self::assertSame([], $collectionReads);
            $newMemory = $newAgent->readProfileMemory();
            self::assertNotSame($memories[41], $newMemory);
            self::assertSame($people[41], $newMemory->user());
            self::assertSame([HilosDbContext::users], $collectionReads, 'A new instance looks up the row even if the ORM reuses its View');
            self::assertSame([41, 42, 41], $userKeys);
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /** Each person retains independently requested reads, including empty sets and absent settings. */
    public function testProfileSetsAreReadOncePerPersonAndSet(): void
    {
        $people = [41 => $this->createStub(User::class), 42 => $this->createStub(User::class)];
        $identityA = $this->profileRow(Identity::class, 11, 41);
        $identityB = $this->profileRow(Identity::class, 12, 42);
        $credentialA = $this->profileRow(PasskeyCredential::class, 21, 41);
        $settingsB = $this->profileRow(SecondFactorSetting::class, 42, 42);

        $reads = [];
        $users = $this->createMock(Users::class);
        $users->method('offsetGet')->willReturnCallback(static function (mixed $key) use ($people, &$reads): User {
            $reads[] = [HilosDbContext::users, $key];

            return $people[$key];
        });
        $identities = $this->createPartialMock(Identities::class, ['whereColumnIs']);
        $identitySets = [41 => $identities::fromSingleItem($identityA), 42 => $identities::fromSingleItem($identityB)];
        $identities->method('whereColumnIs')->willReturnCallback(static function (
            string $column,
            int $userId,
        ) use ($identitySets, &$reads): Identities {
            $reads[] = [HilosDbContext::identities, $userId, $column];

            return $identitySets[$userId];
        });
        $credentials = $this->createPartialMock(PasskeyCredentials::class, ['whereColumnIs']);
        $credentialSets = [41 => $credentials::fromSingleItem($credentialA), 42 => $credentials::initEmpty()];
        $credentials->method('whereColumnIs')->willReturnCallback(static function (
            string $column,
            int $userId,
        ) use ($credentialSets, &$reads): PasskeyCredentials {
            $reads[] = [HilosDbContext::passkeyCredentials, $userId, $column];

            return $credentialSets[$userId];
        });
        $settings = $this->createMock(SecondFactorSettings::class);
        $settings->method('offsetExists')->willReturnCallback(static function (mixed $key) use (&$reads): bool {
            $reads[] = [HilosDbContext::secondFactorSettings, $key, 'offsetExists'];

            return $key === 42;
        });
        $settings->method('offsetGet')->willReturnCallback(static function (mixed $key) use ($settingsB, &$reads): SecondFactorSetting {
            $reads[] = [HilosDbContext::secondFactorSettings, $key, 'offsetGet'];

            return $settingsB;
        });

        $this->withProfileCollections([
            HilosDbContext::users => $users,
            HilosDbContext::identities => $identities,
            HilosDbContext::passkeyCredentials => $credentials,
            HilosDbContext::secondFactorSettings => $settings,
        ], static function () use ($people, $identityA, $identityB, $credentialA, $settingsB, &$reads): void {
            $agentA = new ProfileMemoryUnitUserAgent('41');
            $agentB = new ProfileMemoryUnitUserAgent('42');
            $profileA = $agentA->readProfileMemory();
            self::assertSame($people[41], $profileA->user());
            self::assertSame([[HilosDbContext::users, 41]], $reads);
            $firstIdentities = $profileA->identities();
            self::assertSame([$identityA], $firstIdentities);
            array_pop($firstIdentities);

            $profileB = $agentB->readProfileMemory();
            self::assertSame($people[42], $profileB->user());
            self::assertSame([
                [HilosDbContext::users, 41],
                [HilosDbContext::identities, 41, ObjectIdentity::userId],
                [HilosDbContext::users, 42],
            ], $reads);
            self::assertSame([], $profileB->passkeyCredentials());

            self::assertSame([$identityA], $agentA->readProfileMemory()->identities());
            self::assertNull($profileA->secondFactorSettings());
            self::assertSame([$credentialA], $profileA->passkeyCredentials());
            self::assertSame($settingsB, $profileB->secondFactorSettings());
            self::assertSame([$identityB], $profileB->identities());
            self::assertSame([], $agentB->readProfileMemory()->passkeyCredentials());
            self::assertSame([$credentialA], $profileA->passkeyCredentials());
            self::assertSame([$identityB], $profileB->identities());
            self::assertNull($agentA->readProfileMemory()->secondFactorSettings());
            self::assertSame($settingsB, $agentB->readProfileMemory()->secondFactorSettings());
            self::assertSame([
                [HilosDbContext::users, 41],
                [HilosDbContext::identities, 41, ObjectIdentity::userId],
                [HilosDbContext::users, 42],
                [HilosDbContext::passkeyCredentials, 42, ObjectPasskeyCredential::userId],
                [HilosDbContext::secondFactorSettings, 41, 'offsetExists'],
                [HilosDbContext::passkeyCredentials, 41, ObjectPasskeyCredential::userId],
                [HilosDbContext::secondFactorSettings, 42, 'offsetExists'],
                [HilosDbContext::secondFactorSettings, 42, 'offsetGet'],
                [HilosDbContext::identities, 42, ObjectIdentity::userId],
            ], $reads);
        });
    }

    /** A failed credential read is retried and preserves the already loaded sign-in methods. */
    public function testFailedCredentialReadCanBeRetried(): void
    {
        $identity = $this->profileRow(Identity::class, 11, 41);
        $credential = $this->profileRow(PasskeyCredential::class, 21, 41);
        $users = $this->createMock(Users::class);
        $users->expects(self::once())->method('offsetGet')->with(41)->willReturn($this->createStub(User::class));
        $identities = $this->createPartialMock(Identities::class, ['whereColumnIs']);
        $identities->expects(self::once())->method('whereColumnIs')->with(ObjectIdentity::userId, 41)
            ->willReturn($identities::fromSingleItem($identity));
        $credentials = $this->createPartialMock(PasskeyCredentials::class, ['whereColumnIs']);
        $failure = new DatabaseException('Fixture credential lookup failed');
        $attempts = 0;
        $credentials->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectPasskeyCredential::userId, 41)
            ->willReturnCallback(static function () use ($credentials, $credential, $failure, &$attempts): PasskeyCredentials {
                if (++$attempts === 1) {
                    throw $failure;
                }

                return $credentials::fromSingleItem($credential);
            });

        $this->withProfileCollections([
            HilosDbContext::users => $users,
            HilosDbContext::identities => $identities,
            HilosDbContext::passkeyCredentials => $credentials,
        ], static function () use ($identity, $credential, $failure, &$attempts): void {
            $profile = (new ProfileMemoryUnitUserAgent('41'))->readProfileMemory();
            self::assertSame([$identity], $profile->identities());
            try {
                $profile->passkeyCredentials();
                self::fail('The failed read must reach the caller');
            } catch (DatabaseException $caught) {
                self::assertSame($failure, $caught);
            }
            self::assertSame(1, $attempts);
            self::assertSame([$identity], $profile->identities());
            self::assertSame([$credential], $profile->passkeyCredentials());
            self::assertSame(2, $attempts);
            self::assertSame([$credential], $profile->passkeyCredentials());
        });
    }

    /** A previously loaded View can disagree with the selection, which must be retried in full. */
    public function testStaleOwnerRefusesTheWholeRead(): void
    {
        $firstIdentity = $this->profileRow(Identity::class, 11, 41);
        $staleIdentity = $this->profileRow(Identity::class, 12, 42);
        $currentIdentity = $this->profileRow(Identity::class, 12, 41);
        $firstCredential = $this->profileRow(PasskeyCredential::class, 21, 41);
        $staleCredential = $this->profileRow(PasskeyCredential::class, 22, 42);
        $currentCredential = $this->profileRow(PasskeyCredential::class, 22, 41);
        $firstFactor = $this->profileRow(SecondFactor::class, 31, 41);
        $staleFactor = $this->profileRow(SecondFactor::class, 32, 42);
        $currentFactor = $this->profileRow(SecondFactor::class, 32, 41);
        $firstCode = $this->profileRow(SecondFactorBackupCode::class, 51, 41);
        $staleCode = $this->profileRow(SecondFactorBackupCode::class, 52, 42);
        $currentCode = $this->profileRow(SecondFactorBackupCode::class, 52, 41);
        $staleSettings = $this->profileRow(SecondFactorSetting::class, 42, 42);
        $currentSettings = $this->profileRow(SecondFactorSetting::class, 41, 41);
        $firstReset = $this->profileRow(SecondFactorReset::class, 61, 41);
        $staleReset = $this->profileRow(SecondFactorReset::class, 62, 42);
        $currentReset = $this->profileRow(SecondFactorReset::class, 62, 41);
        $firstDeletion = $this->profileRow(AccountDeletion::class, 71, 41);
        $staleDeletion = $this->profileRow(AccountDeletion::class, 72, 42);
        $currentDeletion = $this->profileRow(AccountDeletion::class, 72, 41);
        $firstPreference = $this->profileRow(NotificationPreference::class, 81, 41);
        $stalePreference = $this->profileRow(NotificationPreference::class, 82, 42);
        $currentPreference = $this->profileRow(NotificationPreference::class, 82, 41);
        $firstSubscription = $this->profileRow(PushSubscription::class, 91, 41);
        $staleSubscription = $this->profileRow(PushSubscription::class, 92, 42);
        $currentSubscription = $this->profileRow(PushSubscription::class, 92, 41);
        $firstAcceptance = $this->profileRow(LegalAcceptance::class, 102, 41);
        $staleAcceptance = $this->profileRow(LegalAcceptance::class, 101, 42);
        $currentAcceptance = $this->profileRow(LegalAcceptance::class, 101, 41);

        $users = $this->createMock(Users::class);
        $users->expects(self::once())->method('offsetGet')->with(41)->willReturn($this->createStub(User::class));
        $identities = $this->createPartialMock(Identities::class, ['whereColumnIs']);
        $staleIdentities = $identities::fromSingleItem($firstIdentity);
        $staleIdentities->add($staleIdentity);
        $currentIdentities = $identities::fromSingleItem($firstIdentity);
        $currentIdentities->add($currentIdentity);
        $identities->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectIdentity::userId, 41)
            ->willReturn($staleIdentities, $currentIdentities);
        $credentials = $this->createPartialMock(PasskeyCredentials::class, ['whereColumnIs']);
        $staleCredentials = $credentials::fromSingleItem($firstCredential);
        $staleCredentials->add($staleCredential);
        $currentCredentials = $credentials::fromSingleItem($firstCredential);
        $currentCredentials->add($currentCredential);
        $credentials->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectPasskeyCredential::userId, 41)
            ->willReturn($staleCredentials, $currentCredentials);
        $factors = $this->createMock(SecondFactors::class);
        $factors->expects(self::exactly(2))->method('listByUser')->with(41)
            ->willReturn([$firstFactor, $staleFactor], [$firstFactor, $currentFactor]);
        $codes = $this->createMock(SecondFactorBackupCodes::class);
        $codes->expects(self::exactly(2))->method('listByUser')->with(41)
            ->willReturn([$firstCode, $staleCode], [$firstCode, $currentCode]);
        $settings = $this->createMock(SecondFactorSettings::class);
        $settings->expects(self::exactly(2))->method('offsetExists')->with(41)->willReturn(true);
        $settings->expects(self::exactly(2))->method('offsetGet')->with(41)->willReturn($staleSettings, $currentSettings);
        $resets = $this->createPartialMock(SecondFactorResets::class, ['whereColumnIs']);
        $staleResets = $resets::fromSingleItem($firstReset);
        $staleResets->add($staleReset);
        $currentResets = $resets::fromSingleItem($firstReset);
        $currentResets->add($currentReset);
        $resets->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectSecondFactorReset::userId, 41)
            ->willReturn($staleResets, $currentResets);
        $deletions = $this->createPartialMock(AccountDeletions::class, ['whereColumnIs']);
        $staleDeletions = $deletions::fromSingleItem($firstDeletion);
        $staleDeletions->add($staleDeletion);
        $currentDeletions = $deletions::fromSingleItem($firstDeletion);
        $currentDeletions->add($currentDeletion);
        $deletions->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectAccountDeletion::userId, 41)
            ->willReturn($staleDeletions, $currentDeletions);
        $preferences = $this->createPartialMock(NotificationPreferences::class, ['whereColumnIs']);
        $stalePreferences = $preferences::fromSingleItem($firstPreference);
        $stalePreferences->add($stalePreference);
        $currentPreferences = $preferences::fromSingleItem($firstPreference);
        $currentPreferences->add($currentPreference);
        $preferences->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectNotificationPreference::userId, 41)
            ->willReturn($stalePreferences, $currentPreferences);
        $subscriptions = $this->createPartialMock(PushSubscriptions::class, ['whereColumnIs']);
        $staleSubscriptions = $subscriptions::fromSingleItem($firstSubscription);
        $staleSubscriptions->add($staleSubscription);
        $currentSubscriptions = $subscriptions::fromSingleItem($firstSubscription);
        $currentSubscriptions->add($currentSubscription);
        $subscriptions->expects(self::exactly(2))->method('whereColumnIs')->with(ObjectPushSubscription::userId, 41)
            ->willReturn($staleSubscriptions, $currentSubscriptions);
        $acceptances = $this->createPartialMock(LegalAcceptances::class, ['ofUser']);
        $staleAcceptances = $acceptances::fromSingleItem($firstAcceptance);
        $staleAcceptances->add($staleAcceptance);
        $currentAcceptances = $acceptances::fromSingleItem($firstAcceptance);
        $currentAcceptances->add($currentAcceptance);
        $acceptances->expects(self::exactly(2))->method('ofUser')->with(41)
            ->willReturn($staleAcceptances, $currentAcceptances);

        $this->withProfileCollections([
            HilosDbContext::users => $users,
            HilosDbContext::identities => $identities,
            HilosDbContext::passkeyCredentials => $credentials,
            HilosDbContext::secondFactors => $factors,
            HilosDbContext::secondFactorBackupCodes => $codes,
            HilosDbContext::secondFactorSettings => $settings,
            HilosDbContext::secondFactorResets => $resets,
            HilosDbContext::accountDeletions => $deletions,
            HilosDbContext::notificationPreferences => $preferences,
            HilosDbContext::pushSubscriptions => $subscriptions,
            HilosDbContext::legalAcceptances => $acceptances,
        ], static function () use (
            $firstIdentity,
            $currentIdentity,
            $firstCredential,
            $currentCredential,
            $firstFactor,
            $currentFactor,
            $firstCode,
            $currentCode,
            $currentSettings,
            $firstReset,
            $currentReset,
            $firstDeletion,
            $currentDeletion,
            $firstPreference,
            $currentPreference,
            $firstSubscription,
            $currentSubscription,
            $firstAcceptance,
            $currentAcceptance,
        ): void {
            $profile = (new ProfileMemoryUnitUserAgent('41'))->readProfileMemory();
            foreach ([
                [$profile->identities(...), [$firstIdentity, $currentIdentity]],
                [$profile->passkeyCredentials(...), [$firstCredential, $currentCredential]],
                [$profile->secondFactors(...), [$firstFactor, $currentFactor]],
                [$profile->secondFactorBackupCodes(...), [$firstCode, $currentCode]],
                [$profile->secondFactorSettings(...), $currentSettings],
                [$profile->secondFactorResets(...), [$firstReset, $currentReset]],
                [$profile->accountDeletions(...), [$firstDeletion, $currentDeletion]],
                [$profile->notificationPreferences(...), [$firstPreference, $currentPreference]],
                [$profile->pushSubscriptions(...), [$firstSubscription, $currentSubscription]],
                [$profile->legalAcceptances(...), [$firstAcceptance, $currentAcceptance]],
            ] as [$read, $expected]) {
                try {
                    $read();
                    self::fail('An inconsistent set must be refused in full');
                } catch (InvalidFormatException $failure) {
                    self::assertStringContainsString('profile owner', $failure->getMessage());
                }
                self::assertSame($expected, $read());
                self::assertSame($expected, $read());
            }
            self::assertSame([$firstIdentity, $currentIdentity], $profile->identities());
        });
    }

    /**
     * @template T of DbItem
     * @param class-string<T> $class View type to stand in for a loaded row
     * @param int $id Row id
     * @param int $userId Owner held by the View
     * @return T View with its membership fields
     */
    private function profileRow(string $class, int $id, int $userId): DbItem
    {
        $row = $this->createStub($class);
        $row->method('getIdString')->willReturn((string)$id);
        $row->method('__get')->willReturnMap([['id', $id], ['userId', $userId]]);

        return $row;
    }

    /**
     * @param array<string, DbCollection> $collections View collections required by the case
     * @param callable(): void $check Assertions run against the test context
     */
    private function withProfileCollections(array $collections, callable $check): void
    {
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->willReturnCallback(static fn (string $key): DbCollection => $collections[$key]);
        $previousDb = Hilos::$db;
        Hilos::$db = $db;
        try {
            $check();
        } finally {
            Hilos::$db = $previousDb;
        }
    }
}

final class ProfileMemoryUnitUserAgent extends AbstractUserAgent
{
    /** @return UserProfileMemory Internal profile memory exposed to the unit cases */
    public function readProfileMemory(): UserProfileMemory
    {
        return $this->profileMemory();
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Users;

use ArrayObject;
use Closure;
use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Auth\AccountOperation\AccountOperationOwnerAddress;
use Hilos\Constants\HilosAgentType;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\AccountDeletion as EntityAccountDeletion;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Entity\Item\LegalAcceptance as EntityLegalAcceptance;
use Hilos\Database\Entity\Item\NotificationPreference as EntityNotificationPreference;
use Hilos\Database\Entity\Item\PasskeyCredential as EntityPasskeyCredential;
use Hilos\Database\Entity\Item\PushSubscription as EntityPushSubscription;
use Hilos\Database\Entity\Item\SecondFactor as EntitySecondFactor;
use Hilos\Database\Entity\Item\SecondFactorBackupCode as EntitySecondFactorBackupCode;
use Hilos\Database\Entity\Item\SecondFactorReset as EntitySecondFactorReset;
use Hilos\Database\Entity\Item\SecondFactorSetting as EntitySecondFactorSetting;
use Hilos\Database\Entity\Item\User as EntityUser;
use Hilos\Database\Entity\Item\UserMerge as EntityUserMerge;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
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
use Hilos\Database\View\Collection\UserMerges;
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
use Hilos\Database\View\Item\UserMerge;
use Hilos\Hilos;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\UserProfileMemory;
use PHPUnit\Framework\TestCase;

final class UserProfileMemoryTest extends TestCase
{
    /** Each set of a profile: the View class of its rows, the reader that hands it out, the column naming the person. */
    private const array SETS = [
        HilosDbContext::identities => [Identity::class, 'identities', EntityIdentity::user_id],
        HilosDbContext::passkeyCredentials => [PasskeyCredential::class, 'passkeyCredentials', EntityPasskeyCredential::user_id],
        HilosDbContext::secondFactors => [SecondFactor::class, 'secondFactors', EntitySecondFactor::user_id],
        HilosDbContext::secondFactorBackupCodes => [
            SecondFactorBackupCode::class, 'secondFactorBackupCodes', EntitySecondFactorBackupCode::user_id,
        ],
        HilosDbContext::secondFactorSettings => [SecondFactorSetting::class, 'secondFactorSettings', EntitySecondFactorSetting::user_id],
        HilosDbContext::secondFactorResets => [SecondFactorReset::class, 'secondFactorResets', EntitySecondFactorReset::user_id],
        HilosDbContext::accountDeletions => [AccountDeletion::class, 'accountDeletions', EntityAccountDeletion::user_id],
        HilosDbContext::notificationPreferences => [
            NotificationPreference::class, 'notificationPreferences', EntityNotificationPreference::user_id,
        ],
        HilosDbContext::pushSubscriptions => [PushSubscription::class, 'pushSubscriptions', EntityPushSubscription::user_id],
        HilosDbContext::legalAcceptances => [LegalAcceptance::class, 'legalAcceptances', EntityLegalAcceptance::user_id],
    ];

    /** Rows an admission looks up, in its order: the person, their merge, their started deletion. */
    private const array ADMISSION = [['users', 41], ['userMerges', 41], ['accountDeletions started', 41]];

    /** The normal startup path restores service work, leaving profile reads to the instance that asks. */
    public function testStartupAndIdleLeaveProfileMemoryUnread(): void
    {
        $people = [41 => $this->createStub(User::class), 42 => $this->createStub(User::class)];
        $userKeys = [];
        $reads = [];
        $users = $this->createMock(Users::class);
        $users->method('offsetExists')->willReturnCallback(static function (mixed $key) use ($people, &$reads): bool {
            $reads[] = [HilosDbContext::users, 'offsetExists'];

            return isset($people[$key]);
        });
        $users->method('offsetGet')->willReturnCallback(static function (mixed $key) use ($people, &$userKeys, &$reads): User {
            $userKeys[] = $key;
            $reads[] = [HilosDbContext::users, 'offsetGet'];

            return $people[$key];
        });
        $merges = $this->createMock(UserMerges::class);
        $merges->method('offsetExists')->willReturnCallback(static function () use (&$reads): bool {
            $reads[] = [HilosDbContext::userMerges, 'offsetExists'];

            return false;
        });
        $deletions = $this->createMock(AccountDeletions::class);
        $deletions->method('startedOf')->willReturnCallback(static function () use (&$reads): null {
            $reads[] = [HilosDbContext::accountDeletions, 'startedOf'];

            return null;
        });

        $mergeSources = [];
        $receiptPages = [];
        $assignments = $this->createPartialMock(AccountOperationAssignments::class, ['mergeGiveOfLoser', 'openForOwner']);
        $assignments->method('mergeGiveOfLoser')->willReturnCallback(static function (int $userId) use (&$mergeSources, &$reads): null {
            $mergeSources[] = $userId;
            $reads[] = [HilosDbContext::accountOperationAssignments, 'mergeGiveOfLoser'];

            return null;
        });
        $assignments->method('openForOwner')->willReturnCallback(static function (
            AccountOperationKind $kind,
            AccountOperationOwnerAddress $owner,
            int $afterId,
            int $limit,
        ) use ($assignments, &$receiptPages, &$reads): AccountOperationAssignments {
            $receiptPages[] = [$kind, $owner->ownerType, $owner->ownerIndex, $afterId, $limit];
            $reads[] = [HilosDbContext::accountOperationAssignments, 'openForOwner'];

            return $assignments::initEmpty();
        });
        $trustOwners = [];
        $trustRows = $this->createStub(ObjectSecondFactorTrusts::class);
        $trustRows->method('owes')->willReturnCallback(static function (int $userId) use (&$trustOwners, &$reads): bool {
            $trustOwners[] = $userId;
            $reads[] = [HilosDbContext::secondFactorTrusts, 'owes'];

            return false;
        });
        $trusts = SecondFactorTrusts::init();
        $trusts->setObjectCollection($trustRows);

        $this->withProfileCollections([
            HilosDbContext::accountOperationAssignments => $assignments,
            HilosDbContext::secondFactorTrusts => $trusts,
            HilosDbContext::users => $users,
            HilosDbContext::userMerges => $merges,
            HilosDbContext::accountDeletions => $deletions,
        ], static function () use ($people, &$reads, &$userKeys, &$mergeSources, &$receiptPages, &$trustOwners): void {
            $firstRead = [
                [HilosDbContext::users, 'offsetGet'],
                [HilosDbContext::users, 'offsetExists'],
                [HilosDbContext::userMerges, 'offsetExists'],
                [HilosDbContext::accountDeletions, 'startedOf'],
            ];
            $memories = [];
            foreach ($people as $userId => $person) {
                $agent = new ProfileMemoryUnitUserAgent((string)$userId);
                self::assertSame([], $reads, 'Construction leaves the database untouched');

                $agent->onStart();
                self::assertSame([
                    [HilosDbContext::accountOperationAssignments, 'mergeGiveOfLoser'],
                    [HilosDbContext::accountOperationAssignments, 'openForOwner'],
                    [HilosDbContext::secondFactorTrusts, 'owes'],
                ], $reads, 'Startup reads merge finishing, open receipts and trust debt');
                $reads = [];

                self::assertFalse($agent->hasWorkInFlight());
                self::assertSame([], $reads, 'Checking idle before a profile read leaves the database untouched');

                $memories[$userId] = $agent->readProfileMemory();
                self::assertSame($person, $memories[$userId]->user());
                self::assertSame($firstRead, $reads, 'The person comes first, then their admission');
                $reads = [];

                self::assertSame($memories[$userId], $agent->readProfileMemory());
                self::assertSame($person, $agent->readProfileMemory()->user());
                self::assertSame([], $reads, 'Repeat reads use the retained row and the remembered admission');
                self::assertFalse($agent->hasWorkInFlight());
                self::assertSame([], $reads, 'Checking idle with a retained row leaves the database untouched');
            }
            self::assertSame([41, 42], $mergeSources);
            self::assertSame([
                [AccountOperationKind::Merge, HilosAgentType::HILOS_USER, '41', 0, 100],
                [AccountOperationKind::Merge, HilosAgentType::HILOS_USER, '42', 0, 100],
            ], $receiptPages);
            self::assertSame([41, 42], $trustOwners);

            $newAgent = new ProfileMemoryUnitUserAgent('41');
            self::assertSame([], $reads);
            $newMemory = $newAgent->readProfileMemory();
            self::assertNotSame($memories[41], $newMemory);
            self::assertSame($people[41], $newMemory->user());
            self::assertSame($firstRead, $reads, 'A new instance looks up the row even if the ORM reuses its View');
            self::assertSame([41, 42, 41], $userKeys);
        });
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
        $users->method('offsetExists')->willReturn(true);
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
        $users->method('offsetExists')->willReturn(true);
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
        $users->method('offsetExists')->willReturn(true);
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
        $deletions = $this->createPartialMock(AccountDeletions::class, ['whereColumnIs', 'startedOf']);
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

    /** Every set follows its own collection: a row created for the person costs one read of that set and none of the others. */
    public function testANewRowOfThePersonRereadsOnlyItsSet(): void
    {
        [$rows, $reads, $epochs] = [new ArrayObject(), new ArrayObject(), new ArrayObject()];
        foreach (self::SETS as $collectionKey => [$class]) {
            $rows[$collectionKey] = $collectionKey === HilosDbContext::secondFactorSettings ? [] : [$this->profileRow($class, 1, 41)];
        }
        $added = [];
        foreach (self::SETS as $collectionKey => [$class]) {
            $added[$collectionKey] = $this->profileRow($class, $collectionKey === HilosDbContext::secondFactorSettings ? 41 : 2, 41);
        }

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), function () use ($rows, $reads, $added): void {
            $memory = new UserProfileMemory(41, $this->createStub(User::class), 0);
            $readAll = static function () use ($memory): array {
                return array_map(static fn (array $set): mixed => $memory->{$set[1]}(), self::SETS);
            };
            $readAll();
            self::assertCount(count(self::SETS), self::taken($reads));

            foreach (self::SETS as $collectionKey => [, , $personColumn]) {
                $row = $added[$collectionKey];
                $rows[$collectionKey] = [...$rows[$collectionKey], $row];
                $memory->noteChange($collectionKey, $row->getIdString(), TableMutationType::Create, [$personColumn => 41], []);
                self::assertSame([], self::taken($reads), "Hearing about {$collectionKey} reads nothing");

                $sets = $readAll();
                self::assertSame([[$collectionKey, 41]], self::taken($reads));
                self::assertSame(
                    $collectionKey === HilosDbContext::secondFactorSettings ? $row : $rows[$collectionKey],
                    $sets[$collectionKey],
                );
            }

            $memory->noteChange(HilosDbContext::identities, '4', TableMutationType::Create, [ObjectIdentity::userId => 41], []);
            $readAll();
            self::assertSame([[HilosDbContext::identities, 41]], self::taken($reads), 'A collection announces a new row by its Object fields');

            $memory->noteChange(HilosDbContext::identities, '3', TableMutationType::Create, [], []);
            $readAll();
            self::assertSame([[HilosDbContext::identities, 41]], self::taken($reads), 'A creation that does not name its person may be theirs');
        });
    }

    /** A fact that leaves the retained rows the person's rows costs no read, however often it arrives. */
    public function testFactsThatChangeNoMembershipReadNothing(): void
    {
        $identity = $this->profileRow(Identity::class, 11, 41);
        [$rows, $reads, $epochs] = [new ArrayObject([HilosDbContext::identities => [$identity]]), new ArrayObject(), new ArrayObject()];

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), function () use ($identity, $reads): void {
            $memory = new UserProfileMemory(41, $this->createStub(User::class), 0);
            $memory->identities();
            self::taken($reads);

            foreach ([
                'another person\'s new row' => ['12', TableMutationType::Create, [EntityIdentity::user_id => 42], []],
                'another person\'s new row, announced from memory' => ['12', TableMutationType::Create, [ObjectIdentity::userId => 42], []],
                'a new row without an owner' => ['13', TableMutationType::Create, [EntityIdentity::user_id => null], []],
                'a row the set already holds' => ['11', TableMutationType::Create, [EntityIdentity::user_id => 41], []],
                'a deletion outside the set' => ['12', TableMutationType::Delete, [EntityIdentity::user_id => 42], []],
                'an edit that keeps the owner' => [
                    '11', TableMutationType::Update, [EntityIdentity::identifier => 'new'], [EntityIdentity::identifier => 'old'],
                ],
                'an edit of a row outside the set' => [
                    '12', TableMutationType::Update, [EntityIdentity::identifier => 'new'], [EntityIdentity::identifier => 'old'],
                ],
                'a move between two other people' => [
                    '12', TableMutationType::Update, [EntityIdentity::user_id => 43], [EntityIdentity::user_id => 42],
                ],
            ] as $case => [$id, $type, $row, $previous]) {
                $memory->noteChange(HilosDbContext::identities, $id, $type, $row, $previous);
                self::assertSame([$identity], $memory->identities());
                self::assertSame([], self::taken($reads), $case);
            }

            $memory->noteChange(HilosDbContext::passkeyCredentials, '21', TableMutationType::Create, [EntityPasskeyCredential::user_id => 41], []);
            self::assertSame([$identity], $memory->identities());
            self::assertSame([], self::taken($reads), 'A set nobody asked for stays unread');
        });
    }

    /** An emptied set is an answer like any other, and a cleared collection questions even that one. */
    public function testDeletingTheLastRowRemembersTheEmptySet(): void
    {
        $rows = new ArrayObject([HilosDbContext::identities => [$this->profileRow(Identity::class, 11, 41)]]);
        [$reads, $epochs] = [new ArrayObject(), new ArrayObject()];
        $later = $this->profileRow(Identity::class, 12, 41);

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), function () use ($rows, $reads, $later): void {
            $memory = new UserProfileMemory(41, $this->createStub(User::class), 0);
            self::assertCount(1, $memory->identities());
            self::taken($reads);

            $rows[HilosDbContext::identities] = [];
            $memory->noteChange(HilosDbContext::identities, '11', TableMutationType::Delete, [], []);
            self::assertSame([], $memory->identities());
            self::assertSame([], $memory->identities());
            self::assertSame([[HilosDbContext::identities, 41]], self::taken($reads));

            $rows[HilosDbContext::identities] = [$later];
            $memory->noteChange(HilosDbContext::identities, '', TableMutationType::Clear, [], []);
            self::assertSame([$later], $memory->identities());
            self::assertSame([[HilosDbContext::identities, 41]], self::taken($reads));
        });
    }

    /** One moved row is lost by one profile and gained by the other, and the repeated fact finds both settled. */
    public function testAMovedRowRereadsTheSetsOfBothPeople(): void
    {
        $kept = $this->profileRow(Identity::class, 12, 42);
        $moved = $this->profileRow(Identity::class, 11, 42);
        $rows = new ArrayObject([HilosDbContext::identities => [$this->profileRow(Identity::class, 11, 41), $kept]]);
        [$reads, $epochs] = [new ArrayObject(), new ArrayObject()];

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), function () use ($rows, $reads, $kept, $moved): void {
            $giver = new UserProfileMemory(41, $this->createStub(User::class), 0);
            $taker = new UserProfileMemory(42, $this->createStub(User::class), 0);
            self::assertCount(1, $giver->identities());
            self::assertSame([$kept], $taker->identities());
            self::taken($reads);

            $rows[HilosDbContext::identities] = [$moved, $kept];
            foreach (['the move' => [[HilosDbContext::identities, 41], [HilosDbContext::identities, 42]], 'its repeat' => []] as $case => $expected) {
                foreach ([$giver, $taker] as $memory) {
                    $memory->noteChange(
                        HilosDbContext::identities, '11', TableMutationType::Update,
                        [EntityIdentity::user_id => 42], [EntityIdentity::user_id => 41],
                    );
                }
                self::assertSame([], $giver->identities());
                self::assertSame([$moved, $kept], $taker->identities());
                self::assertSame($expected, self::taken($reads), $case);
            }
        });
    }

    /** The settings row is keyed by its person, so its id alone decides whose it is. */
    public function testTheSettingsRowIsFollowedByThePersonsKey(): void
    {
        $settings = $this->profileRow(SecondFactorSetting::class, 41, 41);
        [$rows, $reads, $epochs] = [new ArrayObject(), new ArrayObject(), new ArrayObject()];

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), function () use ($rows, $reads, $settings): void {
            $memory = new UserProfileMemory(41, $this->createStub(User::class), 0);
            self::assertNull($memory->secondFactorSettings());
            self::taken($reads);

            foreach ([
                'another person\'s first settings' => ['42', TableMutationType::Create, null, 0],
                'a deletion while there is no row' => ['41', TableMutationType::Delete, null, 0],
                'the person\'s first settings' => ['41', TableMutationType::Create, $settings, 1],
                'the same creation again' => ['41', TableMutationType::Create, $settings, 0],
                'another person\'s deletion' => ['42', TableMutationType::Delete, $settings, 0],
                'the person\'s deletion' => ['41', TableMutationType::Delete, null, 1],
            ] as $case => [$id, $type, $stored, $expectedReads]) {
                $rows[HilosDbContext::secondFactorSettings] = $stored === null ? [] : [$stored];
                $memory->noteChange(HilosDbContext::secondFactorSettings, $id, $type, [], []);
                self::assertSame($stored, $memory->secondFactorSettings(), $case);
                self::assertCount($expectedReads, self::taken($reads), $case);
            }
        });
    }

    /** Rows retained from a dropped copy are detached, so a moved count costs one new read of that set or of the person. */
    public function testAResetCollectionRereadsItsSetAndThePersonsRow(): void
    {
        $before = $this->profileRow(Identity::class, 11, 41);
        $after = $this->profileRow(Identity::class, 11, 41);
        $credential = $this->profileRow(PasskeyCredential::class, 21, 41);
        $personAfter = $this->profileRow(User::class, 41, 41);
        $rows = new ArrayObject([HilosDbContext::identities => [$before], HilosDbContext::passkeyCredentials => [$credential]]);
        [$reads, $epochs] = [new ArrayObject(), new ArrayObject()];

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), function () use (
            $rows, $reads, $epochs, $before, $after, $credential, $personAfter,
        ): void {
            $person = $this->createStub(User::class);
            $memory = new UserProfileMemory(41, $person, 0);
            self::assertSame([$before], $memory->identities());
            self::assertSame([$credential], $memory->passkeyCredentials());
            self::assertSame($person, $memory->user());
            self::taken($reads);

            $rows[HilosDbContext::identities] = [$after];
            $epochs[HilosDbContext::identities] = 1;
            self::assertSame($after, $memory->identities()[0]);
            self::assertSame($after, $memory->identities()[0]);
            self::assertSame([$credential], $memory->passkeyCredentials());
            self::assertSame($person, $memory->user());
            self::assertSame([[HilosDbContext::identities, 41]], self::taken($reads));

            $rows[HilosDbContext::users] = [$personAfter];
            $epochs[HilosDbContext::users] = 1;
            self::assertSame($personAfter, $memory->user());
            self::assertSame($personAfter, $memory->user());
            self::assertSame([[HilosDbContext::users, 41]], self::taken($reads));

            $rows[HilosDbContext::identities] = static function () use ($epochs, $before): array {
                $epochs[HilosDbContext::identities] = 3;

                return [$before];
            };
            $epochs[HilosDbContext::identities] = 2;
            self::assertSame($before, $memory->identities()[0]);
            $rows[HilosDbContext::identities] = [$after];
            self::assertSame($after, $memory->identities()[0], 'A reset during the read leaves nothing to trust');
            self::taken($reads);

            $rows[HilosDbContext::users] = [];
            $epochs[HilosDbContext::users] = 2;
            foreach (['first', 'second'] as $attempt) {
                try {
                    $memory->user();
                    self::fail("The person is gone on the {$attempt} attempt");
                } catch (ItemNotFoundException) {
                    self::assertSame([[HilosDbContext::users, 41]], self::taken($reads));
                }
            }
        });
    }

    /** The remembered admission stands until a fact or a reset may change it, and asking again keeps the sets already read. */
    public function testTheAdmissionIsAskedAgainOnlyWhenItMayHaveChanged(): void
    {
        $identity = $this->profileRow(Identity::class, 11, 41);
        $person = $this->profileRow(User::class, 41, 41);
        $rows = new ArrayObject([
            HilosDbContext::users => [$person],
            HilosDbContext::identities => [$identity],
        ]);
        [$reads, $epochs] = [new ArrayObject(), new ArrayObject()];
        $merge = $this->profileRow(UserMerge::class, 41, 41);
        $lookupFails = false;
        $assignments = $this->createMock(AccountOperationAssignments::class);
        $assignments->method('mergeGiveOfLoser')->willReturnCallback(static function () use (&$lookupFails): null {
            return $lookupFails ? throw new DatabaseException('Fixture merge lookup failed') : null;
        });
        $collections = [HilosDbContext::accountOperationAssignments => $assignments, ...$this->recordedCollections($rows, $reads, $epochs)];

        $this->withProfileCollections($collections, static function () use (
            $rows, $reads, $epochs, $identity, $person, $merge, &$lookupFails,
        ): void {
            $agent = new ProfileMemoryUnitUserAgent('41');
            $memory = $agent->readProfileMemory();
            self::assertSame(self::ADMISSION, self::taken($reads));
            $memory->identities();
            self::taken($reads);

            [$users, $merges, $deletions] = [HilosDbContext::users, HilosDbContext::userMerges, HilosDbContext::accountDeletions];
            [$create, $update, $delete, $clear] = [
                TableMutationType::Create, TableMutationType::Update, TableMutationType::Delete, TableMutationType::Clear,
            ];
            foreach ([
                'the person deleted' => [$users, '41', $delete, [], [], true],
                'the people cleared' => [$users, '', $clear, [], [], true],
                'the person merged' => [$merges, '41', $create, [EntityUserMerge::user_id => 41], [], true],
                'a merge removed without saying whose' => [$merges, '41', $delete, [], [], true],
                'a merge moved away from the person' => [
                    $merges, '41', $update, [EntityUserMerge::user_id => 42], [EntityUserMerge::user_id => 41], true,
                ],
                'the merges cleared' => [$merges, '', $clear, [], [], true],
                'a deletion started without saying whose' => [$deletions, '71', $update, [EntityAccountDeletion::started_at => 1], [], true],
                'the deletions cleared' => [$deletions, '', $clear, [], [], true],
                'the person edited' => [$users, '41', $update, [EntityUser::name => 'New'], [EntityUser::name => 'Old'], false],
                'another person deleted' => [$users, '42', $delete, [], [], false],
                'another person merged into this one' => [
                    $merges, '42', $create, [EntityUserMerge::user_id => 42, EntityUserMerge::survivor_user_id => 41], [], false,
                ],
                'another person\'s deletion requested' => [$deletions, '72', $create, [EntityAccountDeletion::user_id => 42], [], false],
                'a sign-in method moved elsewhere' => [
                    HilosDbContext::identities, '12', $update, [EntityIdentity::user_id => 43], [EntityIdentity::user_id => 42], false,
                ],
            ] as $case => [$collectionKey, $id, $type, $row, $previous, $asks]) {
                $memory->noteChange($collectionKey, $id, $type, $row, $previous);
                self::assertSame($memory, $agent->readProfileMemory(), $case);
                self::assertSame([$identity], $memory->identities(), $case);
                self::assertSame($asks ? self::ADMISSION : [], self::taken($reads), $case);
                $agent->readProfileMemory();
                self::assertSame([], self::taken($reads), $case);
                // The people facts that question the admission are the ones that take the person's row away.
                self::assertSame($person, $memory->user(), $case);
                self::assertSame($asks && $collectionKey === $users ? [[$users, 41]] : [], self::taken($reads), $case);
            }

            foreach ([$users, $merges, $deletions] as $collectionKey) {
                $epochs[$collectionKey] = 1;
                self::assertSame($memory, $agent->readProfileMemory());
                self::assertSame(self::ADMISSION, self::taken($reads), "{$collectionKey} reset");
            }

            $rows[HilosDbContext::userMerges] = [$merge];
            $memory->noteChange($merges, '41', $create, [EntityUserMerge::user_id => 41], []);
            foreach (['first', 'second'] as $attempt) {
                try {
                    $agent->readProfileMemory();
                    self::fail("A merged person has no profile on the {$attempt} attempt");
                } catch (ValidationException) {
                    self::assertSame([self::ADMISSION[0], self::ADMISSION[1]], self::taken($reads));
                }
            }
            $rows[HilosDbContext::userMerges] = [];
            $rebuilt = $agent->readProfileMemory();
            self::assertNotSame($memory, $rebuilt, 'A refusal drops the memory');

            $lookupFails = true;
            $agent->onStart();
            try {
                $agent->readProfileMemory();
                self::fail('An agent that cannot tell whether it finishes a merge remembers no admission');
            } catch (DatabaseException $failure) {
                self::assertSame('Fixture merge lookup failed', $failure->getMessage());
            }
        });
    }

    /** Another person gets null without a read; the owner's acceptances come from memory, empty included, and admission refusals keep their type. */
    public function testProfileLegalAcceptancesUsesOwnerMemoryAndSkipsAnotherPerson(): void
    {
        $person = $this->profileRow(User::class, 41, 41);
        $acceptance = $this->profileRow(LegalAcceptance::class, 101, 41);
        $merge = $this->profileRow(UserMerge::class, 41, 41);
        $rows = new ArrayObject([
            HilosDbContext::users => [$person],
            HilosDbContext::legalAcceptances => [$acceptance],
        ]);
        $reads = new ArrayObject();
        $epochs = new ArrayObject();

        $this->withProfileCollections($this->recordedCollections($rows, $reads, $epochs), static function () use (
            $rows, $reads, $epochs, $acceptance, $merge,
        ): void {
            $agent = new ProfileMemoryUnitUserAgent('41');

            self::assertNull($agent->profileLegalAcceptances(42));
            self::assertSame([], self::taken($reads));

            self::assertSame([$acceptance], $agent->profileLegalAcceptances(41));
            self::assertSame([...self::ADMISSION, [HilosDbContext::legalAcceptances, 41]], self::taken($reads));

            self::assertSame([$acceptance], $agent->profileLegalAcceptances(41));
            self::assertSame([], self::taken($reads));

            $rows[HilosDbContext::legalAcceptances] = [];
            $epochs[HilosDbContext::legalAcceptances] = 1;
            self::assertSame([], $agent->profileLegalAcceptances(41));
            self::assertSame([[HilosDbContext::legalAcceptances, 41]], self::taken($reads));

            self::assertSame([], $agent->profileLegalAcceptances(41));
            self::assertSame([], self::taken($reads));

            $rows[HilosDbContext::userMerges] = [$merge];
            $epochs[HilosDbContext::userMerges] = 1;
            try {
                $agent->profileLegalAcceptances(41);
                self::fail('A merged person must not read legal acceptances');
            } catch (ValidationException) {
                self::assertSame([self::ADMISSION[0], self::ADMISSION[1]], self::taken($reads));
            }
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
     * The people, the ten sets and the two collections of the admission over rows the case may replace.
     *
     * @param ArrayObject<string, list<DbItem>|Closure(): list<DbItem>> $rows Stored rows by collection
     * @param ArrayObject<int, array{string, int}> $reads Filled with the collection and the person of every read
     * @param ArrayObject<string, int> $epochs Holding counts by collection, zero when absent
     * @return array<string, DbCollection> Collections by key
     */
    private function recordedCollections(ArrayObject $rows, ArrayObject $reads, ArrayObject $epochs): array
    {
        $read = static function (string $collectionKey, int $userId, ?string $as = null) use ($rows, $reads): array {
            $reads[] = [$as ?? $collectionKey, $userId];
            $stored = $rows[$collectionKey] ?? [];

            return array_values(array_filter(
                $stored instanceof Closure ? $stored() : $stored,
                static fn (DbItem $row): bool => $row->userId === $userId,
            ));
        };

        $collections = [];
        foreach ([
            HilosDbContext::identities => Identities::class,
            HilosDbContext::passkeyCredentials => PasskeyCredentials::class,
            HilosDbContext::secondFactorResets => SecondFactorResets::class,
            HilosDbContext::accountDeletions => AccountDeletions::class,
            HilosDbContext::notificationPreferences => NotificationPreferences::class,
            HilosDbContext::pushSubscriptions => PushSubscriptions::class,
            HilosDbContext::legalAcceptances => LegalAcceptances::class,
        ] as $collectionKey => $class) {
            $finder = $collectionKey === HilosDbContext::legalAcceptances ? 'ofUser' : 'whereColumnIs';
            $collection = $this->createPartialMock($class, [
                $finder, 'holdingEpoch', ...($collectionKey === HilosDbContext::accountDeletions ? ['startedOf'] : []),
            ]);
            $collection->method($finder)->willReturnCallback(static function (int|string ...$arguments) use (
                $collection, $collectionKey, $read,
            ): DbCollection {
                $set = $collection::initEmpty();
                foreach ($read($collectionKey, array_last($arguments)) as $row) {
                    $set->add($row);
                }

                return $set;
            });
            $collections[$collectionKey] = $collection;
        }
        $collections[HilosDbContext::accountDeletions]->method('startedOf')->willReturnCallback(
            static function (int $userId) use ($reads): null {
                $reads[] = ['accountDeletions started', $userId];

                return null;
            },
        );
        foreach ([
            HilosDbContext::secondFactors => SecondFactors::class,
            HilosDbContext::secondFactorBackupCodes => SecondFactorBackupCodes::class,
        ] as $collectionKey => $class) {
            $collection = $this->createMock($class);
            $collection->method('listByUser')->willReturnCallback(static fn (int $userId): array => $read($collectionKey, $userId));
            $collections[$collectionKey] = $collection;
        }
        foreach ([
            HilosDbContext::secondFactorSettings => SecondFactorSettings::class,
            HilosDbContext::userMerges => UserMerges::class,
        ] as $collectionKey => $class) {
            $collection = $this->createMock($class);
            $collection->method('offsetExists')->willReturnCallback(static fn (mixed $key): bool => $read($collectionKey, $key) !== []);
            $collection->method('offsetGet')->willReturnCallback(static fn (): DbItem => $rows[$collectionKey][0]);
            $collections[$collectionKey] = $collection;
        }
        $users = $this->createMock(Users::class);
        $users->method('offsetExists')->willReturnCallback(static fn (): bool => $rows[HilosDbContext::users] !== []);
        $users->method('offsetGet')->willReturnCallback(static fn (mixed $key): DbItem =>
            $read(HilosDbContext::users, $key)[0] ?? throw new ItemNotFoundException(Users::class, $key));
        $collections[HilosDbContext::users] = $users;

        foreach ($collections as $collectionKey => $collection) {
            $collection->method('holdingEpoch')->willReturnCallback(static fn (): int => $epochs[$collectionKey] ?? 0);
        }

        return $collections;
    }

    /**
     * @param ArrayObject<int, array{string, int}> $reads Reads recorded so far, emptied here
     * @return list<array{string, int}> Collection and person of each read since the last call
     */
    private static function taken(ArrayObject $reads): array
    {
        return $reads->exchangeArray([]);
    }

    /**
     * @param array<string, DbCollection> $collections View collections required by the case; the person is
     *     neither merged nor being erased unless the case says so
     * @param callable(): void $check Assertions run against the test context
     */
    private function withProfileCollections(array $collections, callable $check): void
    {
        $collections += [
            HilosDbContext::userMerges => $this->createStub(UserMerges::class),
            HilosDbContext::accountDeletions => $this->createStub(AccountDeletions::class),
        ];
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

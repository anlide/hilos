<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Users;

use ArrayObject;
use Hilos\Auth\AccountOperation\AccountMergeAdmissionManifest;
use Hilos\Auth\AccountOperation\AccountMergeChoice;
use Hilos\Auth\AccountOperation\AccountMergeCleanupResult;
use Hilos\Auth\AccountOperation\AccountMergeDuty;
use Hilos\Auth\AccountOperation\AccountMergeGiveResult;
use Hilos\Auth\AccountOperation\AccountMergePreparationResult;
use Hilos\Auth\AccountOperation\AccountMergeStage;
use Hilos\Auth\AccountOperation\AccountOperationAssignmentPayload;
use Hilos\Auth\AccountOperation\AccountOperationKind;
use Hilos\Auth\AccountOperation\AccountOperationOwnerAddress;
use Hilos\Database\Identity\PasswordFate;
use Hilos\Database\View\Collection\AccountOperations;
use Hilos\Database\View\Collection\AccountOperationResults;
use Hilos\Database\View\Item\AccountOperation as ViewAccountOperation;
use Hilos\Database\View\Item\AccountOperationAssignment;
use Hilos\Database\View\Item\AccountOperationResult;
use Hilos\Auth\AccountOperation\DTO\AccountOperationAskSignalData;
use Hilos\Auth\AccountOperation\DTO\AccountMergePersonalHandoverSignalData;
use Hilos\Auth\AccountOperation\Exception\AccountErasingException;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Exception\AgentException;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Exception\AgentIndexRequiredException;
use Hilos\Core\Agent\Exception\InvalidAgentIndexException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\Exception\CreateNotAllowedException;
use Hilos\Core\TruthSource\Exception\WriteNotAllowedException;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Actions\Item\IdentityActions;
use Hilos\Database\Entity\Item\AccountDeletion as EntityAccountDeletion;
use Hilos\Database\Entity\Item\AccountOperation;
use Hilos\Database\Entity\Item\Identity as EntityIdentity;
use Hilos\Database\Entity\Item\UserMerge;
use Hilos\Database\Exception\View\Collection\ItemNotFoundException;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Object\Item\Identity as ObjectIdentity;
use Hilos\Database\Object\Item\PasskeyCredential as ObjectPasskeyCredential;
use Hilos\Database\Object\Item\PushSubscription as ObjectPushSubscription;
use Hilos\Database\Object\Item\User as ObjectUser;
use Hilos\Database\View\Collection\AccountDeletions;
use Hilos\Database\View\Collection\AccountOperationAssignments;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Collection\Identities;
use Hilos\Database\View\Collection\PasskeyCredentials;
use Hilos\Database\View\Collection\PushSubscriptions;
use Hilos\Database\View\Collection\UserMerges;
use Hilos\Database\View\Collection\Users;
use Hilos\Database\View\Item\AccountDeletion;
use Hilos\Database\View\Item\DbItem;
use Hilos\Database\View\Item\Identity;
use Hilos\Database\View\Item\PasskeyCredential;
use Hilos\Database\View\Item\PushSubscription;
use Hilos\Database\View\Item\User;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Push\PushSubscriptionAction;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\Agent\AbstractUserAgentDaemon;
use Hilos\Users\Agent\UserProfileMemory;
use Hilos\Users\Agent\UserProfileMemoryChangeSubscriber;
use Hilos\Users\DTO\UserIdentityProviderNameWriteSignalData;
use Hilos\Users\DTO\UserPushEndpointGoneSignalData;
use Hilos\Users\DTO\UserPushReleaseSignalData;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The person agent claims its own row and sets without taking the libraries' creation rights. */
final class AbstractUserAgentTest extends TestCase
{
    /** The sources the agent answers for: the collection and the column a declaration joins it by. */
    private const array OWNED_SOURCES = [
        [HilosDbContext::identities, ObjectIdentity::userId],
        [HilosDbContext::passkeyCredentials, ObjectPasskeyCredential::userId],
        [HilosDbContext::pushSubscriptions, ObjectPushSubscription::userId],
        [HilosDbContext::users, ObjectUser::id],
    ];

    protected function tearDown(): void
    {
        $agentId = HilosAgentType::HILOS_USER . ':42';
        TruthSourceRegistry::unregisterAgent($agentId);
        SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($agentId));
        SourceInterestRegistry::readsWhatItMounts();
        ExecutionContext::setCurrentAgentId(null);

        parent::tearDown();
    }

    public function testPositiveIndexIsUsedForEveryClaim(): void
    {
        $agent = new TestUserAgent('42');
        $daemon = new TestUserAgentDaemon('42');

        self::assertSame(HilosAgentType::HILOS_USER, $agent->getType());
        self::assertSame('42', $agent->getIndex());
        self::assertSame($agent->getId(), $daemon->getId());
        self::assertSame(['42'], $agent->ownedDbRowKeys(HilosDbContext::users));
        foreach (array_keys(TestUserAgent::OWNS_DB_SET) as $collection) {
            self::assertSame(
                in_array($collection, [HilosDbContext::accountOperationResults, HilosDbContext::accountMergeCopies], true)
                    ? 'hilos_user:42' : '42',
                $agent->ownedDbSetKey($collection),
            );
        }
    }

    public function testMissingIndexIsRefused(): void
    {
        $this->expectException(AgentIndexRequiredException::class);

        new TestUserAgent('');
    }

    #[DataProvider('invalidIndices')]
    public function testInvalidIndexIsRefused(string $index): void
    {
        $this->expectException(InvalidAgentIndexException::class);

        new TestUserAgent($index);
    }

    #[DataProvider('invalidIndices')]
    public function testInvalidDaemonIndexIsRefused(string $index): void
    {
        $this->expectException(InvalidAgentIndexException::class);

        new TestUserAgentDaemon($index);
    }

    /**
     * @return iterable<string, array{string}> Invalid agent indices
     */
    public static function invalidIndices(): iterable
    {
        yield 'zero' => ['0'];
        yield 'padded' => ['00042'];
        yield 'negative' => ['-1'];
        yield 'text' => ['person'];
        yield 'decimal' => ['1.5'];
    }

    public function testDeclaredClaimsHaveExactlyTheAgreedWidthsAndOperations(): void
    {
        self::assertSame([HilosDbContext::users], array_keys(TestUserAgent::OWNS_DB_ROWS));
        self::assertSame([TruthSourceOperation::Update, TruthSourceOperation::Remove], TestUserAgent::OWNS_DB_ROWS[HilosDbContext::users]);
        self::assertSame([
            HilosDbContext::identities,
            HilosDbContext::passkeyCredentials,
            HilosDbContext::secondFactors,
            HilosDbContext::secondFactorBackupCodes,
            HilosDbContext::secondFactorResets,
            HilosDbContext::secondFactorSettings,
            HilosDbContext::secondFactorTrusts,
            HilosDbContext::stepUps,
            HilosDbContext::accountDeletions,
            HilosDbContext::legalAcceptances,
            HilosDbContext::userPhotos,
            HilosDbContext::notifications,
            HilosDbContext::notificationPreferences,
            HilosDbContext::pushSubscriptions,
            HilosDbContext::userRenames,
            HilosDbContext::userMerges,
            HilosDbContext::accountOperationResults,
            HilosDbContext::accountMergeCopies,
            HilosDbContext::accountMergeFences,
        ], array_keys(TestUserAgent::OWNS_DB_SET));
        foreach (self::borrowedSets() as $collection) {
            $operations = in_array($collection, [HilosDbContext::secondFactors, HilosDbContext::secondFactorBackupCodes,
                HilosDbContext::secondFactorResets, HilosDbContext::secondFactorTrusts], true)
                ? [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove]
                : [TruthSourceOperation::Update, TruthSourceOperation::Remove];
            self::assertSame($operations, TestUserAgent::OWNS_DB_SET[$collection]);
        }
        foreach ([HilosDbContext::identities, HilosDbContext::passkeyCredentials] as $collection) {
            self::assertSame(
                [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove],
                TestUserAgent::OWNS_DB_SET[$collection],
            );
        }
        self::assertSame(
            [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove],
            TestUserAgent::OWNS_DB_SET[HilosDbContext::userRenames],
        );
        self::assertSame([TruthSourceOperation::Remove], TestUserAgent::OWNS_DB_SET[HilosDbContext::legalAcceptances]);
        self::assertSame(
            [TruthSourceOperation::Add, TruthSourceOperation::Update, TruthSourceOperation::Remove],
            TestUserAgent::OWNS_DB_SET[HilosDbContext::secondFactorSettings],
        );
        self::assertSame(TruthSourceOperation::ALL, TestUserAgent::OWNS_DB_SET[HilosDbContext::stepUps]);
        self::assertSame(TruthSourceOperation::ALL, TestUserAgent::OWNS_DB_SET[HilosDbContext::notificationPreferences]);
        self::assertSame(TruthSourceOperation::ALL, TestUserAgent::OWNS_DB_SET[HilosDbContext::userPhotos]);
        self::assertSame(
            [TruthSourceOperation::Add, TruthSourceOperation::Remove],
            TestUserAgent::OWNS_DB_SET[HilosDbContext::accountOperationResults],
        );
        self::assertSame([TruthSourceOperation::Add, TruthSourceOperation::Remove],
            TestUserAgent::OWNS_DB_SET[HilosDbContext::accountMergeCopies]);
        self::assertSame([TruthSourceOperation::Add, TruthSourceOperation::Update],
            TestUserAgent::OWNS_DB_SET[HilosDbContext::accountMergeFences]);
        self::assertSame([], TestUserAgent::OWNS_DB);
        self::assertSame(
            [
                HilosDbContext::sessions,
                HilosDbContext::secondFactorTrustRestrictions,
                HilosDbContext::accountOperationAssignments,
                HilosDbContext::accountOperations,
                HilosDbContext::notificationDeliveries,
            ],
            TestUserAgent::READS_DB,
        );
        self::assertSame([], TestUserAgent::OWNS_RT);
        self::assertSame([], TestUserAgent::OWNS_RT_ROWS);
        self::assertSame([], TestUserAgent::OWNS_RT_SET);
    }

    public function testRegistryGrantsThePersonButRejectsAnotherSetAndCreation(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbRows($agent);
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        TruthSourceRegistry::checkCanWriteItem(HilosDbContext::users, '42', static fn (): array => [], TruthSourceOperation::Update);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::userRenames, static fn (): array => ['42']);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::secondFactorSettings, static fn (): array => ['42']);
        TruthSourceRegistry::checkCanWriteItem(
            HilosDbContext::secondFactorSettings,
            '42',
            static fn (): array => ['42'],
            TruthSourceOperation::Update,
        );
        TruthSourceRegistry::checkCanCreate(HilosDbContext::stepUps, static fn (): array => ['42']);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::notificationPreferences, static fn (): array => ['42']);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::accountOperationResults, static fn (): array => ['hilos_user:42']);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::accountMergeCopies, static fn (): array => ['hilos_user:42']);
        TruthSourceRegistry::checkCanWriteItem(
            HilosDbContext::accountMergeCopies, '1', static fn (): array => ['hilos_user:42'], TruthSourceOperation::Remove,
        );
        TruthSourceRegistry::checkCanWriteItem(
            HilosDbContext::accountOperationResults,
            '1',
            static fn (): array => ['hilos_user:42'],
            TruthSourceOperation::Remove,
        );
        foreach ([TruthSourceOperation::Update, TruthSourceOperation::Remove] as $operation) {
            TruthSourceRegistry::checkCanWriteItem(HilosDbContext::stepUps, '1', static fn (): array => ['42'], $operation);
        }
        foreach (self::borrowedSets() as $collection) {
            TruthSourceRegistry::checkCanWriteItem($collection, '1', static fn (): array => ['42'], TruthSourceOperation::Update);
            TruthSourceRegistry::checkCanWriteItem($collection, '1', static fn (): array => ['42'], TruthSourceOperation::Remove);
            if (in_array($collection, [HilosDbContext::secondFactors, HilosDbContext::secondFactorBackupCodes,
                HilosDbContext::secondFactorResets, HilosDbContext::secondFactorTrusts], true)) {
                TruthSourceRegistry::checkCanCreate($collection, static fn (): array => ['42']);
                try {
                    TruthSourceRegistry::checkCanCreate($collection, static fn (): array => ['43']);
                    self::fail('The personal owner cannot create in another set');
                } catch (CreateNotAllowedException) {
                    self::assertTrue(TruthSourceRegistry::hasCreateSource($collection));
                }
            } else {
                self::assertFalse(TruthSourceRegistry::hasCreateSource($collection));
            }
        }

        $this->expectException(WriteNotAllowedException::class);
        TruthSourceRegistry::checkCanWriteItem(
            HilosDbContext::notifications,
            '2',
            static fn (): array => ['43'],
            TruthSourceOperation::Update,
        );
    }

    public function testThePersonRemovesItsOwnRowAfterTheSwitch(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbRows($agent);
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        TruthSourceRegistry::checkCanWriteItem(HilosDbContext::users, '42', static fn (): array => [], TruthSourceOperation::Remove);
        self::assertSame([TruthSourceOperation::Update, TruthSourceOperation::Remove], TestUserAgent::OWNS_DB_ROWS[HilosDbContext::users]);
    }

    public function testRenameJournalRowsOfAnotherPersonAreNotCreated(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        $this->expectException(CreateNotAllowedException::class);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::userRenames, static fn (): array => ['43']);
    }

    public function testSecondFactorSettingsOfAnotherPersonAreNotCreated(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        $this->expectException(CreateNotAllowedException::class);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::secondFactorSettings, static fn (): array => ['43']);
    }

    public function testStepUpConfirmationsOfAnotherPersonAreNotCreated(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        $this->expectException(CreateNotAllowedException::class);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::stepUps, static fn (): array => ['43']);
    }

    public function testNotificationPreferencesOfAnotherPersonAreNotCreated(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        $this->expectException(CreateNotAllowedException::class);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::notificationPreferences, static fn (): array => ['43']);
    }

    public function testPhotoRowsOfAnotherPersonAreNotCreated(): void
    {
        SourceInterestRegistry::readsWhatIsDelivered();
        $agent = new TestUserAgent('42');
        OwnershipDeclaration::claimDbSet($agent);
        ExecutionContext::setCurrentAgentId($agent->getId());

        $this->expectException(CreateNotAllowedException::class);
        TruthSourceRegistry::checkCanCreate(HilosDbContext::userPhotos, static fn (): array => ['43']);
    }

    public function testTheStepUpClaimMayAddSoItIsNotBorrowed(): void
    {
        self::assertNotContains(HilosDbContext::stepUps, OwnershipDeclaration::borrowedDbCollectionsOf(TestUserAgent::class));
        self::assertNotContains(HilosDbContext::userPhotos, OwnershipDeclaration::borrowedDbCollectionsOf(TestUserAgent::class));
        self::assertNotContains(HilosDbContext::secondFactorTrusts, OwnershipDeclaration::borrowedDbCollectionsOf(TestUserAgent::class));
    }

    public function testEveryEditFrameIsAddressedByThePersonId(): void
    {
        foreach (TestUserAgent::AGENT_SIGNALS as $name => $config) {
            self::assertSame(
                in_array($name, [HilosSignalConstants::HILOS_USER_ACCOUNT_OPERATION_STEP,
                    HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_HANDOVER,
                    HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_PERSONAL_HANDOVER], true) ? 'ownerIndex' : 'userId',
                $config[AgentSignalConfigKey::INDEX_FIELD],
            );
        }
    }

    public function testAnAccountOperationStepCannotRetargetAnotherPersonsAgent(): void
    {
        $this->expectException(AgentException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new AccountOperationAskSignalData(1, AccountOperation::INITIAL_STAGE, 1, '43')),
            'coordinator',
            HilosSignalConstants::HILOS_USER_ACCOUNT_OPERATION_STEP,
        );
    }

    public function testAnAccountOperationStepRefusesAnUnparsedPayload(): void
    {
        $this->expectException(InvalidAgentSignalPayloadException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new SignalData()),
            'coordinator',
            HilosSignalConstants::HILOS_USER_ACCOUNT_OPERATION_STEP,
        );
    }

    public function testAMergeHandoverRefusesAnUnparsedPayload(): void
    {
        $this->expectException(InvalidAgentSignalPayloadException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new SignalData()),
            'agent/hilos_user#43',
            HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_HANDOVER,
        );
    }

    public function testAPersonalMergeHandoverRefusesAnUnparsedPayload(): void
    {
        $this->expectException(InvalidAgentSignalPayloadException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new SignalData()),
            'agent/hilos_user#43',
            HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_PERSONAL_HANDOVER,
        );
    }

    public function testAPersonalMergeHandoverCannotRetargetAnotherPersonsAgent(): void
    {
        $this->expectException(AgentException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new AccountMergePersonalHandoverSignalData(1, AccountMergeStage::Go->value, 1, '43', [])),
            'agent/hilos_user#44',
            HilosSignalConstants::HILOS_USER_ACCOUNT_MERGE_PERSONAL_HANDOVER,
        );
    }

    public function testADeadEndpointReportCannotRetargetAnotherPersonsAgent(): void
    {
        $this->expectException(AgentException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new UserPushEndpointGoneSignalData(43, 91, 1)),
            'push-channel',
            HilosSignalConstants::HILOS_USER_PUSH_ENDPOINT_GONE,
        );
    }

    public function testADeadEndpointReportRefusesAnUnparsedPayloadBeforeReadingIt(): void
    {
        $this->expectException(InvalidAgentSignalPayloadException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new SignalData(['userId' => 42, 'subscriptionId' => 91, 'lastSeenAt' => null])),
            'push-channel',
            HilosSignalConstants::HILOS_USER_PUSH_ENDPOINT_GONE,
        );
    }

    public function testAReleaseCannotRetargetAnotherPersonsAgent(): void
    {
        $this->expectException(AgentException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new UserPushReleaseSignalData(
                43, 91, 'https://push.example/release', 44, 'pk', 'auth', null,
                HilosSignalConstants::HILOS_USER_PUSH_RELEASE_DONE, 'accept-release', null, PushSubscriptionAction::SUBSCRIBE, null,
            )),
            'notifications-library',
            HilosSignalConstants::HILOS_USER_PUSH_RELEASE,
        );
    }

    public function testAReleaseRefusesAnUnparsedPayloadBeforeReadingIt(): void
    {
        $this->expectException(InvalidAgentSignalPayloadException::class);

        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new SignalData(['userId' => 42, 'subscriptionId' => 91, 'endpoint' => 'https://push.example/release'])),
            'notifications-library',
            HilosSignalConstants::HILOS_USER_PUSH_RELEASE,
        );
    }

    public function testDeletingThePersonsOwnRowAsksTheAgentToStop(): void
    {
        $agent = new TestUserAgent('42');

        $agent->onSignalDbSyncDeleted(
            new DbSyncDeletedSignalData(HilosDbContext::users, '42'),
            'db',
            SignalConstants::DB_SYNC_DELETED,
        );

        self::assertTrue($agent->shouldStop());
    }

    /**
     * @param string $state Owner, identity or write state at delivery
     * @param string $reported Name supplied by the exchange
     * @param bool $writes Whether the item action must run
     * @param bool $logs Whether the background refusal must be logged
     */
    #[DataProvider('providerNameDeliveries')]
    public function testProviderNameReportsRespectTheCapturedIdentity(string $state, string $reported, bool $writes, bool $logs): void
    {
        $previousDb = Hilos::$db;
        $actions = $this->createMock(IdentityActions::class);
        $write = $actions->expects($writes ? self::once() : self::never())->method('rememberProviderName');
        if ($writes) {
            $write->with('New name');
        }
        if ($state === 'write failure') {
            $write->willThrowException(new ValidationException('Metadata write refused'));
        }
        $fields = [
            'userId' => $state === 'foreign' ? 43 : 42,
            'type' => $state === 'password' ? IdentityType::PASSWORD : IdentityType::OAUTH,
            'providerName' => 'Known name',
            'actions' => $actions,
        ];
        $row = $this->createMock(Identity::class);
        $row->method('__get')->willReturnCallback(static fn (string $key): mixed => $fields[$key]);
        $rows = new ArrayObject($state === 'missing' ? [] : [$state === 'recreated' ? 92 : 91 => $row]);
        $identities = $this->createMock(Identities::class);
        $identities->method('offsetExists')->willReturnCallback(static fn (mixed $key): bool => $rows->offsetExists($key));
        $identities->method('offsetGet')->willReturnCallback(static fn (mixed $key): mixed => $rows[$key]);
        $identities->expects(self::never())->method('findByIdentity');
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $collections = [
            HilosDbContext::users => new ArrayObject($state === 'erased' ? [] : [42 => (object)[]]),
            HilosDbContext::userMerges => new ArrayObject($state === 'merged' ? [42 => (object)[]] : []),
            HilosDbContext::accountDeletions => $this->createStub(AccountDeletions::class),
            HilosDbContext::identities => $identities,
        ];
        $db->method('__get')->willReturnCallback(static fn (string $key): mixed => $collections[$key]);
        Hilos::$db = $db;
        $agent = $this->getMockBuilder(AbstractUserAgent::class)->setConstructorArgs(['42'])
            ->onlyMethods(['logAgentError', 'sendToAgent'])->getMock();
        $agent->expects($logs ? self::once() : self::never())->method('logAgentError');
        $agent->expects(self::never())->method('sendToAgent');
        try {
            $agent->onSignalAgent(
                new AgentSignalData(new UserIdentityProviderNameWriteSignalData(42, 91, $reported)),
                'users-library',
                HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE,
            );
            self::assertSame('Known name', $row->providerName);
            if ($state === 'recreated') {
                self::assertSame($row, $rows[92], 'A replacement at the former provider:subject is untouched');
            }
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /** @return iterable<string, array{string, string, bool, bool}> Captured-row and metadata outcomes */
    public static function providerNameDeliveries(): iterable
    {
        yield 'changed' => ['present', ' New name ', true, false];
        yield 'repeated' => ['present', ' Known name ', false, false];
        yield 'blank' => ['present', " \t\n", false, false];
        yield 'empty' => ['present', '', false, false];
        foreach (['foreign', 'password', 'missing', 'recreated', 'erased', 'merged'] as $state) {
            yield $state => [$state, 'New name', false, true];
        }
        yield 'write failure' => ['write failure', 'New name', true, true];
    }

    public function testProviderNameReportCannotRetargetAnotherPersonsAgent(): void
    {
        $this->expectException(AgentException::class);
        new TestUserAgent('42')->onSignalAgent(
            new AgentSignalData(new UserIdentityProviderNameWriteSignalData(43, 91, 'Name')),
            'users-library',
            HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE,
        );
    }

    public function testProviderNameRouteHydratesThePayloadAndKeepsItsReceipt(): void
    {
        $router = $this->getMockBuilder(SignalRouter::class)->onlyMethods(['hilosClass'])->getMock();
        $router->method('hilosClass')->willReturn(TestUserAgentHilos::class);
        $payload = new AgentSignalData(new SignalData(['userId' => 42, 'identityId' => 91, 'providerName' => 'Name']), 701);
        self::assertEquals([new AgentDestination(HilosAgentType::HILOS_USER, '42')], $router->getDestinations(new SignalDTO(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE), $payload,
        )));
        $hydrated = $router->createAgentSignalPayloadDTO(HilosSignalConstants::HILOS_USER_IDENTITY_PROVIDER_NAME_WRITE, $payload);
        self::assertInstanceOf(UserIdentityProviderNameWriteSignalData::class, $hydrated->data);
        self::assertSame($payload->data->toArray(), $hydrated->data->toArray());
        self::assertSame(701, $hydrated->receiptId);
        self::assertEquals($hydrated, AgentSignalData::fromArray($hydrated->toArray()));
    }

    public function testAMergeRowAloneDoesNotAskTheAgentToStop(): void
    {
        $previousDb = Hilos::$db;
        $assignments = $this->createStub(AccountOperationAssignments::class);
        $assignments->method('mergeGiveOfLoser')->willReturn(null);
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->with(HilosDbContext::accountOperationAssignments)->willReturn($assignments);
        Hilos::$db = $db;
        try {
            $agent = new TestUserAgent('42');
            $agent->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::userMerges, '42', [
                    UserMerge::user_id => 42,
                    UserMerge::survivor_user_id => 7,
                ]),
                'db',
                SignalConstants::DB_SYNC_CREATED,
            );
            self::assertFalse($agent->shouldStop());
            self::assertFalse($agent->hasWorkInFlight());
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /** @param bool $cleaned Whether the exact cleanup fact already exists */
    #[DataProvider('sourceFinishingStates')]
    public function testPreparedSourceMergeFactKeepsTheAgentAndOnlyPendingCleanupPinsIdle(bool $cleaned): void
    {
        $previousDb = Hilos::$db;
        $operation = $this->createMock(ViewAccountOperation::class);
        $operationFields = ['id' => 19, 'kind' => AccountOperationKind::Merge, 'survivorUserId' => 7, 'loserUserId' => 42,
            'mergeChoice' => new AccountMergeChoice(null, null, null, null)];
        $operation->method('__get')->willReturnCallback(static fn (string $key): mixed => $operationFields[$key]);
        $operations = $this->createMock(AccountOperations::class);
        $operations->method('fresh')->with(19)->willReturn($operation);
        $assignmentsByDuty = [];
        $resultsById = [];
        $givePayload = new AccountMergeGiveResult([], [], [], [], PasswordFate::NONE, AccountMergeGiveResult::SECOND_FACTOR_NONE,
            new AccountMergeAdmissionManifest([], [], [], []), null)->toPayload();
        foreach ([AccountMergeDuty::PrepareLoser, AccountMergeDuty::PrepareSurvivor, AccountMergeDuty::Give,
            AccountMergeDuty::Cleanup] as $index => $duty) {
            $id = $index + 1;
            $userId = $duty === AccountMergeDuty::PrepareSurvivor ? 7 : 42;
            $owner = new AccountOperationOwnerAddress(HilosAgentType::HILOS_USER, (string)$userId);
            $fields = ['id' => $id, 'operationId' => 19, 'userId' => $userId, 'owner' => $owner,
                'stage' => in_array($duty, [AccountMergeDuty::PrepareLoser, AccountMergeDuty::PrepareSurvivor], true)
                    ? AccountMergeStage::Preparing->value : AccountMergeStage::Go->value,
                'assignmentKey' => $duty->value, 'payload' => AccountOperationAssignmentPayload::fromJson('{}')];
            $assignment = $this->createMock(AccountOperationAssignment::class);
            $assignment->method('__get')->willReturnCallback(static fn (string $key): mixed => $fields[$key]);
            $assignmentsByDuty[$duty->value] = $assignment;
            $resultFields = ['assignmentId' => $id, 'ownerAgentId' => $owner->agentId(), 'payload' => match ($duty) {
                AccountMergeDuty::Give => $givePayload,
                AccountMergeDuty::Cleanup => AccountMergeCleanupResult::cleaned()->toPayload(),
                default => AccountMergePreparationResult::reserved(null, []),
            }];
            $result = $this->createMock(AccountOperationResult::class);
            $result->method('__get')->willReturnCallback(static fn (string $key): mixed => $resultFields[$key]);
            $resultsById[$id] = $duty === AccountMergeDuty::Cleanup && !$cleaned ? null : $result;
        }
        $assignments = $this->createMock(AccountOperationAssignments::class);
        $assignments->method('mergeGiveOfLoser')->with(42)->willReturn($assignmentsByDuty[AccountMergeDuty::Give->value]);
        $assignments->method('byIdentity')->willReturnCallback(static fn (int $id, string $stage, string $duty): mixed =>
            $assignmentsByDuty[$duty]);
        $results = $this->createMock(AccountOperationResults::class);
        $results->method('byAssignment')->willReturnCallback(static fn (int $id): mixed => $resultsById[$id]);
        $collections = [HilosDbContext::accountOperations => $operations, HilosDbContext::accountOperationAssignments => $assignments,
            HilosDbContext::accountOperationResults => $results,
            HilosDbContext::userMerges => new ArrayObject([42 => (object)['survivorUserId' => 7]])];
        $reads = 0;
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->willReturnCallback(static function (string $key) use ($collections, &$reads): mixed {
            $reads++;

            return $collections[$key];
        });
        Hilos::$db = $db;
        try {
            $agent = new TestUserAgent('42');
            $agent->onStart();
            $agent->onSignalDbSyncCreated(new DbSyncCreatedSignalData(HilosDbContext::userMerges, '42', []),
                'db', SignalConstants::DB_SYNC_CREATED);
            self::assertFalse($agent->shouldStop());
            $beforeIdle = $reads;
            self::assertSame(!$cleaned, $agent->hasWorkInFlight());
            self::assertSame(!$cleaned, $agent->hasWorkInFlight());
            self::assertSame($beforeIdle, $reads);
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /** @return iterable<string, array{bool}> Pending and saved cleanup contexts */
    public static function sourceFinishingStates(): iterable
    {
        yield 'pending' => [false];
        yield 'cleaned' => [true];
    }

    public function testAnotherPersonsDeletionDoesNotStopTheAgent(): void
    {
        $agent = new TestUserAgent('42');

        $agent->onSignalDbSyncDeleted(
            new DbSyncDeletedSignalData(HilosDbContext::users, '43'),
            'db',
            SignalConstants::DB_SYNC_DELETED,
        );

        self::assertFalse($agent->shouldStop());
    }

    public function testTheSurvivorOfAMergeDoesNotStop(): void
    {
        $agent = new TestUserAgent('42');

        $agent->onSignalDbSyncCreated(
            new DbSyncCreatedSignalData(HilosDbContext::userMerges, '43', [
                UserMerge::user_id => 43,
                UserMerge::survivor_user_id => 42,
            ]),
            'db',
            SignalConstants::DB_SYNC_CREATED,
        );

        self::assertFalse($agent->shouldStop());
    }

    public function testUpdatingThePersonsRowDoesNotStopTheAgent(): void
    {
        $agent = new TestUserAgent('42');

        $agent->onSignalDbSyncUpdated(
            new DbSyncUpdatedSignalData(HilosDbContext::users, '42', []),
            'db',
            SignalConstants::DB_SYNC_UPDATED,
        );

        self::assertFalse($agent->shouldStop());
    }

    public function testDeletingThePersonsMergeRowDoesNotStopTheAgent(): void
    {
        $agent = new TestUserAgent('42');

        $agent->onSignalDbSyncDeleted(
            new DbSyncDeletedSignalData(HilosDbContext::userMerges, '42'),
            'db',
            SignalConstants::DB_SYNC_DELETED,
        );

        self::assertFalse($agent->shouldStop());
    }

    public function testDeletingAChildRowDoesNotStopTheAgent(): void
    {
        $agent = new TestUserAgent('42');

        $agent->onSignalDbSyncDeleted(
            new DbSyncDeletedSignalData(HilosDbContext::identities, '42'),
            'db',
            SignalConstants::DB_SYNC_DELETED,
        );

        self::assertFalse($agent->shouldStop());
    }

    /** The three handlers carry what the process's own bus is silent about: rows other nodes write. */
    public function testEveryDatabaseSyncFactReachesTheProfileMemory(): void
    {
        $previousDb = Hilos::$db;
        $reads = new ArrayObject();
        Hilos::$db = $this->profileDb($reads);
        try {
            $agent = new TestProfileUserAgent('42');
            $profile = $agent->readProfileMemory();
            $profile->identities();
            self::assertSame(['admission', 'identities'], $reads->exchangeArray([]));

            foreach ([
                'created' => static fn () => $agent->onSignalDbSyncCreated(
                    new DbSyncCreatedSignalData(HilosDbContext::identities, '92', [EntityIdentity::user_id => 42]),
                    'db',
                    SignalConstants::DB_SYNC_CREATED,
                ),
                'updated' => static fn () => $agent->onSignalDbSyncUpdated(
                    new DbSyncUpdatedSignalData(
                        HilosDbContext::identities, '91', [EntityIdentity::user_id => 43], previous: [EntityIdentity::user_id => 42],
                    ),
                    'db',
                    SignalConstants::DB_SYNC_UPDATED,
                ),
                'deleted' => static fn () => $agent->onSignalDbSyncDeleted(
                    new DbSyncDeletedSignalData(HilosDbContext::identities, '91'),
                    'db',
                    SignalConstants::DB_SYNC_DELETED,
                ),
            ] as $fact => $deliver) {
                $deliver();
                self::assertSame([], $reads->getArrayCopy(), "The {$fact} row is only noted");
                $profile->identities();
                self::assertSame(['identities'], $reads->exchangeArray([]), "The {$fact} row questions the set");
            }

            new UserProfileMemoryChangeSubscriber()->onSourceChange(
                SourceChange::dbDeleted(HilosDbContext::identities, '91', [EntityIdentity::user_id => 42]),
                SourceChangeProvenance::LocalWrite,
            );
            $profile->identities();
            self::assertSame(['identities'], $reads->exchangeArray([]), 'The memory an agent builds hears its own process as well');

            $agent->onSignalDbSyncUpdated(
                new DbSyncUpdatedSignalData(
                    HilosDbContext::accountDeletions, '7', [EntityAccountDeletion::user_id => 43], previous: [EntityAccountDeletion::user_id => 42],
                ),
                'db',
                SignalConstants::DB_SYNC_UPDATED,
            );
            self::assertSame($profile, $agent->readProfileMemory());
            self::assertSame(['admission'], $reads->exchangeArray([]), 'The previous owner of a moved row is told by its previous values');
            self::assertFalse($agent->shouldStop());
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testTheProfileMemoryLeavesTheEarlierReactionsAsTheyWere(): void
    {
        $previousDb = Hilos::$db;
        $reads = new ArrayObject();
        Hilos::$db = $this->profileDb($reads);
        try {
            $unread = new TestProfileUserAgent('42');
            $unread->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::identities, '92', [EntityIdentity::user_id => 42]),
                'db',
                SignalConstants::DB_SYNC_CREATED,
            );
            self::assertSame([], $reads->getArrayCopy(), 'An agent nobody asked for a profile builds none');

            $agent = new TestProfileUserAgent('42');
            $agent->readProfileMemory();
            $reads->exchangeArray([]);
            $agent->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::userMerges, '42', [UserMerge::user_id => 42, UserMerge::survivor_user_id => 7]),
                'db',
                SignalConstants::DB_SYNC_CREATED,
            );
            self::assertSame(['merge finishing'], $reads->exchangeArray([]), 'The own merge row still restores the finishing');
            self::assertFalse($agent->hasWorkInFlight());
            self::assertFalse($agent->shouldStop());
            $agent->readProfileMemory();
            self::assertSame(['admission'], $reads->exchangeArray([]), 'and questions the admission as well');

            $agent->onSignalDbSyncDeleted(new DbSyncDeletedSignalData(HilosDbContext::users, '42'), 'db', SignalConstants::DB_SYNC_DELETED);
            self::assertTrue($agent->shouldStop());
            $agent->readProfileMemory();
            self::assertSame(['admission'], $reads->exchangeArray([]));
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /** Each set is read at its first question and answered from the memory afterwards; the admission is asked once for all of them. */
    public function testAnswersForItsPersonsSourcesFromTheProfileMemory(): void
    {
        $previousDb = Hilos::$db;
        $reads = new ArrayObject();
        Hilos::$db = $this->profileDb($reads);
        try {
            $agent = new TestProfileUserAgent('42');
            $idsOf = static fn (?array $rows): ?array => $rows === null
                ? null : array_map(static fn (DbItem $row): string => $row->getIdString(), $rows);

            self::assertSame(['91'], $idsOf($agent->ownedSourceItems(HilosDbContext::identities, ObjectIdentity::userId, 42)));
            self::assertSame(['admission', 'identities'], $reads->exchangeArray([]));
            self::assertSame(
                ['71'],
                $idsOf($agent->ownedSourceItems(HilosDbContext::passkeyCredentials, ObjectPasskeyCredential::userId, '42')),
            );
            self::assertSame(['passkeyCredentials'], $reads->exchangeArray([]));
            self::assertSame(
                ['81'],
                $idsOf($agent->ownedSourceItems(HilosDbContext::pushSubscriptions, ObjectPushSubscription::userId, '42')),
            );
            self::assertSame(['pushSubscriptions'], $reads->exchangeArray([]));
            self::assertSame(
                [$agent->readProfileMemory()->user()],
                $agent->ownedSourceItems(HilosDbContext::users, ObjectUser::id, '42'),
            );

            self::assertSame(['91'], $idsOf($agent->ownedSourceItems(HilosDbContext::identities, ObjectIdentity::userId, 42)));
            self::assertSame(
                ['71'],
                $idsOf($agent->ownedSourceItems(HilosDbContext::passkeyCredentials, ObjectPasskeyCredential::userId, 42)),
            );
            self::assertSame(
                ['81'],
                $idsOf($agent->ownedSourceItems(HilosDbContext::pushSubscriptions, ObjectPushSubscription::userId, 42)),
            );
            self::assertSame([], $reads->getArrayCopy(), 'Neither the person\'s row nor a repeated question reads anything');
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testLeavesRowsItDoesNotAnswerForWithoutBuildingTheProfileMemory(): void
    {
        $previousDb = Hilos::$db;
        $reads = new ArrayObject();
        Hilos::$db = $this->profileDb($reads);
        try {
            $agent = new TestProfileUserAgent('42');
            foreach (self::OWNED_SOURCES as [$collectionKey, $joinColumn]) {
                self::assertNull($agent->ownedSourceItems($collectionKey, $joinColumn, 43), "{$collectionKey} of another person");
            }
            foreach ([
                'another collection of the person' => [HilosDbContext::secondFactors, ObjectIdentity::userId],
                'a sign-in method by its own id' => [HilosDbContext::identities, ObjectIdentity::id],
                'a passkey by its own id' => [HilosDbContext::passkeyCredentials, ObjectPasskeyCredential::id],
                'a push device by its own id' => [HilosDbContext::pushSubscriptions, ObjectPushSubscription::id],
                'the person by another column' => [HilosDbContext::users, ObjectUser::name],
            ] as $case => [$collectionKey, $joinColumn]) {
                self::assertNull($agent->ownedSourceItems($collectionKey, $joinColumn, 42), $case);
            }
            self::assertSame([], $reads->getArrayCopy(), 'No admission was asked');

            self::assertNotNull($agent->ownedSourceItems(HilosDbContext::identities, ObjectIdentity::userId, 42));
            self::assertSame(['admission', 'identities'], $reads->getArrayCopy(), 'The first question of its own builds the memory');
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    public function testARefusedPersonHasNoSourceRowsAndTheRefusalKeepsItsType(): void
    {
        $previousDb = Hilos::$db;
        $gone = $this->createStub(Users::class);
        $gone->method('offsetGet')->willThrowException(new ItemNotFoundException(Users::class, 42));
        $merges = $this->createStub(UserMerges::class);
        $merges->method('offsetExists')->willReturn(true);
        $deletions = $this->createStub(AccountDeletions::class);
        $deletions->method('startedOf')->willReturn($this->createStub(AccountDeletion::class));
        try {
            foreach ([
                'gone' => [HilosDbContext::users, $gone, new ItemNotFoundException(Users::class, 42)],
                'merged' => [
                    HilosDbContext::userMerges, $merges, new ValidationException(AbstractSessionsLibraryAgent::MERGED_ACCOUNT_REFUSED_MESSAGE),
                ],
                'being erased' => [
                    HilosDbContext::accountDeletions,
                    $deletions,
                    new AccountErasingException(AbstractSessionsLibraryAgent::ERASING_ACCOUNT_REFUSED_MESSAGE),
                ],
            ] as $state => [$collectionKey, $collection, $refusal]) {
                $reads = new ArrayObject();
                Hilos::$db = $this->profileDb($reads, [$collectionKey => $collection]);
                $agent = new TestProfileUserAgent('42');
                foreach (self::OWNED_SOURCES as [$sourceKey, $joinColumn]) {
                    $caught = null;
                    try {
                        $agent->ownedSourceItems($sourceKey, $joinColumn, 42);
                    } catch (HilosException $caught) {
                    }
                    self::assertNotNull($caught, "{$sourceKey} of a person {$state}");
                    self::assertSame($refusal::class, $caught::class, "{$sourceKey} of a person {$state}");
                    self::assertSame($refusal->getMessage(), $caught->getMessage());
                }
                self::assertSame([], $reads->getArrayCopy(), "No set of a person {$state} is read");
            }
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /** The reader of the rows knows no merge: proofs that do not decode reach it as a failure of the framework's own family. */
    public function testUndecodableMergeProofsAreAHilosFailureOfTheSource(): void
    {
        $previousDb = Hilos::$db;
        $reads = new ArrayObject();
        $undecodable = new JsonException('Syntax error');
        $assignments = $this->createStub(AccountOperationAssignments::class);
        $assignments->method('mergeGiveOfLoser')->willThrowException($undecodable);
        Hilos::$db = $this->profileDb($reads, [HilosDbContext::accountOperationAssignments => $assignments]);
        try {
            $agent = new TestProfileUserAgent('42');
            $agent->onSignalDbSyncCreated(
                new DbSyncCreatedSignalData(HilosDbContext::userMerges, '42', [UserMerge::user_id => 42, UserMerge::survivor_user_id => 7]),
                'db',
                SignalConstants::DB_SYNC_CREATED,
            );
            self::assertTrue($agent->hasWorkInFlight(), 'The merge stays unresolved');

            foreach (self::OWNED_SOURCES as [$collectionKey, $joinColumn]) {
                $caught = null;
                try {
                    $agent->ownedSourceItems($collectionKey, $joinColumn, 42);
                } catch (InvalidJsonException $caught) {
                }
                self::assertSame($undecodable, $caught?->getPrevious(), $collectionKey);
            }
            self::assertSame([], $reads->getArrayCopy());
        } finally {
            Hilos::$db = $previousDb;
        }
    }

    /**
     * @param ArrayObject<int, string> $reads Filled with what the agent looks up: the finishing, the admission's
     *     last step, the sign-in methods, the passkeys, the push devices
     * @param array<string, DbCollection> $replaced Collections standing in for the described ones, by key
     * @return HilosDbContext Person 42 with sign-in method 91, passkey 71 and push device 81, neither merged nor being erased
     */
    private function profileDb(ArrayObject $reads, array $replaced = []): HilosDbContext
    {
        $users = $this->createStub(Users::class);
        $users->method('offsetExists')->willReturn(true);
        $users->method('offsetGet')->willReturn($this->createStub(User::class));
        $deletions = $this->createStub(AccountDeletions::class);
        $deletions->method('startedOf')->willReturnCallback(static function () use ($reads): null {
            $reads[] = 'admission';

            return null;
        });
        $assignments = $this->createStub(AccountOperationAssignments::class);
        $assignments->method('mergeGiveOfLoser')->willReturnCallback(static function () use ($reads): null {
            $reads[] = 'merge finishing';

            return null;
        });
        $identity = $this->createStub(Identity::class);
        $identity->method('getIdString')->willReturn('91');
        $identity->method('__get')->willReturnMap([['id', 91], ['userId', 42]]);
        $identities = $this->createPartialMock(Identities::class, ['whereColumnIs']);
        $identities->method('whereColumnIs')->willReturnCallback(static function () use ($identities, $identity, $reads): Identities {
            $reads[] = 'identities';

            return $identities::fromSingleItem($identity);
        });
        $passkey = $this->createStub(PasskeyCredential::class);
        $passkey->method('getIdString')->willReturn('71');
        $passkey->method('__get')->willReturnMap([['id', 71], ['userId', 42]]);
        $passkeys = $this->createPartialMock(PasskeyCredentials::class, ['whereColumnIs']);
        $passkeys->method('whereColumnIs')->willReturnCallback(static function () use ($passkeys, $passkey, $reads): PasskeyCredentials {
            $reads[] = 'passkeyCredentials';

            return $passkeys::fromSingleItem($passkey);
        });
        $device = $this->createStub(PushSubscription::class);
        $device->method('getIdString')->willReturn('81');
        $device->method('__get')->willReturnMap([['id', 81], ['userId', 42]]);
        $devices = $this->createPartialMock(PushSubscriptions::class, ['whereColumnIs']);
        $devices->method('whereColumnIs')->willReturnCallback(static function () use ($devices, $device, $reads): PushSubscriptions {
            $reads[] = 'pushSubscriptions';

            return $devices::fromSingleItem($device);
        });
        $collections = $replaced + [
            HilosDbContext::users => $users,
            HilosDbContext::userMerges => $this->createStub(UserMerges::class),
            HilosDbContext::accountDeletions => $deletions,
            HilosDbContext::accountOperationAssignments => $assignments,
            HilosDbContext::identities => $identities,
            HilosDbContext::passkeyCredentials => $passkeys,
            HilosDbContext::pushSubscriptions => $devices,
        ];
        $db = $this->getMockBuilder(HilosDbContext::class)->onlyMethods(['__get'])->getMock();
        $db->method('__get')->willReturnCallback(static fn (string $key): mixed => $collections[$key]);

        return $db;
    }

    /**
     * @return list<string> Child sets the agent borrows to edit and remove, never to add
     */
    private static function borrowedSets(): array
    {
        return array_values(array_diff(
            array_keys(TestUserAgent::OWNS_DB_SET),
            [
                HilosDbContext::identities,
                HilosDbContext::passkeyCredentials,
                HilosDbContext::userRenames,
                HilosDbContext::userMerges,
                HilosDbContext::secondFactorSettings,
                HilosDbContext::stepUps,
                HilosDbContext::notificationPreferences,
                HilosDbContext::userPhotos,
                HilosDbContext::legalAcceptances,
                HilosDbContext::accountOperationResults,
                HilosDbContext::accountMergeCopies,
                HilosDbContext::accountMergeFences,
            ],
        ));
    }
}

final class TestUserAgent extends AbstractUserAgent
{
}

final class TestProfileUserAgent extends AbstractUserAgent
{
    /** @return UserProfileMemory Internal profile memory exposed to the delivery cases */
    public function readProfileMemory(): UserProfileMemory
    {
        return $this->profileMemory();
    }
}

final class TestUserAgentDaemon extends AbstractUserAgentDaemon
{
}

/** The same indexed owner used by every project, for the direct route and payload parser. */
abstract class TestUserAgentHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_USER => [
            AgentRegistryKey::WORKER => TestUserAgent::class,
            AgentRegistryKey::DAEMON => TestUserAgentDaemon::class,
            AgentRegistryKey::INDEXED => true,
        ],
    ];
}

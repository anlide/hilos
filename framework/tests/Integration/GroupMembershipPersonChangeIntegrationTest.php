<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Generator;
use Hilos\Auth\AccountDeletion\AccountDeletionGroup;
use Hilos\Auth\Impersonation\ImpersonationSettingsCatalog;
use Hilos\Auth\SecondFactor\SecondFactorGroup;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\Destination\WebSocketDestination;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\DataExport\DataExportGroup;
use Hilos\Database\Database;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Legal\LegalAgreementsGroup;
use Hilos\Notification\NotificationGroup;
use Hilos\Runtime\Exception\RtWriteBackpressureException;
use Hilos\Runtime\Ordinary\RtOrdinaryAdmission;
use Hilos\Runtime\Ordinary\RtOrdinaryQueue;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections as StateHilosConnections;
use Hilos\Runtime\State\Item\HilosConnection as StateHilosConnection;
use Hilos\Runtime\State\Item\RtState;
use Hilos\Runtime\View\Actions\Collection\HilosConnectionsActions;
use Hilos\Runtime\View\Actions\Item\HilosConnectionActions;
use Hilos\Runtime\View\Collection\HilosConnections;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\HilosConnection;
use Hilos\Socket\WebSocket\DTO\HandshakeResponseSignalData;
use Hilos\Theme\ThemeSettingsCatalog;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Proves that an identity cutoff ends the old groups on the physical socket's master.
 *
 * The fixture submits the server's ordinary IPC operations and resolves recipients against
 * that master's registry. The worker's separate router stays empty of group memberships.
 * A blocked session also exercises the export family independently of an identity change.
 */
final class GroupMembershipPersonChangeIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const string AGENT_ID = 'group_membership_person_change_test';
    private const string TAB = 'ak-shared-tab';
    private const string OTHER_TAB = 'ak-other-device';
    private const string SESSION_TOKEN = '00112233445566778899aabbccddeeff';
    private const int FIRST = 7;
    private const int SECOND = 8;
    private const string SERVER_GROUP = 'group_membership_test_server';
    private const string SERVER_GROUP_OF_TAB = self::SERVER_GROUP . ':guest-17';

    private GroupMembershipTestAgent $agent;

    private GroupSocketFixture $socket;

    private ?SettingsAccessor $previousSetting = null;

    protected function setUp(): void
    {
        parent::setUp();

        Database::sqlRun(
            "INSERT INTO `hilos_user` (`id`, `name`) VALUES (?, 'First'), (?, 'Second')",
            [self::FIRST, self::SECOND],
        );
        // The handshake response is stamped with the impersonation policy and the theme settings.
        $this->previousSetting = Hilos::$setting;
        Hilos::$setting = new SettingsAccessor(GroupMembershipTestSettingsCatalog::class);
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new GroupMembershipTestRtContext();
        Hilos::$rt->configure();
        ExecutionContext::setCurrentAgentId(self::AGENT_ID);
        RtTruthSourceRegistry::register(GroupMembershipTestRtContext::connections, TruthSourceKeys::all(), self::AGENT_ID);
        $this->agent = new GroupMembershipTestAgent();
        $this->socket = new GroupSocketFixture();
    }

    protected function tearDown(): void
    {
        $this->socket->close();
        RtTruthSourceRegistry::unregisterAgent(self::AGENT_ID);
        ExecutionContext::setCurrentAgentId(null);
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::$setting = $this->previousSetting;

        parent::tearDown();
    }

    /**
     * @return array<string, array{?int}> Who the tab belongs to after the first person
     */
    public static function nextPeople(): array
    {
        return [
            'nobody (sign-out)' => [null],
            'another person (sign-in, impersonation)' => [self::SECOND],
        ];
    }

    #[DataProvider('nextPeople')]
    public function testNoGroupOfThePreviousPersonNamesTheTabAfterTheChange(?int $next): void
    {
        $this->openTab(self::TAB, self::FIRST);
        $this->openTab(self::OTHER_TAB, self::FIRST);
        $this->joinEveryGroup(self::TAB, self::FIRST);
        $this->joinEveryGroup(self::OTHER_TAB, self::FIRST);
        $this->replay();

        $connection = $this->connections()[self::TAB];
        $this->assertSame(0, $connection->membershipGeneration);
        $connection->actions->bindUser($next);
        $this->assertSame(1, $connection->membershipGeneration);
        $this->replay();

        GroupMembership::join(self::TAB, self::SERVER_GROUP_OF_TAB, $this->agent->getAgentSignalSource());
        $connection->actions->bindUser($next);
        $this->assertSame(1, $connection->membershipGeneration);
        $this->replay();
        $this->assertSame([self::TAB], $this->socketRecipients(self::SERVER_GROUP_OF_TAB));
        $this->assertSame([], $this->workerRecipients(self::SERVER_GROUP_OF_TAB));

        foreach ($this->groupsOf(self::FIRST) as $group) {
            $this->assertNotContains(self::TAB, $this->socketRecipients($group), "master still sends {$group} to the tab");
            $this->assertNotContains(self::TAB, $this->workerRecipients($group), "the mirror still sends {$group} to the tab");
            $this->assertSame([self::OTHER_TAB], $this->socketRecipients($group), "{$group} lost the other device");
        }
    }

    public function testAnUnacceptedPersonChangeKeepsTheGenerationAndMemberships(): void
    {
        $this->openTab(self::TAB, self::FIRST);
        $this->joinEveryGroup(self::TAB, self::FIRST);
        $this->replay();
        $connection = $this->connections()[self::TAB];

        $queue = new RtOrdinaryQueue(RtRowArena::process(), maxOperations: 1);
        RtOrdinaryAdmission::bindSourceQueue($queue);
        $held = $queue->reserve(1);
        try {
            $connection->actions->bindUser(self::SECOND);
            self::fail('the ordinary RT queue has no room for the identity change');
        } catch (RtWriteBackpressureException) {
            self::assertSame(self::FIRST, $connection->userId);
            self::assertSame(0, $connection->membershipGeneration);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
            foreach ($this->groupsOf(self::FIRST) as $group) {
                self::assertSame([self::TAB], $this->socketRecipients($group));
                self::assertSame([], $this->workerRecipients($group));
            }
        } finally {
            $queue->cancel($held);
            RtOrdinaryAdmission::reset();
        }
    }

    public function testTheNextPersonsGroupsReachOnlyTheirOwnTab(): void
    {
        $this->openTab(self::TAB, self::FIRST);
        $this->openTab(self::OTHER_TAB, self::FIRST);
        $this->joinEveryGroup(self::TAB, self::FIRST);
        $this->joinEveryGroup(self::OTHER_TAB, self::FIRST);
        $this->replay();

        $this->connections()[self::TAB]->actions->bindUser(self::SECOND);
        $this->joinEveryGroup(self::TAB, self::SECOND);
        $this->replay();

        foreach ($this->groupsOf(self::SECOND) as $group) {
            $this->assertSame([self::TAB], $this->socketRecipients($group));
        }
        foreach ($this->groupsOf(self::FIRST) as $group) {
            $this->assertSame([self::OTHER_TAB], $this->socketRecipients($group));
        }
    }

    /**
     * The same person out and back in on the same socket: every join goes through again, none of
     * them turned away by a mirror that still remembered the membership.
     */
    public function testTheSamePersonSigningOutAndBackInIsLetIntoEveryGroupAgain(): void
    {
        $this->openTab(self::TAB, self::FIRST);
        $this->joinEveryGroup(self::TAB, self::FIRST);
        $this->replay();

        $this->connections()[self::TAB]->actions->bindUser(null);
        $this->connections()[self::TAB]->actions->bindUser(self::FIRST);
        $this->joinEveryGroup(self::TAB, self::FIRST);
        $this->replay();

        foreach ($this->groupsOf(self::FIRST) as $group) {
            $this->assertSame([self::TAB], $this->socketRecipients($group), "{$group} did not take the tab back");
            $this->assertSame([], $this->workerRecipients($group));
        }
    }

    public function testABlockLeavesTheTabOnlyInTheCardsExportGroupAndClosingTheCardEndsIt(): void
    {
        self::seedSession(self::SESSION_TOKEN, self::FIRST, 1791367200000, null);
        $this->openTab(self::TAB, self::FIRST);
        $this->joinEveryGroup(self::TAB, self::FIRST);
        $this->replay();

        // The block takes the person off the session and leaves the card behind.
        Database::sqlRun(
            'UPDATE `hilos_session` SET `user_id` = NULL, `blocked_user_id` = ? WHERE `token` = ?',
            [self::FIRST, self::SESSION_TOKEN],
        );
        $this->settle(null, accountBlocked: ['identifier' => null, 'dataExport' => null]);
        $this->replay();

        foreach ($this->groupsOf(self::FIRST) as $group) {
            $expected = $group === DataExportGroup::forUser(self::FIRST) ? [self::TAB] : [];
            $this->assertSame($expected, $this->socketRecipients($group), "after the block: {$group}");
        }

        // The card closes; the person behind the tab does not change, so only the card's own leave ends it.
        $this->settle(null, accountBlocked: null);
        $this->replay();

        foreach ($this->groupsOf(self::FIRST) as $group) {
            $this->assertSame([], $this->socketRecipients($group), "after the card closed: {$group}");
        }
    }

    public function testAServerJoinIsAppliedOnceByTheSocketMaster(): void
    {
        $this->openTab(self::TAB, self::FIRST);
        GroupMembership::join(self::TAB, self::SERVER_GROUP_OF_TAB, $this->agent->getAgentSignalSource());

        $this->assertNull(Hilos::$sr->groupSubscriptionName(self::TAB, self::SERVER_GROUP));
        $joins = $this->drainJoins();
        $this->assertCount(1, $joins);
        $this->assertSame(self::SERVER_GROUP_OF_TAB, $joins[0]->operation->group);
        $this->assertSame(self::TAB, $joins[0]->acceptKey);
        $this->assertSame([self::TAB], $this->socketRecipients(self::SERVER_GROUP_OF_TAB));
    }

    public function testARepeatedServerJoinKeepsOneMembership(): void
    {
        $this->openTab(self::TAB, self::FIRST);
        GroupMembership::join(self::TAB, self::SERVER_GROUP_OF_TAB, $this->agent->getAgentSignalSource());
        GroupMembership::join(self::TAB, self::SERVER_GROUP_OF_TAB, $this->agent->getAgentSignalSource());
        $this->replay();

        $this->assertSame([], $this->workerRecipients(self::SERVER_GROUP_OF_TAB));
        $this->assertSame([self::TAB], $this->socketRecipients(self::SERVER_GROUP_OF_TAB));
    }

    public function testLeavingEveryGroupEndsAServerJoin(): void
    {
        $this->openTab(self::TAB, self::FIRST);
        GroupMembership::join(self::TAB, self::SERVER_GROUP_OF_TAB, $this->agent->getAgentSignalSource());
        $this->replay();
        $this->connections()[self::TAB]->actions->bindUser(self::SECOND);
        $this->replay();

        $this->assertNull(Hilos::$sr->groupSubscriptionName(self::TAB, self::SERVER_GROUP));
        $this->assertSame([], $this->workerRecipients(self::SERVER_GROUP_OF_TAB));
        $this->assertSame([], $this->socketRecipients(self::SERVER_GROUP_OF_TAB));
    }

    public function testAServerJoinWithoutAConnectionWritesNothing(): void
    {
        GroupMembership::join(self::TAB, self::SERVER_GROUP_OF_TAB, $this->agent->getAgentSignalSource());

        $this->assertSame([], $this->workerRecipients(self::SERVER_GROUP_OF_TAB));
        $this->assertSame([], $this->drainJoins());
    }

    /**
     * Opens a tab of a person: the connection row a handshake writes.
     *
     * @param string $acceptKey Connection of the tab
     * @param int $userId Person behind it
     */
    private function openTab(string $acceptKey, int $userId): void
    {
        $this->socket->open($acceptKey);
        $this->connections()->actions->register($acceptKey, $userId);
    }

    /**
     * Admits the bell membership through the common group operation and invokes the four server entry points.
     *
     * @param string $acceptKey Connection being let in
     * @param int $userId Person the groups are addressed by
     */
    private function joinEveryGroup(string $acceptKey, int $userId): void
    {
        GroupMembership::join($acceptKey, NotificationGroup::forUser($userId), $this->agent->getAgentSignalSource());
        SecondFactorGroup::join($acceptKey, $userId, $this->agent->getAgentSignalSource());
        AccountDeletionGroup::join($acceptKey, $userId, $this->agent->getAgentSignalSource());
        LegalAgreementsGroup::join($acceptKey, $userId, $this->agent->getAgentSignalSource());
        DataExportGroup::join($acceptKey, $userId, $this->agent->getAgentSignalSource());
    }

    /**
     * Runs the holder's part of one session-state frame for the shared tab, in the projects' order:
     * the connection row first, then the handshake response.
     *
     * @param ?int $userId Person the frame says is behind the session now
     * @param ?array{identifier: ?string, dataExport: ?array<string, mixed>} $accountBlocked Card the session holds
     */
    private function settle(?int $userId, ?array $accountBlocked): void
    {
        $connection = $this->connections()[self::TAB];
        if ($connection->userId !== $userId) {
            $connection->actions->bindUser($userId);
        }
        $state = new SessionStateSignalData(
            sessionToken: self::SESSION_TOKEN,
            sessionId: null,
            userId: $userId,
            acceptKeys: [self::TAB],
            accountBlocked: $accountBlocked,
        );
        $this->agent->sendHandshakeResponse('group_membership_test_handshake', self::TAB, new HandshakeResponseSignalData(), $state);
    }

    private function replay(): void
    {
        $this->socket->drain();
    }

    /** @return list<GroupOperationDispatch> Server joins applied by the socket master */
    private function drainJoins(): array
    {
        return array_values(array_filter($this->socket->drain(), static fn (SignalDTO $signal): bool => $signal instanceof GroupOperationDispatch));
    }

    /**
     * @param string $group Full group name
     * @return list<string> Recipients resolved at the socket master
     */
    private function socketRecipients(string $group): array
    {
        return $this->groupRecipients($this->socket->router, $group);
    }

    /**
     * @param string $group Full group name
     * @return list<string> Recipients from the worker process's router
     */
    private function workerRecipients(string $group): array
    {
        return $this->groupRecipients(Hilos::$sr, $group);
    }

    /**
     * Resolves who a group frame sent from this process reaches.
     *
     * @param SignalRouter $router Router receiving the publication
     * @param string $group Full group name
     * @return list<string> Accept keys the frame is written to
     */
    private function groupRecipients(SignalRouter $router, string $group): array
    {
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT),
            new SignalType(SignalTypeConstants::WS_GROUP),
            new SignalName('group_membership_test_frame'),
            new WebSocketSignalData(data: new SignalData([]), targetGroup: $group),
        );

        $recipients = [];
        foreach ($router->localClientDestinations($signal) as $destination) {
            $this->assertInstanceOf(WebSocketDestination::class, $destination);
            $recipients[] = $destination->acceptKey;
        }

        return $recipients;
    }

    /**
     * @param int $userId Person the groups are addressed by
     * @return list<string> Full names of the five groups of that person
     */
    private function groupsOf(int $userId): array
    {
        return [
            NotificationGroup::forUser($userId),
            SecondFactorGroup::forUser($userId),
            AccountDeletionGroup::forUser($userId),
            LegalAgreementsGroup::forUser($userId),
            DataExportGroup::forUser($userId),
        ];
    }

    /**
     * @return GroupMembershipTestConnections Live connection rows of the fixture project
     */
    private function connections(): GroupMembershipTestConnections
    {
        $connections = Hilos::$rt->connectionsRegistry();
        $this->assertInstanceOf(GroupMembershipTestConnections::class, $connections);

        return $connections;
    }
}

/**
 * The settings a handshake response is stamped with.
 */
final class GroupMembershipTestSettingsCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> Impersonation and theme settings at their defaults
     */
    public static function getCatalog(): array
    {
        return [...ImpersonationSettingsCatalog::getCatalog(), ...ThemeSettingsCatalog::getCatalog()];
    }
}

/**
 * The project agent holding the sockets: it settles the rows and sends the handshake responses.
 */
final class GroupMembershipTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = 'group_membership_test';

    public function onStop(): void
    {
    }
}

/**
 * Presence-stage row with nothing of its own.
 */
final class GroupMembershipTestConnection extends StateHilosConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row (nothing of its own to read)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Partial update (nothing of its own to apply)
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/**
 * @extends StateHilosConnections<GroupMembershipTestConnection>
 */
final class GroupMembershipTestStates extends StateHilosConnections
{
    public const string STATE_CLASS = GroupMembershipTestConnection::class;
}

/**
 * @extends HilosConnection<GroupMembershipTestConnection>
 */
final class GroupMembershipTestItem extends HilosConnection
{
}

/**
 * @extends HilosConnectionActions<GroupMembershipTestItem>
 */
final class GroupMembershipTestItemActions extends HilosConnectionActions
{
}

/**
 * @extends HilosConnectionsActions<GroupMembershipTestItem, GroupMembershipTestConnections>
 */
final class GroupMembershipTestCollectionActions extends HilosConnectionsActions
{
}

/**
 * @extends HilosConnections<GroupMembershipTestItem, GroupMembershipTestCollectionActions>
 */
final class GroupMembershipTestConnections extends HilosConnections
{
    /**
     * @param RtState $state Backing state row
     * @return GroupMembershipTestItem View item over the row
     */
    protected function createRtItem(RtState $state): GroupMembershipTestItem
    {
        /** @var GroupMembershipTestConnection $state */
        return new GroupMembershipTestItem($state);
    }
}

/**
 * Runtime context of a project that mounts and represents its connections.
 */
final class GroupMembershipTestRtContext extends RtContext
{
    public const string connections = 'groupMembershipTestConnections';

    /**
     * Mounts the connections collection and gives it the write API a change of person goes through.
     */
    public function configure(): void
    {
        $this->_stateCollections[self::connections] = GroupMembershipTestStates::init();
        $this->setRepresent(
            self::connections,
            GroupMembershipTestConnections::class,
            GroupMembershipTestCollectionActions::class,
            GroupMembershipTestItemActions::class,
        );
    }
}

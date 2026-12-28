<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Users;

use ArrayAccess;
use Generator;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Session\DTO\SessionStateSignalData;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Exception\ItemNotFoundForUpdateException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tests\Integration\SessionsLibraryPersonIntegrationTest;
use Hilos\Users\AdminAudience;
use Hilos\Users\AdminCommandConstants;
use Hilos\Users\Agent\AbstractUserAgent;
use Hilos\Users\DTO\UserAdminCommandDoneSignalData;
use Hilos\Users\DTO\UserAdminCommandSignalData;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the agent side of the admin:grant / admin:revoke command route (HIL-553).
 *
 * The route is declared on the sessions library since HIL-729, so it exists in every project
 * and is answered by whatever reaches the unauthenticated command socket - the CLI class that
 * normally sends it is not on the path. What needs pinning here is everything the framework
 * owns: that both wire names land on the handler, that the payload is validated before the
 * write is asked for, and that the write's outcome - refusal, failure, success - always becomes
 * exactly one reply. The write is the person's agent's since HIL-1404: the library sends it a
 * frame and finishes on its answer, so the test carries the frame there and the answer back. The
 * agent's write is replaced, so the route is pinned apart from the table; its row is pinned by
 * {@see SessionsLibraryPersonIntegrationTest}.
 *
 * A write that lands is ANNOUNCED, and the announcement is what moving the route bought: one
 * session state frame per known open or unexpired stored session of the person, ahead of the
 * reply. The shared connection owner re-sends the identity and re-decides the open pages - the same
 * frame and the same owner a sign-in travels through. The refusing branches read their reply
 * straight off the queue, which is what pins that nothing was announced for a write that never
 * happened.
 *
 * An announcement that FAILS is pinned here too (HIL-849): the write stands, so the operator is
 * owed an ok reply naming the half that did not happen, rather than the silence he used to get
 * while his CLI waited out its budget.
 */
final class AdminGrantCommandRouteTest extends TestCase
{
    /** @var string Session token of the one live connection the fixture runtime holds */
    private const string LIVE_SESSION_TOKEN = 'aaaaaaaabbbbbbbbccccccccdddddddd';

    /** @var string Accept key of that connection */
    private const string LIVE_ACCEPT_KEY = 'accept-1';

    /** @var int User the fixture connection is signed in as */
    private const int LIVE_USER_ID = 7;

    /** @var int Id no people row carries, so the grant is refused before any hop */
    public const int MISSING_USER_ID = 404;

    private ?HilosDbContext $previousDb = null;

    /** Mounts the route's people, stored sessions and connection copy independently. */
    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        Hilos::$db = new AdminGrantRouteTestDb();
        AdminGrantRouteRows::$sessions = [];
        AdminGrantRouteTestRtContext::$hasConnection = true;
        AdminGrantRouteTestHilos::initBrowser();
        AdminGrantRouteTestAudience::$ids = [self::LIVE_USER_ID, 8];
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new AdminGrantRouteTestRtContext();
        Hilos::$rt->configure();
    }

    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::initBrowser();

        parent::tearDown();
    }

    public function testBothWireNamesDeclareTheRoute(): void
    {
        self::assertContains(CliCommands::ADMIN_GRANT, AbstractSessionsLibraryAgent::AGENT_COMMANDS);
        self::assertContains(CliCommands::ADMIN_REVOKE, AbstractSessionsLibraryAgent::AGENT_COMMANDS);
    }

    public function testGrantReachesThePersonsAgentAndAnswersWithTheFlag(): void
    {
        $agent = new AdminGrantRouteTestAgent();
        $person = new AdminGrantRouteTestUserAgent((string)self::LIVE_USER_ID);

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);
        $this->carryThroughThePersonsAgent($agent, $person);

        $this->consumeAnnouncement(self::LIVE_USER_ID);
        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertSame([self::LIVE_USER_ID, true], $person->applied);
        self::assertSame(self::LIVE_USER_ID, $reply->payload[AdminCommandConstants::FIELD_USER_ID]);
        self::assertTrue($reply->payload[AdminCommandConstants::FIELD_ADMIN]);
        self::assertTrue($reply->payload[AdminCommandConstants::FIELD_ANNOUNCED]);
        self::assertSame(1, $reply->payload[AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS]);
        self::assertNull($reply->payload[AdminCommandConstants::FIELD_ANNOUNCE_ERROR]);
    }

    public function testAStoredSessionIsAnnouncedBeforeItsSocketReachesTheCopy(): void
    {
        AdminGrantRouteRows::$sessions = [(object)['token' => self::LIVE_SESSION_TOKEN, 'expiresAt' => null]];
        AdminGrantRouteTestRtContext::$hasConnection = false;
        Hilos::$rt->configure();
        $agent = new AdminGrantRouteTestAgent();
        $person = new AdminGrantRouteTestUserAgent((string)self::LIVE_USER_ID);

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);
        $this->carryThroughThePersonsAgent($agent, $person);

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(HilosSignalConstants::HILOS_SESSION_STATE, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $frame = $signal->data->data;
        self::assertInstanceOf(SessionStateSignalData::class, $frame);
        self::assertSame(self::LIVE_USER_ID, $frame->userId);
        self::assertSame(self::LIVE_SESSION_TOKEN, $frame->sessionToken);
        self::assertSame([], $frame->acceptKeys);
        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertTrue($reply->payload[AdminCommandConstants::FIELD_ANNOUNCED]);
        self::assertSame(0, $reply->payload[AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS]);
        self::assertNull($reply->payload[AdminCommandConstants::FIELD_ANNOUNCE_ERROR]);
    }

    public function testAnExpiredStoredSessionIsNotAnnounced(): void
    {
        AdminGrantRouteRows::$sessions = [(object)['token' => self::LIVE_SESSION_TOKEN, 'expiresAt' => 1]];
        AdminGrantRouteTestRtContext::$hasConnection = false;
        Hilos::$rt->configure();
        $agent = new AdminGrantRouteTestAgent();
        $person = new AdminGrantRouteTestUserAgent((string)self::LIVE_USER_ID);

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);
        $this->carryThroughThePersonsAgent($agent, $person);

        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertTrue($reply->payload[AdminCommandConstants::FIELD_ANNOUNCED]);
        self::assertSame(0, $reply->payload[AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS]);
        self::assertNull($reply->payload[AdminCommandConstants::FIELD_ANNOUNCE_ERROR]);
    }

    public function testAStoredSessionAlreadyInTheCopyIsAnnouncedOnce(): void
    {
        AdminGrantRouteRows::$sessions = [(object)['token' => self::LIVE_SESSION_TOKEN, 'expiresAt' => PHP_INT_MAX]];
        $agent = new AdminGrantRouteTestAgent();
        $person = new AdminGrantRouteTestUserAgent((string)self::LIVE_USER_ID);

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);
        $this->carryThroughThePersonsAgent($agent, $person);

        $this->consumeAnnouncement(self::LIVE_USER_ID);
        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertTrue($reply->payload[AdminCommandConstants::FIELD_ANNOUNCED]);
        self::assertSame(1, $reply->payload[AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS]);
        self::assertNull($reply->payload[AdminCommandConstants::FIELD_ANNOUNCE_ERROR]);
    }

    public function testRevokeCarriesItsFlagThroughTheSameHandler(): void
    {
        // The flag travels in the payload rather than in the wire name, so the revoke path
        // is only honest if a false flag survives the handler that both names share.
        $agent = new AdminGrantRouteTestAgent();
        $person = new AdminGrantRouteTestUserAgent((string)self::LIVE_USER_ID);

        $this->sendCommand($agent, CliCommands::ADMIN_REVOKE, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => false,
        ]);
        $this->carryThroughThePersonsAgent($agent, $person);

        $this->consumeAnnouncement(self::LIVE_USER_ID);
        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk());
        self::assertSame([self::LIVE_USER_ID, false], $person->applied);
        self::assertFalse($reply->payload[AdminCommandConstants::FIELD_ADMIN]);
        self::assertTrue($reply->payload[AdminCommandConstants::FIELD_ANNOUNCED]);
        self::assertSame(1, $reply->payload[AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS]);
        self::assertNull($reply->payload[AdminCommandConstants::FIELD_ANNOUNCE_ERROR]);
    }

    public function testTheLastActiveAdministratorCannotBeRevokedByTheCli(): void
    {
        AdminGrantRouteTestAudience::$ids = [self::LIVE_USER_ID];
        $agent = new AdminGrantRouteTestAgent();
        $this->sendCommand($agent, CliCommands::ADMIN_REVOKE, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => false,
        ]);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertSame('The last active administrator cannot lose the rights', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testARevokeOnItsWayCountsAgainstTheLastAdministrator(): void
    {
        // Two administrators, and the first revoke has gone to the person's agent unanswered:
        // the second must not see a second administrator still standing (HIL-1404).
        $agent = new AdminGrantRouteTestAgent();
        $this->sendCommand($agent, CliCommands::ADMIN_REVOKE, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => false,
        ]);
        $first = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($first);
        self::assertInstanceOf(AgentSignalData::class, $first->data);
        self::assertInstanceOf(UserAdminCommandSignalData::class, $first->data->data);

        $this->sendCommand($agent, CliCommands::ADMIN_REVOKE, [
            AdminCommandConstants::FIELD_USER_ID => 8,
            AdminCommandConstants::FIELD_ADMIN => false,
        ]);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertSame('The last active administrator cannot lose the rights', $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testAnUnknownUserAnswersAsAnErrorReply(): void
    {
        $agent = new AdminGrantRouteTestAgent();

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => self::MISSING_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertSame('No such user: ' . self::MISSING_USER_ID, $reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testANonPositiveUserIdIsRefusedBeforeTheSeamIsCalled(): void
    {
        $agent = new AdminGrantRouteTestAgent();

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => 0,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
        self::assertStringContainsString('positive userId', (string)$reply->payload[CommandConstants::FIELD_MESSAGE]);
    }

    public function testAMissingUserIdIsRefusedRatherThanReadAsZero(): void
    {
        // The socket authenticates nobody, so a payload arrives as whatever was typed at it;
        // a missing id must not fall through to a user id of 0.
        $agent = new AdminGrantRouteTestAgent();

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);

        $reply = $this->consumeReply();
        self::assertFalse($reply->isOk());
    }

    public function testAFailedAnnouncementStillAnswersTheOperator(): void
    {
        // The flag is written by the time the announcement runs, so a failure there used to
        // leave the operator with no reply at all and a CLI parked until its budget ran out.
        Hilos::$rt = new AdminGrantRouteTestFailingRtContext();
        Hilos::$rt->configure();
        $agent = new AdminGrantRouteTestAgent();
        $person = new AdminGrantRouteTestUserAgent((string)self::LIVE_USER_ID);

        $this->sendCommand($agent, CliCommands::ADMIN_GRANT, [
            AdminCommandConstants::FIELD_USER_ID => self::LIVE_USER_ID,
            AdminCommandConstants::FIELD_ADMIN => true,
        ]);
        $this->carryThroughThePersonsAgent($agent, $person);

        $reply = $this->consumeReply();
        self::assertTrue($reply->isOk(), 'A written flag is not reported as an error');
        self::assertSame([self::LIVE_USER_ID, true], $person->applied);
        self::assertFalse($reply->payload[AdminCommandConstants::FIELD_ANNOUNCED]);
        self::assertSame(0, $reply->payload[AdminCommandConstants::FIELD_ANNOUNCED_SESSIONS]);
        self::assertNotSame('', (string)$reply->payload[AdminCommandConstants::FIELD_ANNOUNCE_ERROR]);
    }

    /**
     * Drives one command through the agent under test.
     *
     * @param AbstractSessionsLibraryAgent $agent Agent under test
     * @param string $command Command-channel wire name to send
     * @param array<string, mixed> $payload Request payload
     */
    private function sendCommand(AbstractSessionsLibraryAgent $agent, string $command, array $payload): void
    {
        $agent->onSignalCommand(
            new CommandRequestDTO(correlationId: 'corr-1', command: $command, payload: $payload),
            '',
            '',
        );
    }

    /**
     * Carries the library's frame to the person's agent, and the agent's answer back.
     *
     * Asserts on the way that what the library queued is exactly one frame to the person's agent,
     * which is what pins that no reply went out before the write was answered.
     *
     * @param AdminGrantRouteTestAgent $library Library under test
     * @param AdminGrantRouteTestUserAgent $person Agent of the person the command names
     */
    private function carryThroughThePersonsAgent(AdminGrantRouteTestAgent $library, AdminGrantRouteTestUserAgent $person): void
    {
        $ask = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($ask, 'The write is asked of the person\'s agent');
        self::assertSame(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND, $ask->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $ask->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'Nothing is answered before the agent is');
        $person->onSignalAgent($ask->data, '', HilosSignalConstants::HILOS_USER_ADMIN_COMMAND);

        $answer = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($answer, 'The person\'s agent always answers');
        self::assertSame(HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE, $answer->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $answer->data);
        self::assertInstanceOf(UserAdminCommandDoneSignalData::class, $answer->data->data);
        $library->onSignalAgent($answer->data, '', HilosSignalConstants::HILOS_USER_ADMIN_COMMAND_DONE);
    }

    /**
     * Takes the session state frame the grant queued ahead of its reply.
     *
     * The fixture connection copy holds one socket, so this known session's frame names it.
     * A restatement without a known socket is covered separately: the project resolves that
     * frame through its own register, and the holder's open-session count stays zero.
     *
     * @param int $userId User the frame must name
     */
    private function consumeAnnouncement(int $userId): void
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal, 'A write that landed is announced to the person\'s tabs');
        // The frame travels to the project agent, so the queue holds it inside the envelope
        // sendToAgent() wraps every agent-addressed payload in.
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $frame = $signal->data->data;
        self::assertInstanceOf(SessionStateSignalData::class, $frame);
        self::assertSame($userId, $frame->userId);
        self::assertSame(self::LIVE_SESSION_TOKEN, $frame->sessionToken);
        self::assertSame([self::LIVE_ACCEPT_KEY], $frame->acceptKeys);
    }

    /**
     * Takes the single reply the agent queued and fails the test when it queued none.
     *
     * @return CommandReplyDTO The queued reply
     */
    private function consumeReply(): CommandReplyDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal, 'Every command branch answers exactly once');
        self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'No branch answers twice');

        return $signal->data;
    }
}

/**
 * Sessions library as the framework declares it. The announcement reads a person's sessions off a
 * runtime this suite stubs: the fixture states the one session it pretends to hold.
 */
final class AdminGrantRouteTestAgent extends AbstractSessionsLibraryAgent
{
    public function onStop(): void
    {
    }
}

/**
 * The person's agent with the framework's flag write replaced, so the route is pinned apart from
 * the person table: it records the call instead of writing a row, and can be told to fail the way
 * the framework refuses an unknown user.
 */
final class AdminGrantRouteTestUserAgent extends AbstractUserAgent
{
    /** @var ?array{int, bool} Person and flag the write was called with, or null when it was not */
    public ?array $applied = null;

    /** @var ?ItemNotFoundForUpdateException Failure the write raises instead of writing */
    public ?ItemNotFoundForUpdateException $refuseWith = null;

    /**
     * Records the grant, or fails the way the framework refuses an unknown user.
     *
     * @param bool $admin New admin flag
     * @throws ItemNotFoundForUpdateException When the test asked this write to refuse
     */
    protected function writeAdminFlag(bool $admin): void
    {
        if ($this->refuseWith !== null) {
            throw $this->refuseWith;
        }

        $this->applied = [(int)$this->getIndex(), $admin];
    }
}

/**
 * Runtime optionally holding one live session-stage connection for the grant announcement.
 *
 * The stored session fixture is independent: a socket may already exist in the project while
 * this holder's connection copy still has none.
 */
final class AdminGrantRouteTestRtContext extends RtContext
{
    /** @var bool Whether the holder's copy has learned the socket yet */
    public static bool $hasConnection = true;

    /** Mounts either the known socket or the copy before its runtime sync arrives. */
    public function configure(): void
    {
        $connections = AdminGrantRouteTestConnections::init();
        if (self::$hasConnection) {
            $connections->add(AdminGrantRouteTestConnection::create(
                'accept-1',
                7,
                'aaaaaaaabbbbbbbbccccccccdddddddd',
            ));
        }
        $this->_stateCollections[AdminGrantRouteTestConnections::RT_COLLECTION] = $connections;
    }
}

/**
 * Session-stage connection collection of the fixture project.
 */
final class AdminGrantRouteTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'adminGrantRouteTestConnections';

    public const string STATE_CLASS = AdminGrantRouteTestConnection::class;
}

/**
 * Session-stage connection row of the fixture project, adding nothing of its own.
 */
final class AdminGrantRouteTestConnection extends HilosSessionConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row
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
     * @param RtRowReader $diff Incoming field changes
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/**
 * Runtime whose connection lookup fails, standing in for a broken announcement path.
 *
 * The failure is mounted on the COLLECTION rather than on the context because
 * {@see RtContext::sessionConnectionsSource()} is final: what a test can make throw here is
 * the lookup the announcement calls, which is also the honest place for a runtime failure.
 */
final class AdminGrantRouteTestFailingRtContext extends RtContext
{
    public function configure(): void
    {
        $this->_stateCollections[AdminGrantRouteTestFailingConnections::RT_COLLECTION]
            = AdminGrantRouteTestFailingConnections::init();
    }
}

/**
 * Session-stage connection collection that refuses to name anybody's connections.
 */
final class AdminGrantRouteTestFailingConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'adminGrantRouteTestFailingConnections';

    public const string STATE_CLASS = AdminGrantRouteTestConnection::class;

    /**
     * Fails the way the announcement path fails: on the very first thing it asks the runtime.
     *
     * @param ?int $userId User id the announcement is asking about
     * @return array<string, AdminGrantRouteTestConnection> Never returned
     * @throws HilosException Always, which is the whole point of this fixture
     */
    public function findByUser(?int $userId): array
    {
        throw new HilosException('Runtime connections are unreadable');
    }
}

/** Active administrator list is independent of the in-memory grant recorder. */
final class AdminGrantRouteTestAudience extends AdminAudience
{
    public static array $ids = [];

    protected static function userIds(): array
    {
        return self::$ids;
    }
}

abstract class AdminGrantRouteTestHilos extends Hilos
{
    protected const string ADMIN_AUDIENCE = AdminGrantRouteTestAudience::class;
}

/**
 * People and merges for the grant route, with no database behind them.
 *
 * The route refuses a missing person before the hop. Everyone but
 * {@see AdminGrantCommandRouteTest::MISSING_USER_ID} is present, nobody is folded, and no erasure
 * has begun (HIL-1939). Every
 * other collection answers the reads the announcement makes on the way to its frame, with nothing.
 */
final class AdminGrantRouteTestDb extends HilosDbContext
{
    /**
     * @param string $name Collection name
     * @return AdminGrantRouteRows Rows of that collection
     */
    public function __get(string $name)
    {
        return new AdminGrantRouteRows($name);
    }
}

/** The few reads the address check and the grant's announcement make. */
final class AdminGrantRouteRows implements ArrayAccess
{
    /** @var list<object{token: string, expiresAt: ?int}> Stored sessions the holder can read */
    public static array $sessions = [];

    public function __construct(private string $name)
    {
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->offsetGet($offset) !== null;
    }

    public function offsetGet(mixed $offset): mixed
    {
        if ($this->name !== HilosDbContext::users || $offset === AdminGrantCommandRouteTest::MISSING_USER_ID) {
            return null;
        }

        return new AdminGrantRouteUser();
    }

    public function liveOf(int $userId): mixed
    {
        return null;
    }

    public function startedOf(int $userId): mixed
    {
        return null;
    }

    public function findByToken(string $token): mixed
    {
        return null;
    }

    /**
     * @param int $userId Person whose sessions the fixture holds
     * @return list<object{token: string, expiresAt: ?int}> Fixture session rows
     */
    public function findByUserId(int $userId): array
    {
        return self::$sessions;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
    }

    public function offsetUnset(mixed $offset): void
    {
    }
}

/** A person row the standing reads the block off, and nothing more. */
final class AdminGrantRouteUser
{
    public bool $block = false;
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Cluster\Connections\ConnectionOrderResult;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Group\Config\GroupAddressSource;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\Core\Group\DTO\GroupResponseSignalData;
use Hilos\Core\Group\DTO\GroupSubscriptionErrorSignalData;
use Hilos\Core\Group\GroupErrorCode;
use Hilos\Core\Group\GroupSubscriptionDispatcher;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Hilos as HilosFacade;
use Hilos\I18n\DTO\StringsGroupSignalData;
use Hilos\I18n\Translation\TranslationCatalog;
use Hilos\I18n\Translation\TranslationKey;
use Hilos\I18n\Translation\TranslationReader;
use Hilos\I18n\Translation\TranslationTags;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketGroupUpdateSubscriptionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Tests topology-driven routing for WebSocket group subscription signals.
 */
final class SignalRouterGroupSubscriptionRoutingTest extends TestCase
{
    private const string CONNECTION_OWNER = self::class;

    private ?SignalRouter $previousRouter = null;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
    }

    protected function tearDown(): void
    {
        // Tests install a router on the facade; restore the previous global.
        Hilos::$sr = $this->previousRouter;

        parent::tearDown();
    }

    public function testGroupSubscribeRoutesThroughProjectTopology(): void
    {
        $this->assertEquals(
            [
                new AgentDestination(SignalRouterTopologyTestGroup::SUBSCRIPTION_AGENT_TYPE),
            ],
            new SignalRouterGroupTopologyTestRouter()->getDestinations(
                $this->groupSubscribeSignal(SignalRouterTopologyTestGroup::GROUP),
            ),
        );
    }

    public function testGroupUpdateSubscriptionRoutesThroughProjectTopology(): void
    {
        $this->assertEquals(
            [
                new AgentDestination(SignalRouterTopologyTestGroup::SUBSCRIPTION_AGENT_TYPE),
            ],
            new SignalRouterGroupTopologyTestRouter()->getDestinations(new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::GROUP_UPDATE_SUBSCRIPTION),
                new SignalName(SignalRouterTopologyTestGroup::GROUP),
                new WebSocketGroupUpdateSubscriptionSignalDTO('accept-key', SignalRouterTopologyTestGroup::GROUP),
            )),
        );
    }

    public function testGroupUnsubscribeRoutesThroughProjectTopology(): void
    {
        $this->assertEquals(
            [
                new AgentDestination(SignalRouterTopologyTestGroup::SUBSCRIPTION_AGENT_TYPE),
            ],
            new SignalRouterGroupTopologyTestRouter()->getDestinations(new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::GROUP_UNSUBSCRIBE),
                new SignalName(SignalRouterTopologyTestGroup::GROUP),
                new WebSocketGroupUnsubscribeSignalDTO('accept-key', SignalRouterTopologyTestGroup::GROUP),
            )),
        );
    }

    public function testUnregisteredGroupUsesProjectFallback(): void
    {
        $this->assertEquals(
            [
                new AgentDestination(SignalRouterTopologyFallbackTestRouter::FALLBACK_AGENT_TYPE),
            ],
            new SignalRouterGroupTopologyFallbackTestRouter()->getDestinations(
                $this->groupSubscribeSignal('unregistered_group'),
            ),
        );
    }

    public function testBaseRouterDoesNotRouteUnregisteredGroupWithoutFallback(): void
    {
        $this->assertEquals(
            [],
            new SignalRouter()->getDestinations($this->groupSubscribeSignal('unregistered_group')),
        );
    }

    public function testGroupSubscribeWithoutAGroupBuildsNoRoute(): void
    {
        // The name carries a routable group on purpose: subscribe reads the group
        // from its payload, so a payload without one builds no route regardless.
        $this->assertSame(
            [],
            new SignalRouterGroupTopologyTestRouter()->getDestinations(new SignalDTO(
                new SignalSource(SignalSource::WEBSOCKET),
                new SignalType(SignalTypeConstants::GROUP_SUBSCRIBE),
                new SignalName(SignalRouterTopologyTestGroup::GROUP),
                new WebSocketGroupSubscribeSignalDTO('accept-key'),
            )),
        );
    }

    public function testResolveGroupNameReadsTheProjectRegistry(): void
    {
        $match = new SignalRouterGroupTopologyTestRouter()->resolveGroupName(
            SignalRouterTopologyTestGroup::GROUP,
        );

        self::assertNotNull($match);
        self::assertSame(SignalRouterTopologyTestGroup::class, $match->groupClass);
        self::assertNull($match->param);
    }

    public function testResolveGroupNameMatchesByTheHeadOfAParameterizedName(): void
    {
        $match = new SignalRouterGroupTopologyTestRouter()->resolveGroupName(
            SignalRouterTopologyTestGroup::GROUP . ':42',
        );

        self::assertNotNull($match);
        self::assertSame(SignalRouterTopologyTestGroup::class, $match->groupClass);
        self::assertSame('42', $match->param);
    }

    public function testBaseRouterResolvesNoGroupClassBecauseItsRegistryIsEmpty(): void
    {
        // The reason resolution is the router's job and not a static read of the facade by
        // name: the registry lives on the PROJECT facade, and the framework's own is empty by
        // construction. Code that read `Hilos::getGroupClasses()` directly would land here -
        // on nothing - while looking exactly like code that works, and every group join in
        // every demo would be refused as unserved (HIL-721).
        self::assertNull(
            new SignalRouter()->resolveGroupName(SignalRouterTopologyTestGroup::GROUP),
        );
    }

    public function testDispatcherFindsTheGroupClassThroughTheRouter(): void
    {
        // The regression guard for the defect that cost a full run (HIL-721): the dispatcher
        // used to read the registry off the facade by name, which resolves to the framework's
        // own empty one, so every join in every demo was refused as unserved. The fixture group
        // declares no admission, so a dispatcher that FOUND it refuses with group_forbidden -
        // and one that did not, with group_not_served. The two codes tell the paths apart.
        Hilos::$sr = new SignalRouterGroupTopologyTestRouter();

        new GroupSubscriptionDispatcher(new SignalRouterGroupTestAgent())->dispatchSubscribe(
            new WebSocketGroupSubscribeSignalDTO('accept-key', SignalRouterTopologyTestGroup::GROUP),
            SignalRouterTopologyTestGroup::GROUP, 0, static fn (): bool => true, static function (): void {
            },
        );

        $queued = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($queued);
        self::assertSame(SignalConstants::SUBSCRIPTION_GROUP_ERROR, $queued->signalName->getName());

        $error = $queued->data;
        self::assertInstanceOf(WebSocketSignalData::class, $error);
        $payload = $error->data;
        self::assertInstanceOf(GroupSubscriptionErrorSignalData::class, $payload);
        self::assertSame(GroupErrorCode::FORBIDDEN, $payload->errorCode);
        self::assertNull(Hilos::$sr->takeNextQueuedSignal(), 'Refusal queues neither a join nor an initial group response');

        WireContract::read('frame/subscription_group_error.json')->prove([
            'forbidden' => static fn(WireContractCase $case) => $case->assertSent(WireContractServer::frame($queued)),
        ]);
    }

    public function testSendsTheGroupResponseFramesOfItsWireContractSample(): void
    {
        $previousBrowser = Hilos::$browser;
        $browser = $this->createStub(BrowserContext::class);
        $browser->method('connectionIdentity')->willReturn(ConnectionIdentity::resolved(42));

        try {
            Hilos::$browser = $browser;
            $this->withRegisteredConnection(42, function (): void {
                WireContract::read('frame/group_response.json')->prove([
                    'with-payload' => fn(WireContractCase $case) => $case->assertSent(
                        WireContractServer::frame($this->groupResponseFor(SignalRouterMemberTestGroup::GROUP)),
                    ),
                    'without-payload' => fn(WireContractCase $case) => $case->assertSent(
                        WireContractServer::frame($this->groupResponseFor(SignalRouterAdmittingTestGroup::GROUP)),
                    ),
                    'strings-layout' => fn(WireContractCase $case) => $case->assertSent(
                        WireContractServer::frame($this->groupResponseFor(SignalRouterStringsTestGroup::GROUP . ':layout')),
                    ),
                ]);
            });
        } finally {
            Hilos::$browser = $previousBrowser;
        }
    }

    /**
     * The notification bell rejoins after protected mode to refresh its snapshot.
     * A join of a held group earns another answer and reuses the membership.
     */
    public function testASecondJoinOfAHeldGroupIsAnsweredAgainAndLeavesOneMembership(): void
    {
        $this->withRegisteredConnection(null, static function (int $initialMembershipGeneration): void {
            $socket = new GroupSocketFixture();
            $socket->open('accept-key');
            try {
                $dispatcher = new GroupSubscriptionDispatcher(new SignalRouterGroupTestAgent());
                $join = new WebSocketGroupSubscribeSignalDTO('accept-key', SignalRouterSnapshotTestGroup::GROUP);
                $answers = [];
                $joinGenerations = [];
                $operationIds = [];
                for ($entry = 0; $entry < 2; ++$entry) {
                    $dispatcher->dispatchSubscribe(
                        $join, SignalRouterSnapshotTestGroup::GROUP, $initialMembershipGeneration,
                        static fn (): bool => true, static function (): void {
                        },
                    );
                    [$request, $answer] = $socket->drain();
                    self::assertInstanceOf(GroupOperationDispatch::class, $request);
                    $joinGenerations[] = $request->operation->membershipGeneration;
                    self::assertSame(SignalTypeConstants::GROUP_RESPONSE, $answer->signalName->getName());
                    self::assertInstanceOf(WebSocketSignalData::class, $answer->data);
                    self::assertInstanceOf(GroupResponseSignalData::class, $answer->data->data);
                    self::assertNotNull($answer->data->data->payload);
                    $answers[] = $answer->data->targetAcceptKey;
                    $operationIds[] = $answer->meta[SignalDTO::GROUP_OPERATION_ID];
                }
                self::assertSame(['accept-key', 'accept-key'], $answers);
                self::assertSame([$initialMembershipGeneration, $initialMembershipGeneration], $joinGenerations);
                self::assertNotSame($operationIds[0], $operationIds[1]);
                self::assertSame(
                    SignalRouterSnapshotTestGroup::GROUP, $socket->router->groupSubscriptionName('accept-key', SignalRouterSnapshotTestGroup::GROUP),
                );
                self::assertNull(Hilos::$sr->groupSubscriptionName('accept-key', SignalRouterSnapshotTestGroup::GROUP));
            } finally {
                $socket->close();
            }
        });
    }

    /**
     * Registers the joining connection and gives the test a router with an empty queue.
     *
     * @param ?int $userId User behind the connection
     * @param Closure(int): void $exercise Test receiving the initial membership generation
     */
    private function withRegisteredConnection(?int $userId, Closure $exercise): void
    {
        $previousRt = Hilos::$rt;
        $previousAgentId = ExecutionContext::currentAgentId();

        try {
            Hilos::$rt = new BindUserGroupsRtContext();
            Hilos::$rt->configure();
            RtTruthSourceRegistry::register(
                BindUserGroupsRtContext::connections,
                TruthSourceKeys::all(),
                self::CONNECTION_OWNER,
            );

            // Keep the connection registration's RT-sync messages off the join router.
            Hilos::$sr = new SignalRouterGroupTopologyTestRouter();
            ExecutionContext::setCurrentAgentId(self::CONNECTION_OWNER);
            try {
                $connection = Hilos::$rt->connectionsRegistry()->actions->register('accept-key', $userId);
            } finally {
                ExecutionContext::setCurrentAgentId($previousAgentId);
            }

            Hilos::$sr = new SignalRouterGroupTopologyTestRouter();
            $exercise($connection->membershipGeneration);
        } finally {
            RtTruthSourceRegistry::unregister(
                BindUserGroupsRtContext::connections,
                self::CONNECTION_OWNER,
            );
            ExecutionContext::setCurrentAgentId($previousAgentId);
            Hilos::$rt = $previousRt;
            Hilos::$sr = $this->previousRouter;
        }
    }

    /**
     * @param string $requestedGroup Group name sent by the client
     * @return SignalDTO Reply queued for the joining connection
     */
    private function groupResponseFor(string $requestedGroup): SignalDTO
    {
        $socket = new GroupSocketFixture();
        $socket->open('accept-key');
        try {
            new GroupSubscriptionDispatcher(new SignalRouterGroupTestAgent())->dispatchSubscribe(
                new WebSocketGroupSubscribeSignalDTO('accept-key', $requestedGroup), $requestedGroup, 0,
                static fn (): bool => true, static function (): void {
                },
            );
            $join = Hilos::$sr->takeNextQueuedSignal();
            self::assertInstanceOf(GroupOperationDispatch::class, $join);
            self::assertNull(Hilos::$sr->takeNextQueuedSignal(), 'A pending join cannot queue its initial response');
            self::assertNull($socket->router->groupSubscriptionName('accept-key', $requestedGroup));

            $receipt = $socket->apply($join);
            self::assertSame(ConnectionOrderResult::Applied, $receipt->groupResult);
            self::assertNotNull($receipt->groupOperationId);
            self::assertNull(Hilos::$sr->takeNextQueuedSignal(), 'The originating worker has yet to consume the receipt');

            self::assertNotNull($join->complete);
            ($join->complete)($receipt->groupResult, $receipt->groupOperationId);
            $response = Hilos::$sr->takeNextQueuedSignal();
            self::assertInstanceOf(SignalDTO::class, $response);
            self::assertSame($receipt->groupOperationId, $response->meta[SignalDTO::GROUP_OPERATION_ID]);
        } finally {
            $socket->close();
        }
        self::assertSame(SignalTypeConstants::GROUP_RESPONSE, $response->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $response->data);
        self::assertSame('accept-key', $response->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $response;
    }

    /**
     * Creates a group subscribe signal for routing tests.
     *
     * @param string $group Group name
     * @return SignalDTO Subscribe signal
     */
    private function groupSubscribeSignal(string $group): SignalDTO
    {
        return new SignalDTO(
            new SignalSource(SignalSource::WEBSOCKET),
            new SignalType(SignalTypeConstants::GROUP_SUBSCRIBE),
            new SignalName($group),
            new WebSocketGroupSubscribeSignalDTO('accept-key', $group),
        );
    }
}

final class SignalRouterGroupTestAgent implements PageAgentInterface
{
    /**
     * @return string Fixture agent id
     */
    public function getId(): string
    {
        return 'group-test-agent';
    }

    /**
     * @return SignalSourceInterface Fixture signal source the dispatcher signs its frames with
     */
    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT);
    }
}

final class SignalRouterGroupTopologyTestRouter extends SignalRouter
{
    /**
     * Returns fixture facade for topology reads.
     *
     * @return class-string<HilosFacade> Fixture facade class
     */
    protected function hilosClass(): string
    {
        return SignalRouterGroupTopologyTestHilos::class;
    }
}

final class SignalRouterGroupTopologyFallbackTestRouter extends SignalRouter
{
    public const string FALLBACK_AGENT_TYPE = 'fallback_agent';

    /**
     * Returns fixture facade for topology reads.
     *
     * @return class-string<HilosFacade> Fixture facade class
     */
    protected function hilosClass(): string
    {
        return SignalRouterGroupTopologyTestHilos::class;
    }

    /**
     * Returns fixture fallback agent for unregistered groups.
     *
     * @return ?string Fallback agent type
     */
    protected function getDefaultGroupSubscriptionAgentType(): ?string
    {
        return self::FALLBACK_AGENT_TYPE;
    }
}

final class SignalRouterTopologyTestGroup extends AbstractGroup
{
    public const string GROUP = 'topology_group';

    public const string SUBSCRIPTION_AGENT_TYPE = 'topology_agent';
}

class SignalRouterAdmittingTestGroup extends AbstractGroup
{
    public const string GROUP = 'admitting_group';

    public const string SUBSCRIPTION_AGENT_TYPE = 'topology_agent';

    /**
     * Admits every connection: the fixture exists to reach the answer, not to judge.
     *
     * @param string $acceptKey WebSocket accept key of the joining connection
     * @param array<string, string> $params Subscription params carried by the join frame
     */
    protected function assertSubscribable(string $acceptKey, array $params): void
    {
    }
}

final class SignalRouterSnapshotTestGroup extends SignalRouterAdmittingTestGroup
{
    public const string GROUP = 'snapshot_group';

    /**
     * @param array<string, string> $params Subscription params carried by the join frame
     * @return SignalDataInterface Snapshot object with no fields
     */
    protected function buildGroupPayload(array $params): SignalDataInterface
    {
        return new SignalData();
    }
}

final class SignalRouterMemberTestGroup extends SignalRouterAdmittingTestGroup
{
    public const string GROUP = 'member_group';

    public const GroupAddressSource ADDRESS = GroupAddressSource::SESSION_USER;

    /**
     * @param array<string, string> $params Subscription params carried by the join frame
     * @return SignalDataInterface Snapshot sent on join
     */
    protected function buildGroupPayload(array $params): SignalDataInterface
    {
        return new SignalData(['count' => 3]);
    }
}

final class SignalRouterStringsTestGroup extends SignalRouterAdmittingTestGroup
{
    public const string GROUP = 'hilos_strings';

    public const GroupAddressSource ADDRESS = GroupAddressSource::PARAM;

    /**
     * @param array<string, string> $params Subscription params carried by the join frame
     * @return StringsGroupSignalData Strings from a fixed catalog independent of the built-in layout
     */
    protected function buildGroupPayload(array $params): StringsGroupSignalData
    {
        $catalog = TranslationCatalog::fromDeclarations([
            TranslationKey::GROUPS => [
                'layout' => [
                    TranslationKey::PURPOSE => 'Application menu',
                    TranslationKey::STRINGS => [
                        'menu_logout' => [TranslationKey::TEXT => ['ru' => 'Выйти']],
                    ],
                ],
            ],
        ], []);

        return StringsGroupSignalData::fromGroup(
            $catalog->group(explode(':', $this->fullGroupName(), 2)[1]),
            new TranslationReader($catalog, new TranslationTags('ru', null, 'en')),
        );
    }
}

final class SignalRouterGroupTopologyTestDbContext extends HilosDbContext
{
    /**
     * No-op DB configuration for router topology tests.
     */
    public function configure(): void
    {
    }
}

final class SignalRouterGroupTopologyTestHilos extends HilosFacade
{
    public const array GROUPS = [
        SignalRouterTopologyTestGroup::GROUP => SignalRouterTopologyTestGroup::class,
        SignalRouterAdmittingTestGroup::GROUP => SignalRouterAdmittingTestGroup::class,
        SignalRouterMemberTestGroup::GROUP => SignalRouterMemberTestGroup::class,
        SignalRouterSnapshotTestGroup::GROUP => SignalRouterSnapshotTestGroup::class,
        SignalRouterStringsTestGroup::GROUP => SignalRouterStringsTestGroup::class,
    ];

    /**
     * Creates a no-op DB context for tests.
     *
     * @return HilosDbContext Test DB context
     */
    protected static function createDb(): HilosDbContext
    {
        return new SignalRouterGroupTopologyTestDbContext();
    }
}

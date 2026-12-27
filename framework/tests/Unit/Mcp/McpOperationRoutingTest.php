<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Mcp;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Agent\Daemon\AbstractAgentDaemon;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Topology\Exception\InvalidTopologyException;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Hilos;
use Hilos\Mcp\DTO\McpOperationReplySignalData;
use Hilos\Mcp\DTO\McpOperationRequestSignalData;
use Hilos\Mcp\McpAccess;
use Hilos\Mcp\McpAddress;
use Hilos\Mcp\McpLevel;
use Hilos\Mcp\McpOperationKey;
use Hilos\Mcp\Site\AbstractSiteMcpAgent;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureHilos;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureNoteAgent;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureNoteAgentDaemon;
use Hilos\Tests\Fixtures\Mcp\McpDeliveryFixtureQuoteAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgent;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureAgentDaemon;
use Hilos\Tests\Fixtures\Mcp\SiteMcpFixtureHilos;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * The way of an operation from the Site MCP server to its executor and of the reply back.
 *
 * No context is mounted, as routing in the master may read neither the database nor the runtime.
 */
final class McpOperationRoutingTest extends TestCase
{
    private const string CORRELATION_ID = '0123456789abcdef0123456789abcdef';

    private ?HilosDbContext $previousDb = null;

    private ?RtContext $previousRuntime = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousRuntime = Hilos::$rt;
        Hilos::$db = null;
        Hilos::$rt = null;
    }

    protected function tearDown(): void
    {
        Hilos::$rt = $this->previousRuntime;
        Hilos::$db = $this->previousDb;
        parent::tearDown();
    }

    /** @return iterable<string, array{McpOperationRequestSignalData, string}> Call and the agent that executes it */
    public static function calls(): iterable
    {
        yield 'direct call of a guest' => [self::call(McpDeliveryFixtureHilos::QUOTE), McpDeliveryFixtureQuoteAgent::AGENT_TYPE];
        yield 'target of a runner' => [
            self::call(McpDeliveryFixtureHilos::NOTE_CHANGE, 7, McpLevel::CHANGE),
            McpDeliveryFixtureNoteAgent::AGENT_TYPE,
        ];
    }

    /**
     * @param McpOperationRequestSignalData $call Call to route
     * @param string $executor Type of its only recipient
     */
    #[DataProvider('calls')]
    public function testAnOperationGoesToItsOnlyExecutorTypedOrNot(McpOperationRequestSignalData $call, string $executor): void
    {
        $router = new TestProjectSignalRouter(McpDeliveryFixtureHilos::class);

        self::assertEquals([new AgentDestination($executor)], $router->getDestinations(self::operationSignal($call)));
        self::assertEquals(
            [new AgentDestination($executor)],
            $router->getDestinations(self::operationSignal(new SignalData($call->toArray()))),
        );
    }

    public function testTheExecutorIsTheOneOfTheServedFacadeAndItsDeclarationsAreReadOnce(): void
    {
        $router = new class extends SignalRouter {
            /** @var class-string<Hilos> Facade served now */
            public string $facade = McpDeliveryFixtureHilos::class;

            /** @return class-string<Hilos> Facade served now */
            protected function hilosClass(): string
            {
                return $this->facade;
            }
        };
        $quote = self::operationSignal(self::call(McpDeliveryFixtureHilos::QUOTE));

        self::assertEquals([new AgentDestination(McpDeliveryFixtureQuoteAgent::AGENT_TYPE)], $router->getDestinations($quote));

        $router->facade = McpRoutingOtherHilos::class;
        McpRoutingOtherHilos::$reads = 0;
        self::assertEquals([new AgentDestination(McpDeliveryFixtureNoteAgent::AGENT_TYPE)], $router->getDestinations($quote));
        self::assertEquals([new AgentDestination(McpDeliveryFixtureNoteAgent::AGENT_TYPE)], $router->getDestinations($quote));
        self::assertSame(1, McpRoutingOtherHilos::$reads);
    }

    /** @return iterable<string, array{class-string<Hilos>, SignalDTO}> Facade and a signal it routes nowhere */
    public static function unroutedOperations(): iterable
    {
        $quote = self::call(McpDeliveryFixtureHilos::QUOTE);
        yield 'project without the server' => [McpRoutingServerlessHilos::class, self::operationSignal($quote)];
        yield 'server without operations' => [SiteMcpFixtureHilos::class, self::operationSignal($quote)];
        yield 'operation with an unregistered executor' => [McpRoutingUnregisteredHilos::class, self::operationSignal($quote)];

        yield 'sender that is another agent' => [
            McpRoutingOtherHilos::class,
            self::operationSignal($quote, new SignalSource(SignalSource::AGENT, McpDeliveryFixtureNoteAgent::AGENT_TYPE)),
        ];
        yield 'sender that is an indexed server' => [
            McpRoutingOtherHilos::class,
            self::operationSignal($quote, new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP, '1')),
        ];
        yield 'sender that is a worker' => [
            McpRoutingOtherHilos::class,
            self::operationSignal($quote, new SignalSource(SignalSource::WORKER, HilosAgentType::HILOS_SITE_MCP)),
        ];

        yield 'operation nobody declares' => [McpRoutingOtherHilos::class, self::operationSignal(self::call('fixture_unknown'))];
        yield 'operation of the admin address' => [McpRoutingOtherHilos::class, self::operationSignal(self::call('fixture_audit'))];
        yield 'service operation' => [McpRoutingOtherHilos::class, self::operationSignal(self::call('find_operation'))];

        $incomplete = $quote->toArray();
        unset($incomplete[McpOperationRequestSignalData::userId]);
        yield 'call without a field' => [McpRoutingOtherHilos::class, self::operationSignal(new SignalData($incomplete))];
        yield 'call outside the agent envelope' => [
            McpRoutingOtherHilos::class,
            new SignalDTO(
                new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_SITE_MCP),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HilosSignalConstants::HILOS_MCP_OPERATION),
                $quote,
            ),
        ];
    }

    /**
     * @param class-string<Hilos> $facade Facade the router serves
     * @param SignalDTO $signal Signal without a recipient there
     */
    #[DataProvider('unroutedOperations')]
    public function testAnOperationWithoutARouteHasNoRecipient(string $facade, SignalDTO $signal): void
    {
        self::assertSame([], new TestProjectSignalRouter($facade)->getDestinations($signal));
    }

    public function testTheReplyGoesToTheServerWhicheverAgentSendsIt(): void
    {
        $router = new TestProjectSignalRouter(McpDeliveryFixtureHilos::class);
        $reply = McpOperationReplySignalData::ok(self::CORRELATION_ID, McpDeliveryFixtureHilos::QUOTE, '1');

        foreach ([new McpDeliveryFixtureQuoteAgent(), new McpDeliveryFixtureNoteAgent()] as $executor) {
            self::assertEquals([new AgentDestination(HilosAgentType::HILOS_SITE_MCP)], $router->getDestinations(new SignalDTO(
                $executor->getAgentSignalSource(),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HilosSignalConstants::HILOS_SITE_MCP_REPLY),
                new AgentSignalData($reply),
            )));
        }
    }

    public function testTheReceivingWorkerGetsTheCallTypedWithItsReceipt(): void
    {
        $router = new TestProjectSignalRouter(McpDeliveryFixtureHilos::class);
        $call = self::call(McpDeliveryFixtureHilos::QUOTE);

        $received = $router->createAgentSignalPayloadDTO(
            HilosSignalConstants::HILOS_MCP_OPERATION,
            new AgentSignalData(new SignalData($call->toArray()), 41),
        );

        self::assertEquals($call, $received->data);
        self::assertSame(41, $received->receiptId);

        $this->expectException(InvalidAgentSignalPayloadException::class);
        $router->createAgentSignalPayloadDTO(HilosSignalConstants::HILOS_MCP_OPERATION, new AgentSignalData(new SignalData([])));
    }

    public function testTheDeliveryFixtureIsAValidTopology(): void
    {
        $this->expectNotToPerformAssertions();

        McpDeliveryFixtureHilos::validateTopology();
    }

    /** @return iterable<string, array{McpDeliveryFixtureHilos, list<string>}> Facade and every error its start reports */
    public static function invalidRegistrations(): iterable
    {
        $single = 'AGENTS[hilos_site_mcp] must be one instance cluster-wide, without indexed and scope NODE:'
            . ' a reply names neither an instance nor a node';
        yield 'indexed server' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [AgentRegistryKey::INDEXED => true] + parent::AGENTS[HilosAgentType::HILOS_SITE_MCP],
                ] + parent::AGENTS;
            },
            [
                'hilos[0] ("find_operation"): agentType "hilos_site_mcp" requires an index to select an agent instance.',
                'hilos[1] ("run_read"): agentType "hilos_site_mcp" requires an index to select an agent instance.',
                'hilos[2] ("run_change"): agentType "hilos_site_mcp" requires an index to select an agent instance.',
                'hilos[3] ("run_delete"): agentType "hilos_site_mcp" requires an index to select an agent instance.',
                $single,
            ],
        ];
        yield 'server on every node' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [AgentRegistryKey::SCOPE => AgentScope::NODE]
                        + parent::AGENTS[HilosAgentType::HILOS_SITE_MCP],
                ] + parent::AGENTS;
            },
            [
                'hilos[0] ("find_operation"): agentType "hilos_site_mcp" requires a node to select an agent instance.',
                'hilos[1] ("run_read"): agentType "hilos_site_mcp" requires a node to select an agent instance.',
                'hilos[2] ("run_change"): agentType "hilos_site_mcp" requires a node to select an agent instance.',
                'hilos[3] ("run_delete"): agentType "hilos_site_mcp" requires a node to select an agent instance.',
                $single,
            ],
        ];

        yield 'server class that is no agent' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [
                        AgentRegistryKey::WORKER => stdClass::class,
                        AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            ['AGENTS[hilos_site_mcp][worker] class stdClass must extend ' . AbstractAgent::class],
        ];

        $noReply = 'must declare AGENT_SIGNALS[hilos_site_mcp_reply] as ' . McpOperationReplySignalData::class
            . ': without it the replies of the executors do not reach the server';
        yield 'server that dropped the reply' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [
                        AgentRegistryKey::WORKER => McpRoutingReplylessSiteAgent::class,
                        AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            ['AGENTS[hilos_site_mcp] class ' . McpRoutingReplylessSiteAgent::class . " {$noReply}"],
        ];
        yield 'server that takes the reply untyped' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [
                        AgentRegistryKey::WORKER => McpRoutingUntypedReplySiteAgent::class,
                        AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            ['AGENTS[hilos_site_mcp] class ' . McpRoutingUntypedReplySiteAgent::class . " {$noReply}"],
        ];
        yield 'server that takes the reply as another message' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [
                        AgentRegistryKey::WORKER => McpRoutingOtherReplySiteAgent::class,
                        AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            ['AGENTS[hilos_site_mcp] class ' . McpRoutingOtherReplySiteAgent::class . " {$noReply}"],
        ];
        yield 'server that addresses the reply by a field' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [
                        AgentRegistryKey::WORKER => McpRoutingIndexedReplySiteAgent::class,
                        AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            ['AGENTS[hilos_site_mcp] class ' . McpRoutingIndexedReplySiteAgent::class . " {$noReply}"],
        ];
        yield 'reply class that is no message' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    HilosAgentType::HILOS_SITE_MCP => [
                        AgentRegistryKey::WORKER => McpRoutingBrokenReplySiteAgent::class,
                        AgentRegistryKey::DAEMON => SiteMcpFixtureAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            [
                'AGENTS[hilos_site_mcp] class ' . McpRoutingBrokenReplySiteAgent::class
                    . ' AGENT_SIGNALS[hilos_site_mcp_reply] class stdClass must implement ' . SignalDataInterface::class,
                'Computed agent signal DTO route hilos_site_mcp_reply must reference a valid SignalDataInterface class',
            ],
        ];

        yield 'second owner of the reply' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = parent::AGENTS + [
                    McpRoutingReplyOwnerAgent::AGENT_TYPE => [
                        AgentRegistryKey::WORKER => McpRoutingReplyOwnerAgent::class,
                        AgentRegistryKey::DAEMON => McpRoutingReplyOwnerAgentDaemon::class,
                    ],
                ];
            },
            [
                'Agent signal hilos_site_mcp_reply is declared by multiple agents: hilos_site_mcp and fixture_reply_owner',
                'Agent signal route hilos_site_mcp_reply is missing from computed agent signal routes',
            ],
        ];
        yield 'page that takes the reply' => [
            new class extends McpDeliveryFixtureHilos {
                public const array PAGES = [McpRoutingReplyPage::PAGE => McpRoutingReplyPage::class];
            },
            ['Agent signal hilos_site_mcp_reply is declared by both page-owned and agent-owned routes'],
        ];

        yield 'page that takes the operations' => [
            new class extends McpDeliveryFixtureHilos {
                public const array PAGES = [McpRoutingOperationPage::PAGE => McpRoutingOperationPage::class];
            },
            [
                'PAGES[fixture_operation_page] must not declare hilos_mcp_operation in SIGNALS:'
                    . ' it goes to the executor of the operation it names',
            ],
        ];
        yield 'agent that takes the operations without a server' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    McpDeliveryFixtureNoteAgent::AGENT_TYPE => [
                        AgentRegistryKey::WORKER => McpRoutingOperationOwnerAgent::class,
                        AgentRegistryKey::DAEMON => McpDeliveryFixtureNoteAgentDaemon::class,
                    ],
                    McpDeliveryFixtureQuoteAgent::AGENT_TYPE => parent::AGENTS[McpDeliveryFixtureQuoteAgent::AGENT_TYPE],
                ];
            },
            [
                'AGENTS[fixture_note_agent] must not declare hilos_mcp_operation in AGENT_SIGNALS:'
                    . ' it goes to the executor of the operation it names',
            ],
        ];

        yield 'server beside a declaration that repeats a name' => [
            new class extends McpDeliveryFixtureHilos {
                protected const array MCP_OPERATIONS = [...parent::MCP_OPERATIONS, parent::MCP_OPERATIONS[0]];
            },
            ['project[2]: name "fixture_quote" duplicates project[0].'],
        ];
        yield 'agent that cannot execute its operations' => [
            new class extends McpRoutingOtherHilos {
                public const array AGENTS = [
                    McpDeliveryFixtureNoteAgent::AGENT_TYPE => [
                        AgentRegistryKey::WORKER => McpRoutingPlainAgent::class,
                        AgentRegistryKey::DAEMON => McpDeliveryFixtureNoteAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            [
                'AGENTS[fixture_note_agent] class ' . McpRoutingPlainAgent::class . ' must implement Hilos\Mcp\McpOperationExecutor'
                    . ' to execute the site MCP operations fixture_quote, fixture_note_change',
            ],
        ];
        yield 'executor class that is no agent' => [
            new class extends McpDeliveryFixtureHilos {
                public const array AGENTS = [
                    McpDeliveryFixtureNoteAgent::AGENT_TYPE => [
                        AgentRegistryKey::WORKER => stdClass::class,
                        AgentRegistryKey::DAEMON => McpDeliveryFixtureNoteAgentDaemon::class,
                    ],
                ] + parent::AGENTS;
            },
            ['AGENTS[fixture_note_agent][worker] class stdClass must extend ' . AbstractAgent::class],
        ];
    }

    /**
     * @param McpDeliveryFixtureHilos $facade Project with one mistake
     * @param list<string> $errors Every error in the order it is reported
     */
    #[DataProvider('invalidRegistrations')]
    public function testTheStartReportsEachMistakeOnce(McpDeliveryFixtureHilos $facade, array $errors): void
    {
        try {
            $facade::validateTopology();
            self::fail('The topology was accepted.');
        } catch (InvalidTopologyException $exception) {
            self::assertSame($errors, array_slice(explode("\n- ", $exception->getMessage()), 1));
        }
    }

    /**
     * @param string $operation Operation to call
     * @param ?int $userId Person who calls, or null for a guest
     * @param ?McpLevel $runLevel Level of the runner, or null for a direct call
     */
    private static function call(string $operation, ?int $userId = null, ?McpLevel $runLevel = null): McpOperationRequestSignalData
    {
        return new McpOperationRequestSignalData(self::CORRELATION_ID, $operation, McpAddress::SITE, $userId, $runLevel, '{"amount":2.0}');
    }

    /**
     * @param SignalDataInterface $call Call as it was sent
     * @param ?SignalSourceInterface $source Sender, the server's own agent when omitted
     */
    private static function operationSignal(SignalDataInterface $call, ?SignalSourceInterface $source = null): SignalDTO
    {
        return new SignalDTO(
            $source ?? new SiteMcpFixtureAgent()->getAgentSignalSource(),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName(HilosSignalConstants::HILOS_MCP_OPERATION),
            new AgentSignalData($call),
        );
    }
}

/** The delivery project with both site operations on one agent, beside a service and an admin operation. */
class McpRoutingOtherHilos extends McpDeliveryFixtureHilos
{
    /** Times the declarations were read */
    public static int $reads = 0;

    protected const array MCP_OPERATIONS = [
        [McpOperationKey::AGENT_TYPE => McpDeliveryFixtureNoteAgent::AGENT_TYPE] + parent::MCP_OPERATIONS[0],
        parent::MCP_OPERATIONS[1],
    ];

    /** @return list<array<string, mixed>> Service and admin declarations */
    protected static function frameworkMcpOperations(): array
    {
        self::$reads++;

        $executor = [McpOperationKey::AGENT_TYPE => McpDeliveryFixtureQuoteAgent::AGENT_TYPE];

        return [
            $executor + McpTestOperations::service('find_operation', McpLevel::READ),
            $executor + McpTestOperations::operation('fixture_audit', McpAddress::ADMIN, McpAccess::ADMIN),
        ];
    }
}

final class McpRoutingServerlessHilos extends McpDeliveryFixtureHilos
{
    public const array AGENTS = [
        McpDeliveryFixtureQuoteAgent::AGENT_TYPE => parent::AGENTS[McpDeliveryFixtureQuoteAgent::AGENT_TYPE],
        McpDeliveryFixtureNoteAgent::AGENT_TYPE => parent::AGENTS[McpDeliveryFixtureNoteAgent::AGENT_TYPE],
    ];
}

final class McpRoutingUnregisteredHilos extends McpDeliveryFixtureHilos
{
    public const array AGENTS = [HilosAgentType::HILOS_SITE_MCP => parent::AGENTS[HilosAgentType::HILOS_SITE_MCP]];
}

final class McpRoutingReplylessSiteAgent extends AbstractSiteMcpAgent
{
    public const array AGENT_SIGNALS = [];
}

final class McpRoutingUntypedReplySiteAgent extends AbstractSiteMcpAgent
{
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SITE_MCP_REPLY];
}

final class McpRoutingOtherReplySiteAgent extends AbstractSiteMcpAgent
{
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SITE_MCP_REPLY => McpOperationRequestSignalData::class];
}

final class McpRoutingIndexedReplySiteAgent extends AbstractSiteMcpAgent
{
    public const array AGENT_SIGNALS = [
        HilosSignalConstants::HILOS_SITE_MCP_REPLY => [
            AgentSignalConfigKey::INDEX_FIELD => McpOperationReplySignalData::correlationId,
            AgentSignalConfigKey::DTO => McpOperationReplySignalData::class,
        ],
    ];
}

final class McpRoutingBrokenReplySiteAgent extends AbstractSiteMcpAgent
{
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SITE_MCP_REPLY => stdClass::class];
}

/** An agent registered as the executor that never became one. */
class McpRoutingPlainAgent extends AbstractAgent
{
    public const string AGENT_TYPE = McpDeliveryFixtureNoteAgent::AGENT_TYPE;

    public function onStop(): void
    {
    }
}

final class McpRoutingOperationOwnerAgent extends McpRoutingPlainAgent
{
    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_MCP_OPERATION => McpOperationRequestSignalData::class];
}

final class McpRoutingReplyOwnerAgent extends McpRoutingPlainAgent
{
    public const string AGENT_TYPE = 'fixture_reply_owner';

    public const array AGENT_SIGNALS = [HilosSignalConstants::HILOS_SITE_MCP_REPLY => McpOperationReplySignalData::class];
}

final class McpRoutingReplyOwnerAgentDaemon extends AbstractAgentDaemon
{
    public const string AGENT_TYPE = McpRoutingReplyOwnerAgent::AGENT_TYPE;

    public function requiresMonopolisticProcess(): bool
    {
        return false;
    }
}

final class McpRoutingReplyPage extends AbstractPage
{
    public const string PAGE = 'fixture_reply_page';

    public const string SUBSCRIPTION_AGENT_TYPE = McpDeliveryFixtureNoteAgent::AGENT_TYPE;

    public const array SIGNALS = [SignalTypeConstants::AGENT_SIGNAL => [HilosSignalConstants::HILOS_SITE_MCP_REPLY]];
}

final class McpRoutingOperationPage extends AbstractPage
{
    public const string PAGE = 'fixture_operation_page';

    public const string SUBSCRIPTION_AGENT_TYPE = McpDeliveryFixtureNoteAgent::AGENT_TYPE;

    public const array SIGNALS = [SignalTypeConstants::AGENT_SIGNAL => [HilosSignalConstants::HILOS_MCP_OPERATION]];
}

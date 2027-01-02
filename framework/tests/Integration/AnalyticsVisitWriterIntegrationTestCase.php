<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Agent\Config\AgentPlacement;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Agent\Config\AgentScope;
use Hilos\Core\Analytics\AnalyticsVisitAdmission;
use Hilos\Core\Analytics\AnalyticsVisitAuthority;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStart;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\AnalyticsVisitsAgent;
use Hilos\Core\Analytics\AnalyticsVisitsAgentDaemon;
use Hilos\Core\Analytics\DTO\AnalyticsVisitsRestoreCheckedSignalData;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceOperations;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\TruthSource\RtTruthSourceRegistry;

require_once __DIR__ . '/AnalyticsWsConnectionReaderIntegrationTest.php';

/** Real commits and a second connection for observations inside a single publication step. */
abstract class AnalyticsVisitWriterIntegrationTestCase extends AnalyticsSchemaIntegrationTestCase
{
    protected const int PEER = 2;
    protected const string WRITER = 'test-visit-writer';
    protected const string MASTER = '1234567890abcdef';
    protected const string NEXT_MASTER = 'abcdef1234567890';
    protected const string JOURNAL_NODE = 'west';

    /** @var ?RtContext Runtime the test had before a case asked for a node register */
    private static ?RtContext $rtBeforeRegister = null;

    /** @var bool Whether a case installed its own register */
    private static bool $hasOwnRegister = false;

    private ?HilosDbContext $previousDb;
    private ?ClusterContext $previousCluster;
    private ?BrowserContext $previousBrowser;
    private ?string $previousAgent;
    private string|false $previousEnabled;

    /** @var class-string<Hilos> Facade bound before mounting the visit collections */
    private string $previousApp;

    /** Mount the shipped collections and give the test agent their declared grants. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDb = Hilos::$db;
        $this->previousCluster = Hilos::$cluster;
        $this->previousBrowser = Hilos::$browser;
        $this->previousApp = Hilos::appClass();
        $this->previousEnabled = getenv(EnvConstants::CLUSTER_ENABLED->name);
        $this->previousAgent = ExecutionContext::currentAgentId();

        putenv('CLUSTER_ENABLED=true');
        Hilos::$cluster = new ClusterContext();
        AnalyticsVisitHandoverHilos::initBrowser();
        Hilos::$db = new class extends HilosDbContext {};
        Hilos::$db->configure();
        foreach (AnalyticsVisitsAgent::OWNS_DB as $collection => $operations) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), self::WRITER, new TruthSourceOperations(...$operations));
        }
        ExecutionContext::setCurrentAgentId(self::WRITER);

        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(self::PEER, $primary->host, $primary->user, $primary->password,
            $primary->database, $primary->port, $primary->charset, $primary->socket);
        Database::connect(self::PEER);
    }

    /** Restore the process even if a competing statement failed. */
    protected function tearDown(): void
    {
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        if (self::$hasOwnRegister) {
            Hilos::$rt = self::$rtBeforeRegister;
            self::$rtBeforeRegister = null;
            self::$hasOwnRegister = false;
        }
        ExecutionContext::setCurrentAgentId($this->previousAgent);
        TruthSourceRegistry::unregisterAgent(self::WRITER);
        Hilos::$db = $this->previousDb;
        Hilos::$cluster = $this->previousCluster;
        putenv($this->previousEnabled === false ? 'CLUSTER_ENABLED' : 'CLUSTER_ENABLED=' . $this->previousEnabled);
        $this->previousApp::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    /**
     * @param AnalyticsVisitStart $start Dispatch whose request receives a timely confirmation
     * @param bool $freshPlace Whether the confirmation covers a new Place
     * @return AnalyticsVisitAuthority Right after the installation commits
     */
    protected static function install(AnalyticsVisitStart $start, bool $freshPlace = false): AnalyticsVisitAuthority
    {
        $claim = $start->prepareClaim();
        return AnalyticsVisitAuthority::acquire($start, new VisitAdmissionFixture($claim->claimId, $freshPlace));
    }

    /**
     * @param int $sequence Launch order in one test master
     * @return AnalyticsVisitAuthority Installed writer on this placement
     */
    protected static function writer(int $sequence = 1): AnalyticsVisitAuthority
    {
        return self::install(new AnalyticsVisitStart(new PlacementId('west', 1, 1), $sequence, self::MASTER));
    }

    /**
     * Stores the proof of the one required node, as the analytics writer would, and starts a pass over it.
     *
     * @param AnalyticsVisitAuthority $owner Installed writer
     * @param ?int $coveredThroughTs Moment the journal of the node is proven through, null for a node that has proven nothing
     * @param int $ruleVersion Definition the pass implements
     * @return AnalyticsVisitPublisher Pass whose snapshot saw that proof
     */
    protected static function startCovered(
        AnalyticsVisitAuthority $owner, ?int $coveredThroughTs, int $ruleVersion = AnalyticsVisitPublisher::RULE_VERSION,
    ): AnalyticsVisitPublisher {
        self::proveJournal($coveredThroughTs);
        return AnalyticsVisitPublisher::start($owner, $ruleVersion);
    }

    /**
     * Keeps the node in the register until the test ends: a pass asks the register again at its switch.
     *
     * @param string $node Node to require from here on, with whatever proof the database holds for it
     */
    protected static function requireNode(string $node = self::JOURNAL_NODE): void
    {
        if (!Hilos::$rt instanceof WsConnectionReaderTestRtContext) {
            self::$rtBeforeRegister = Hilos::$rt;
            self::$hasOwnRegister = true;
            Hilos::$rt = new WsConnectionReaderTestRtContext();
            Hilos::$rt->configure();
            Hilos::$rt->mountFeatureRuntime([]);
        }
        if ((Hilos::$rt->hilosClusterNodes[$node] ?? null) === null) {
            RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
            try {
                ExecutionContext::run(new ExecutionFrame(), static fn () => Hilos::$rt->hilosClusterNodes->actions->publish(
                    $node, 'Node ' . $node, NodeRole::Master->value, [], null, true, 1.0,
                ));
            } finally {
                RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
            }
        }
    }

    /**
     * Requires the node and stores what its journal is proven through.
     *
     * @param ?int $coveredThroughTs Moment to store as proven, null for a row without a proof
     * @param string $node Required node of the journal
     */
    protected static function proveJournal(?int $coveredThroughTs, string $node = self::JOURNAL_NODE): void
    {
        self::requireNode($node);
        Database::sql(
            'INSERT INTO `hilos_analytics_journal_progress` (`node_id`, `watch_key`, `covered_through_ts`, `confirmed_ts`, `quiet`)
             VALUES (?, ?, ?, ?, 0)
             ON DUPLICATE KEY UPDATE `covered_through_ts` = VALUES(`covered_through_ts`), `confirmed_ts` = VALUES(`confirmed_ts`)',
            [$node, 'test-exchange', $coveredThroughTs, $coveredThroughTs],
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
    }

    /**
     * @param AnalyticsVisitPublisher $pass Calculation to drive until it stops
     * @param bool $publish Whether a switch is expected
     */
    protected static function complete(AnalyticsVisitPublisher $pass, bool $publish = true): void
    {
        $switches = 0;
        do {
            $step = $pass->step();
            self::assertFalse(Database::hasOpenTransactions());
            if ($step === AnalyticsVisitStep::Published) {
                ++$switches;
            }
        } while ($step === AnalyticsVisitStep::More || $step === AnalyticsVisitStep::Published);
        self::assertSame(AnalyticsVisitStep::Finished, $step);
        self::assertSame((int)$publish, $switches);
    }

    /**
     * @param Closure(): void $exercise Scenario starting with the registered tab on a reachable node
     * @param string $key Accept key of the live tab
     */
    protected static function withLiveTab(Closure $exercise, string $key = 'tab'): void
    {
        $previous = Hilos::$rt;
        RtTruthSourceRegistry::register(WsConnectionReaderTestRtContext::connections, TruthSourceKeys::all(), self::WRITER);
        RtTruthSourceRegistry::registerDaemon(HilosClusterNode::RT_COLLECTION);
        try {
            Hilos::$rt = new WsConnectionReaderTestRtContext();
            Hilos::$rt->configure();
            Hilos::$rt->mountFeatureRuntime([]);
            ExecutionContext::run(new ExecutionFrame(), static fn () => Hilos::$rt->hilosClusterNodes->actions->publish(
                'west', 'West', NodeRole::Master->value, [], null, true, 1.0,
            ));
            Hilos::$rt->connectionsRegistry()->actions->register($key, null);
            $exercise();
        } finally {
            Hilos::$rt = $previous;
            RtTruthSourceRegistry::unregisterDaemon(HilosClusterNode::RT_COLLECTION);
            RtTruthSourceRegistry::unregisterAgent(self::WRITER);
        }
    }
}

/** Local result of the worker's confirmation exchange. */
final readonly class VisitAdmissionFixture implements AnalyticsVisitAdmission
{
    /**
     * @param string $claimId Request answered by the master
     * @param bool $freshPlace Whether the request required a new Place
     * @param ?AnalyticsVisitsRestoreCheckedSignalData $restoreCheck Backup response held for this request
     */
    public function __construct(
        public string $claimId,
        public bool $freshPlace = false,
        public ?AnalyticsVisitsRestoreCheckedSignalData $restoreCheck = null,
    ) {
    }
}

abstract class AnalyticsVisitHandoverHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::ANALYTICS];

    public const array AGENTS = [
        AnalyticsVisitsAgent::AGENT_TYPE => [
            AgentRegistryKey::WORKER => AnalyticsVisitsAgent::class,
            AgentRegistryKey::DAEMON => AnalyticsVisitsAgentDaemon::class,
            AgentRegistryKey::SCOPE => AgentScope::CLUSTER,
            AgentRegistryKey::PLACEMENT => AgentPlacement::POLICY,
        ],
    ];
}

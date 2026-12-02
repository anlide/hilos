<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Closure;
use Hilos\Auth\Library\AbstractSessionsLibraryAgent;
use Hilos\Auth\Method\DTO\AuthMethodsSignalData;
use Hilos\Auth\OAuth\OAuthProviderTestCommands;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandChannelWindows;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Agent\ProtectedModeOperatorTrait;
use Hilos\Core\Agent\ProtectedModeTestDriverTrait;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Page\PageAccessGate;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\DbSyncDeletedSignalData;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Core\Table\Exception\TableActionException;
use Hilos\Core\TruthSource\TruthSourceOperation;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\DTO\IntegrationsPeerConnectionsSnapshotSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Environment\Exception\EnvException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyPresence;
use Hilos\Integrations\ServiceKey\ClusterServiceKeyViewer;
use LogicException;
use Hilos\Notification\HilosNotifier;
use Hilos\Notification\Library\AbstractNotificationsLibraryAgent;
use Hilos\Pages\Communications\CommunicationsChannelSummaryAudience;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsPage;
use Hilos\Pages\Integrations\AbstractHilosIntegrationsSecretsPage;
use Hilos\Pages\Maintenance\AbstractHilosMaintenancePage;
use Hilos\Pages\Users\AccountStandingAudience;
use Hilos\ProtectedMode\DTO\ManualMaintenanceDisableSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenanceEnableSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenancePassSignalData;
use Hilos\ProtectedMode\DTO\ManualMaintenancePassDoneSignalData;
use Hilos\ProtectedMode\ManualMaintenanceOutcome;
use Hilos\ProtectedMode\ProtectedModeCommandConstants;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use Hilos\Users\AccountErasureProgressResolver;
use Hilos\Users\AccountMergeProgressResolver;
use Hilos\Users\AccountMergeProgressChangeSubscriber;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\WiringRefusal;
use Random\RandomException;
use Throwable;
use WeakMap;

/**
 * AbstractHilosIndexAgent - Abstract agent for Hilos dashboard, settings, i18n, and non-logs admin pages.
 *
 * Projects must extend this class to provide a concrete agent for Hilos index-scoped pages.
 * Logs overview uses {@see AbstractHilosLogsAgent} separately.
 *
 * It was also the periodic owner of the channel delivery journal until HIL-771. The prune
 * deletes rows from that journal, so it belongs to whoever owns it, and since HIL-771 that is
 * {@see AbstractNotificationsLibraryAgent} - which took the schedule, the idempotence and the
 * skip-when-unconfigured whole.
 */
abstract class AbstractHilosIndexAgent extends AbstractHilosAgent
{
    use ProtectedModeOperatorTrait;
    use ProtectedModeTestDriverTrait {
        onProtectedModeReady as private onProtectedModeTestReady;
        onProtectedModeRefused as private onProtectedModeTestRefused;
    }

    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    /** DB facts the user card's erasure progress and its audience read. */
    public const array READS_DB = [
        ...parent::READS_DB,
        HilosDbContext::accountOperations,
        HilosDbContext::accountOperationAssignments,
        HilosDbContext::accountOperationResults,
    ];

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::MAINTENANCE_AGENT_ENABLE => ManualMaintenanceEnableSignalData::class,
        HilosSignalConstants::MAINTENANCE_AGENT_DISABLE => ManualMaintenanceDisableSignalData::class,
        HilosSignalConstants::MAINTENANCE_AGENT_PASS => ManualMaintenancePassSignalData::class,
        HilosSignalConstants::INTEGRATIONS_ENV_PORTION => IntegrationsEnvPortionSignalData::class,
    ];

    /**
     * The OAuth provider rows, which the provider page this agent serves writes (HIL-286), and
     * the verifier circle.
     *
     * The page's actions run in this agent, and the rows are what an administrator entered on
     * that page and nowhere else, so their writer is this agent and no library stands between:
     * there is no other process that brings a provider row into being or edits one. Every
     * other process reads them process-wide ({@see HilosDbContext::processWideReadCollections()}).
     *
     * The circle is written by the actions of the pages this agent serves too - a person is named
     * and taken out in the maintenance section (HIL-1120, HIL-1121) - and it is claimed here
     * rather than by each project because its table is in every installation that can freeze (HIL-1118):
     * a project that builds a runtime context is refused by its own unit test without the
     * migration, so there is nothing left to ask it before the claim is legal.
     *
     * @var array<string, list<TruthSourceOperation>>
     */
    public const array OWNS_DB = [
        HilosDbContext::oauthProviders => TruthSourceOperation::BY_KIND,
        HilosDbContext::verifierCircle => TruthSourceOperation::BY_KIND,
    ];

    /**
     * The commands this agent answers, and the reason each of them is the index agent's.
     *
     * The test-only emit is NOT among them any more (HIL-771). It landed here because there
     * was no notification-owned agent to put it on - {@see HilosNotifier} was a worker seam
     * any process called - and {@see AbstractNotificationsLibraryAgent} is now that agent, so
     * the command sits beside the tables it writes.
     *
     * The protected-mode names (HIL-344, HIL-481, HIL-616, HIL-704) ride the same inheritance for the
     * same reason - chat, tasks and polls get a freeze they can drive by extending this
     * class alone. The inspector is not among them: it is answered by the master, because a
     * freeze stops every agent but the initiator. The operator commands are not either: they
     * belong to the agent that runs real operations, and a command routes to exactly one agent
     * type. The fourth name is the test path's mint: it is answered by the operator trait this
     * class also carries, because a driven window otherwise has no way to produce the code its
     * maintenance screen now asks for - and the operator's own three names stay where they are.
     * The fifth (HIL-704) is that trait's other half, the test path's close: the window has two
     * exits, and without it nothing ever drove the one that freezes the node again instead of
     * opening it to everyone.
     *
     * The channel echo (HIL-729) rides it for the plainest reason of the lot: it proves the
     * command round-trip and nothing else, so the answer is the same wherever it is asked, and
     * an installation with no project agent of its own would otherwise have no way to ask.
     *
     * The admin grant pair is NOT here any more (HIL-729): what it writes ends in a person's
     * open tabs being told, and only the sessions library knows which sockets those are, so
     * {@see AbstractSessionsLibraryAgent} answers it now.
     *
     * The production manual maintenance family (HIL-1357: enable, disable, pass) lives here
     * because the initiator of the manual maintenance window is this agent (HIL-1356).
     */
    public const array AGENT_COMMANDS = [
        CliCommands::COMMAND_TEST_ECHO,
        CliCommands::OAUTH_PROVIDER_TEST_SNAPSHOT,
        CliCommands::OAUTH_PROVIDER_TEST_RESTORE,
        CliCommands::PROTECTED_MODE_TEST_ENTER,
        CliCommands::PROTECTED_MODE_TEST_LEAVE,
        CliCommands::PROTECTED_MODE_TEST_OPEN,
        CliCommands::PROTECTED_MODE_TEST_PASS,
        CliCommands::PROTECTED_MODE_TEST_CLOSE,
        CliCommands::MAINTENANCE_ENABLE,
        CliCommands::MAINTENANCE_DISABLE,
        CliCommands::MAINTENANCE_PASS,
    ];

    private const string MANUAL_ENABLE = 'enable';
    private const string MANUAL_DISABLE = 'disable';
    private const string MANUAL_PASS = 'pass';
    private const float INTEGRATIONS_WATCH_KEEPALIVE_SECONDS = 30.0;
    private const float INTEGRATIONS_FIRST_SNAPSHOT_RETRY_SECONDS = 1.0;

    /**
     * Keeps stopped or refused admissions and marks sockets confirmed gone on their worker mirrors.
     * The evidence dies with the mirror or with the worker on exit.
     *
     * @var ?WeakMap<PageSubscription, ClusterServiceKeyViewer|false> False marks a confirmed missing socket
     */
    private static ?WeakMap $integrationsMirrorEvidence = null;

    /** @var array<string, ClusterServiceKeyViewer> Successful Integrations answers by accept key */
    private array $integrationsViewers = [];

    private bool $integrationsWatchDue = false;
    /** Framework-first: the applied IPC count read when this instance computes its watch. */
    private int $integrationsReleaseSequence = 0;
    private int $lastIntegrationsWatchCount = 0;
    private float $lastIntegrationsWatchAt = 0.0;

    /** @var ?Closure(ManualMaintenanceOutcome):void Reply held until the requested state is observed */
    private ?Closure $manualMaintenanceReply = null;

    /** @var ?string One of the manual action constants while a reply is pending */
    private ?string $manualMaintenanceAction = null;

    /** @var float Time at which the pending manual request was queued */
    private float $manualMaintenanceSince = 0.0;

    /** @var string Hash whose arrival confirms a pending pass */
    private string $manualMaintenancePassHash = '';

    /** @var ?string Clear pass held only while its hash is pending */
    private ?string $manualMaintenancePass = null;

    /**
     * Routes Maintenance requests and accepts Integrations environment portions.
     *
     * @param AgentSignalData $data Envelope with the topology-hydrated ask
     * @param string $sender Sending agent identity
     * @param string $name Routed signal name
     * @throws AgentUnknownSignalException When the parent refuses an unknown signal
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws HilosException When the parent handler fails
     * @throws InvalidArgumentException When the answer cannot be named or queued
     * @throws InvalidFormatException When a code outcome lacks its code or correlation
     * @throws LogicException When the parent rejects a runtime row
     * @throws RandomException When the parent cannot draw from the random source
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::MAINTENANCE_AGENT_ENABLE:
                $enable = $data->data;
                if (!$enable instanceof ManualMaintenanceEnableSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ManualMaintenanceEnableSignalData::class, $enable);
                }

                $this->handleManualMaintenanceEnable($enable);

                break;

            case HilosSignalConstants::MAINTENANCE_AGENT_DISABLE:
                $disable = $data->data;
                if (!$disable instanceof ManualMaintenanceDisableSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ManualMaintenanceDisableSignalData::class, $disable);
                }

                $this->handleManualMaintenanceDisable($disable);

                break;

            case HilosSignalConstants::MAINTENANCE_AGENT_PASS:
                $pass = $data->data;
                if (!$pass instanceof ManualMaintenancePassSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, ManualMaintenancePassSignalData::class, $pass);
                }

                $this->handleManualMaintenancePass($pass);

                break;

            case HilosSignalConstants::INTEGRATIONS_ENV_PORTION:
                $portion = $data->data;
                if (!$portion instanceof IntegrationsEnvPortionSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, IntegrationsEnvPortionSignalData::class, $portion);
                }

                if ($this->integrationsViewers !== [] && $this->lastIntegrationsWatchCount > 0) {
                    $before = ClusterServiceKeyPresence::picture();
                    $after = ClusterServiceKeyPresence::applyPortion($portion);
                    $this->publishIntegrationsPresence($before, $after, $portion->snapshot);
                }

                break;

            default:
                parent::onSignalAgent($data, $sender, $name);
        }
    }

    /**
     * Starts a direct verification window for manual maintenance.
     *
     * A browser caller supplies its accept key and session hash. A CLI caller supplies
     * the empty accept key and null session hash, naming no initiating browser.
     *
     * @param string $acceptKey Browser connection's accept key, or empty for CLI
     * @param ?string $sessionHash Browser session token hash, or null for CLI
     * @param Closure(ManualMaintenanceOutcome):void $reply One result after confirmation or refusal
     */
    protected function enableManualMaintenance(string $acceptKey, ?string $sessionHash, Closure $reply): void
    {
        if ($this->protectedModeRequestInFlight()) {
            $reply(ManualMaintenanceOutcome::refused('another protected-mode request is still in flight'));

            return;
        }

        if (($acceptKey === '') !== ($sessionHash === null) || $sessionHash === '') {
            $reply(ManualMaintenanceOutcome::refused('a browser entry needs both its accept key and session hash'));

            return;
        }

        $freeze = $this->manualMaintenanceRow();
        if ($freeze === null) {
            $reply(ManualMaintenanceOutcome::refused('protected mode is not mounted on this node'));

            return;
        }

        if ($freeze->phase !== StateProtectedModeRuntime::PHASE_INACTIVE) {
            $reason = $freeze->operation === StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE
                ? 'manual maintenance is already active'
                : "protected mode is already active for '{$freeze->operation}'";
            $reply(ManualMaintenanceOutcome::refused($reason));

            return;
        }

        $this->armManualMaintenance(self::MANUAL_ENABLE, $reply);

        try {
            $this->requestProtectedModeEnable(
                StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE,
                $acceptKey,
                $sessionHash,
                StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW,
            );
        } catch (Throwable $e) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::refused('enable request failed: ' . $e->getMessage()));
        }
    }

    /**
     * Opens a manual maintenance window to all visitors after its runtime row becomes inactive.
     *
     * @param Closure(ManualMaintenanceOutcome):void $reply One result after confirmation or refusal
     */
    protected function disableManualMaintenance(Closure $reply): void
    {
        if (!$this->admitManualMaintenanceRequest($reply)) {
            return;
        }

        $this->armManualMaintenance(self::MANUAL_DISABLE, $reply);

        try {
            $this->requestProtectedModeDisable();
        } catch (Throwable $e) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::refused('disable request failed: ' . $e->getMessage()));
        }
    }

    /**
     * Mints one manual maintenance pass; the clear value leaves only after its hash lands.
     *
     * @param Closure(ManualMaintenanceOutcome):void $reply One result after confirmation or refusal
     */
    protected function mintManualMaintenancePass(Closure $reply): void
    {
        if (!$this->admitManualMaintenanceRequest($reply)) {
            return;
        }

        try {
            $pass = $this->createProtectedModePass();
        } catch (RandomException $e) {
            $reply(ManualMaintenanceOutcome::refused('the secure random source refused: ' . $e->getMessage()));

            return;
        }

        $this->armManualMaintenance(self::MANUAL_PASS, $reply);
        $this->manualMaintenancePass = $pass;
        $this->manualMaintenancePassHash = $this->hashProtectedModePass($pass);

        try {
            $this->requestProtectedModePass($this->manualMaintenancePassHash);
        } catch (Throwable $e) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::refused('pass request failed: ' . $e->getMessage()));
        }
    }

    /**
     * Finishes protected-mode work, follows account standing and publishes changed channel summaries.
     *
     * @throws HilosException Whatever the concrete agent's tick raises
     * @throws LogicException When a project runtime item factory rejects a row
     */
    public function onTick(): void
    {
        parent::onTick();

        $this->tickProtectedModeTestDriver();
        $this->tickProtectedModeOperator();
        $this->tickManualMaintenance();
        AbstractHilosMaintenancePage::onAgentTick($this);
        AccountStandingAudience::onAgentTick($this);
        CommunicationsChannelSummaryAudience::onAgentTick($this);
        $this->watchIntegrationsIfDue(microtime(true));
    }

    /**
     * The Index reads the membership roster to suspend leases after grace.
     * The pages get their environment picture from the collector.
     *
     * @return list<string> Lease sources to declare for this agent at start
     * @throws EnvException When the cluster mode flag is invalid
     */
    public static function integrationsRtReads(): array
    {
        $pages = Hilos::appClass()::PAGES;
        if ((!isset($pages[HilosPageConstants::HILOS_INTEGRATIONS]) && !isset($pages[HilosPageConstants::HILOS_INTEGRATIONS_SECRETS]))
            || Hilos::$cluster?->isEnabled() !== true) {
            return [];
        }

        return [HilosClusterNode::RT_COLLECTION];
    }

    /**
     * Reconciles only the mirrors already served when the receiving master observed the list.
     * Admission evidence left by a stopped Index is settled on the same worker.
     *
     * @param ?self $index Index currently hosted by this worker
     * @param IntegrationsPeerConnectionsSnapshotSignalData $snapshot Complete list from the socket node
     * @throws InvalidArgumentException When a last viewer's release cannot be named
     */
    public static function settleIntegrationsConnections(?self $index, IntegrationsPeerConnectionsSnapshotSignalData $snapshot): void
    {
        $router = Hilos::$sr;
        if ($router === null || ($index === null && self::$integrationsMirrorEvidence === null)) {
            return;
        }

        $present = array_fill_keys($snapshot->acceptKeys, true);
        $removedActive = false;
        foreach ($router->acceptKeysServedBy(self::AGENT_TYPE, null) as $acceptKey) {
            if (ClusterAcceptKey::nodeOf($acceptKey) !== $snapshot->nodeId) {
                continue;
            }
            $subscription = $router->pageSubscription($acceptKey);
            if ($subscription === null) {
                continue;
            }
            $active = $index?->integrationsViewers[$acceptKey] ?? null;
            $viewer = $active ?? self::$integrationsMirrorEvidence[$subscription] ?? null;
            if (!$viewer instanceof ClusterServiceKeyViewer || $viewer->mirror?->get() !== $subscription
                || $viewer->admittedAt > $snapshot->receivedAt
                || ($viewer->lastConfirmedAt !== null && $viewer->lastConfirmedAt > $snapshot->receivedAt)) {
                continue;
            }

            if (isset($present[$acceptKey])) {
                $viewer->lastConfirmedAt = $snapshot->receivedAt;
                $viewer->suspended = false;
                if (!$viewer->refused) {
                    $viewer->presenceOwed = true;
                }
                if ($index !== null && $active !== null) {
                    $index->integrationsWatchDue = true;
                }
            } else {
                self::$integrationsMirrorEvidence ??= new WeakMap();
                self::$integrationsMirrorEvidence[$subscription] = false;
                if ($index !== null && $active !== null) {
                    unset($index->integrationsViewers[$acceptKey]);
                    $removedActive = $removedActive || !$viewer->suspended;
                }
            }
        }

        if ($index !== null && $removedActive && $index->countActiveIntegrationsViewers() === 0) {
            $index->releaseIntegrationsWatch();
        }
    }

    /**
     * @param string $acceptKey Connection about to receive a whole subscribe answer
     * @return ?ClusterServiceKeyViewer Answer evidence before dispatch
     */
    public function integrationsViewer(string $acceptKey): ?ClusterServiceKeyViewer
    {
        return $this->integrationsViewers[$acceptKey] ?? null;
    }

    /** @param PageSubscription $subscription Mirror whose registration ended */
    public static function forgetIntegrationsMirror(PageSubscription $subscription): void
    {
        unset(self::$integrationsMirrorEvidence[$subscription]);
    }

    /**
     * Follows the mirror written by subscribe, accepted update or access reassessment.
     *
     * @param string $acceptKey Connection whose subscription was written
     * @param ?PageSubscription $previous Mirror before dispatch
     * @param ?ClusterServiceKeyViewer $previousAnswer Evidence a whole subscribe must replace
     * @param bool $newSubscribe Whether the worker booked a new registration
     * @throws InvalidArgumentException When a last viewer's release cannot be named
     */
    public function bindIntegrationsViewerMirror(
        string $acceptKey, ?PageSubscription $previous, ?ClusterServiceKeyViewer $previousAnswer = null, bool $newSubscribe = false,
    ): void {
        $viewer = $this->integrationsViewers[$acceptKey] ?? null;
        $current = Hilos::$sr?->pageSubscription($acceptKey);
        if ($current === null || $current === $previous) {
            return;
        }
        if ($previous !== null && !$newSubscribe && $current->page === $previous->page
            && $current->agentType === $previous->agentType && $current->agentIndex === $previous->agentIndex) {
            $evidence = self::$integrationsMirrorEvidence[$previous] ?? null;
            if ($evidence !== null) {
                self::forgetIntegrationsMirror($previous);
                self::$integrationsMirrorEvidence[$current] = $evidence;
                if ($evidence instanceof ClusterServiceKeyViewer) {
                    $evidence->bindMirror($current);
                }
            }
        }
        if ($viewer === null) {
            return;
        }
        if ($viewer === $previousAnswer || $current->page !== $viewer->page
            || $current->agentType !== $this->getType() || $current->agentIndex !== $this->getIndex()
            || !self::keepsIntegrationsViewer($viewer, $previous)) {
            $this->unwatchIntegrationsPage($acceptKey, $viewer->page);

            return;
        }
        $viewer->bindMirror($current);
    }

    /**
     * @param string $acceptKey Connection that received an Integrations page
     * @param string $page Page that was served
     * @param bool $newSubscribe Whether the answer admits a new registration
     * @throws EnvException When the cluster mode flag is invalid
     */
    public function watchIntegrationsPage(string $acceptKey, string $page, bool $newSubscribe = false): void
    {
        if (Hilos::$cluster?->isEnabled() !== true) {
            return;
        }

        $current = Hilos::$sr?->pageSubscription($acceptKey);
        $evidence = $current === null ? null : self::$integrationsMirrorEvidence[$current] ?? null;
        if (!$newSubscribe && $evidence === false) {
            return;
        }
        $viewer = $newSubscribe ? null : ($this->integrationsViewers[$acceptKey] ?? $evidence);
        if (!$viewer instanceof ClusterServiceKeyViewer || $viewer->page !== $page || !self::keepsIntegrationsViewer($viewer, $current)) {
            $viewer = new ClusterServiceKeyViewer($page, microtime(true));
        }
        if ($current?->page === $page && $current->agentType === $this->getType() && $current->agentIndex === $this->getIndex()) {
            self::forgetIntegrationsMirror($current);
            $viewer->bindMirror($current);
        }
        $viewer->refused = false;
        $this->integrationsViewers[$acceptKey] = $viewer;
    }

    /**
     * Preserves socket evidence across a page refusal, until the same registration can answer again.
     *
     * @param string $acceptKey Connection refused by a page guard
     * @param string $page Page whose live work will be released
     */
    public function retainRefusedIntegrationsMirror(string $acceptKey, string $page): void
    {
        $viewer = $this->integrationsViewers[$acceptKey] ?? null;
        $subscription = Hilos::$sr?->pageSubscription($acceptKey);
        if ($viewer?->page === $page && $subscription !== null && $viewer->mirror?->get() === $subscription) {
            $viewer->refused = true;
            self::$integrationsMirrorEvidence ??= new WeakMap();
            self::$integrationsMirrorEvidence[$subscription] = $viewer;
        }
    }

    /**
     * @param string $acceptKey Connection leaving or refused the page
     * @param string $page Page whose answer is being released
     * @throws InvalidArgumentException When the release signal cannot be named
     */
    public function unwatchIntegrationsPage(string $acceptKey, string $page): void
    {
        $viewer = $this->integrationsViewers[$acceptKey] ?? null;
        if ($viewer?->page !== $page) {
            return;
        }

        unset($this->integrationsViewers[$acceptKey]);
        if (!$viewer->suspended && $this->countActiveIntegrationsViewers() === 0) {
            $this->releaseIntegrationsWatch();
        }
    }

    /** @param int $sequence Last continuously applied exact release on this worker's IPC */
    public function noteIntegrationsReleaseApplied(int $sequence): void
    {
        $this->integrationsReleaseSequence = $sequence;
        $this->integrationsWatchDue = true;
    }

    /**
     * @param float $now Local lease clock in seconds
     * @throws InvalidArgumentException When the watch signal cannot be named
     * @throws HilosException When the membership roster or failover grace cannot be read
     */
    protected function watchIntegrationsIfDue(float $now): void
    {
        $this->suspendDepartedIntegrationsViewers($now);
        $count = $this->countActiveIntegrationsViewers();
        if ($count === 0) {
            if ($this->lastIntegrationsWatchCount > 0) {
                $this->releaseIntegrationsWatch();
            }

            return;
        }

        $interval = ClusterServiceKeyPresence::picture()->hasFullSnapshot
            ? self::INTEGRATIONS_WATCH_KEEPALIVE_SECONDS
            : self::INTEGRATIONS_FIRST_SNAPSHOT_RETRY_SECONDS;
        if ($this->integrationsWatchDue || $count !== $this->lastIntegrationsWatchCount
            || $now - $this->lastIntegrationsWatchAt >= $interval) {
            Hilos::$sr->queueSignalEnvelope(new SignalDTO(
                $this->getAgentSignalSource(),
                new SignalType(SignalTypeConstants::AGENT_SIGNAL),
                new SignalName(HilosSignalConstants::INTEGRATIONS_ENV_WATCH),
                new AgentSignalData(new DaemonPictureWatchSignalData($count)),
                [...Hilos::$ac?->captureSignalMeta() ?? [], SignalDTO::integrationsReleaseSeq => $this->integrationsReleaseSequence],
            ));
            $this->integrationsWatchDue = false;
            $this->lastIntegrationsWatchCount = $count;
            $this->lastIntegrationsWatchAt = $now;
        }
    }

    /**
     * Marks the Maintenance picture stale when the protected-mode singleton syncs to this worker.
     *
     * @param RtSyncUpdatedSignalData $data Updated runtime collection
     * @param string $source Framework signal source (unused)
     * @param string $name Framework signal name (unused)
     */
    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        if ($data->collectionKey === StateProtectedModeRuntime::RT_ITEM) {
            AbstractHilosMaintenancePage::markStale();
        }
    }

    /**
     * Routes the ready relay to the one pending enable request.
     */
    public function onProtectedModeReady(): void
    {
        if ($this->manualMaintenanceAction === self::MANUAL_ENABLE) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::succeeded(StateProtectedModeRuntime::PHASE_VERIFYING));

            return;
        }

        $this->onProtectedModeTestReady();
    }

    /**
     * Routes a core refusal to the one pending enable request.
     *
     * @param string $reason Reason from the protected-mode daemon
     */
    public function onProtectedModeRefused(string $reason): void
    {
        if ($this->manualMaintenanceAction === self::MANUAL_ENABLE) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::refused($reason));

            return;
        }

        $this->onProtectedModeTestRefused($reason);
    }

    /**
     * Lets go of a closed connection's place among the people surfaces it had open (HIL-945).
     *
     * @param WebSocketCloseSignalDTO $data Closed connection
     * @param string $source Signal origin
     * @param string $name Connection-close signal name
     * @throws HilosException When the parent close handler fails
     */
    public function onSignalConnectionClose(WebSocketCloseSignalDTO $data, string $source, string $name): void
    {
        parent::onSignalConnectionClose($data, $source, $name);
        AccountStandingAudience::removeSubscriber($data->acceptKey);
        AbstractHilosMaintenancePage::removeSubscriber($data->acceptKey);
        $viewer = $this->integrationsViewers[$data->acceptKey] ?? null;
        if ($viewer !== null) {
            $this->unwatchIntegrationsPage($data->acceptKey, $viewer->page);
        }
    }

    /**
     * Drops old progress and restores the interest of still-served Integrations tabs.
     *
     * @throws HilosException When parent initialization fails
     * @throws LogicException When parent initialization rejects an unsupported agent id
     * @throws RandomException When parent initialization cannot draw secure entropy
     */
    public function onStart(): void
    {
        AccountErasureProgressResolver::forgetAll();
        AccountMergeProgressResolver::forgetAll();
        parent::onStart();
        $this->restoreIntegrationsViewers();
    }

    /**
     * Forgets progress, the people surfaces, Maintenance picture and deferred channel summary notification.
     *
     * @throws HilosException When parent cleanup fails
     */
    public function onStop(): void
    {
        AccountErasureProgressResolver::forgetAll();
        AccountMergeProgressResolver::forgetAll();
        $this->clearManualMaintenance();
        if ($this->integrationsViewers !== []) {
            $this->retainIntegrationsViewers();
            if ($this->countActiveIntegrationsViewers() > 0 || $this->lastIntegrationsWatchCount > 0) {
                $this->releaseIntegrationsWatch();
            }
            $this->integrationsViewers = [];
        }
        parent::onStop();
        AccountStandingAudience::reset();
        AbstractHilosMaintenancePage::reset();
        CommunicationsChannelSummaryAudience::reset();
    }

    /**
     * Invalidates progress even when the lazy ORM declined to retain a remote creation.
     * Other collections leave this memory alone.
     *
     * @param DbSyncCreatedSignalData $data Accepted DB creation
     * @param string $source Signal origin
     * @param string $name DB creation signal name
     * @throws HilosException When the parent DB creation handler fails
     */
    public function onSignalDbSyncCreated(DbSyncCreatedSignalData $data, string $source, string $name): void
    {
        $this->forgetErasureProgressFor($data->collectionKey);
        if (AccountMergeProgressChangeSubscriber::affectsProgress($data->collectionKey, TableMutationType::Create, $data->row)) {
            AccountMergeProgressResolver::forgetAll();
        }
        parent::onSignalDbSyncCreated($data, $source, $name);
    }

    /**
     * Invalidates progress for accepted updates of its sources; ignores other collections.
     *
     * @param DbSyncUpdatedSignalData $data Accepted DB update
     * @param string $source Signal origin
     * @param string $name DB update signal name
     * @throws HilosException When the parent DB update handler fails
     */
    public function onSignalDbSyncUpdated(DbSyncUpdatedSignalData $data, string $source, string $name): void
    {
        $this->forgetErasureProgressFor($data->collectionKey);
        if (AccountMergeProgressChangeSubscriber::affectsProgress($data->collectionKey, TableMutationType::Update, $data->row)) {
            AccountMergeProgressResolver::forgetAll();
        }
        parent::onSignalDbSyncUpdated($data, $source, $name);
    }

    /**
     * Invalidates progress for accepted deletions of its sources; ignores other collections.
     *
     * @param DbSyncDeletedSignalData $data Accepted DB deletion
     * @param string $source Signal origin
     * @param string $name DB deletion signal name
     * @throws HilosException When the parent DB deletion handler fails
     */
    public function onSignalDbSyncDeleted(DbSyncDeletedSignalData $data, string $source, string $name): void
    {
        $this->forgetErasureProgressFor($data->collectionKey);
        if (AccountMergeProgressChangeSubscriber::affectsProgress($data->collectionKey, TableMutationType::Delete)) {
            AccountMergeProgressResolver::forgetAll();
        }
        parent::onSignalDbSyncDeleted($data, $source, $name);
    }

    /**
     * Routes the command-channel commands declared in {@see AGENT_COMMANDS}.
     *
     * Every path answers exactly once: a CLI parked on the command socket learns the outcome
     * instead of timing out.
     *
     * @param CommandRequestDTO $data Command request payload
     * @param string $source Signal source (unused)
     * @param string $name Signal name (unused; the routing is on $data->command)
     * @throws InvalidArgumentException When the command reply carries an empty correlation id
     * @throws InvalidFormatException When the shared operator reply cannot build a browser outcome frame
     */
    public function onSignalCommand(CommandRequestDTO $data, string $source, string $name): void
    {
        if (in_array($data->command, [CliCommands::OAUTH_PROVIDER_TEST_SNAPSHOT, CliCommands::OAUTH_PROVIDER_TEST_RESTORE], true)) {
            $this->replyToCommand(OAuthProviderTestCommands::handle(
                $data,
                fn(AuthMethodsSignalData $methods) => $this->sendToAllConnected(HilosSignalConstants::HILOS_AUTH_METHODS, $methods),
            ));

            return;
        }

        if (
            ($this->isProtectedModeTestCommand($data->command) || $this->isProtectedModeOperatorCommand($data->command))
            && $this->protectedModeRequestInFlight()
        ) {
            $this->replyToCommand(CommandReplyDTO::error(
                $data->correlationId,
                'another protected-mode request is still in flight',
            ));

            return;
        }

        if ($this->isProtectedModeTestCommand($data->command)) {
            $this->handleProtectedModeTestCommand($data);

            return;
        }

        if ($this->isProtectedModeOperatorCommand($data->command)) {
            $this->handleProtectedModeOperatorCommand($data);

            return;
        }

        if ($data->command === CliCommands::MAINTENANCE_ENABLE) {
            $this->enableManualMaintenance('', null, $this->manualMaintenanceCommandReplyCallback($data->correlationId));

            return;
        }

        if ($data->command === CliCommands::MAINTENANCE_DISABLE) {
            $this->disableManualMaintenance($this->manualMaintenanceCommandReplyCallback($data->correlationId));

            return;
        }

        if ($data->command === CliCommands::MAINTENANCE_PASS) {
            $this->mintManualMaintenancePass($this->manualMaintenanceCommandReplyCallback($data->correlationId));

            return;
        }

        // The echo has no handler of its own on purpose: what it proves is that a request reached
        // an agent and a reply came back, so anything between the two would be the probe testing
        // itself instead of the channel.
        if ($data->command === CliCommands::COMMAND_TEST_ECHO) {
            $this->replyToCommand(CommandReplyDTO::ok($data->correlationId, $data->payload));

            return;
        }

        $this->replyToCommand(CommandReplyDTO::error($data->correlationId, "Unknown command: {$data->command}"));
    }

    /** @param string $collectionKey Accepted DB fact's source */
    private function forgetErasureProgressFor(string $collectionKey): void
    {
        switch ($collectionKey) {
            case HilosDbContext::accountOperations:
            case HilosDbContext::accountOperationAssignments:
            case HilosDbContext::accountOperationResults:
            case HilosDbContext::accountDeletions:
                AccountErasureProgressResolver::forgetAll();
                break;
        }
    }

    /**
     * @param ClusterServiceKeyPresence $before Picture before the collector frame
     * @param ClusterServiceKeyPresence $after Picture after the collector frame
     * @param bool $snapshot Whether the frame contains the whole picture
     */
    private function publishIntegrationsPresence(ClusterServiceKeyPresence $before, ClusterServiceKeyPresence $after, bool $snapshot): void
    {
        foreach ([AbstractHilosIntegrationsPage::class, AbstractHilosIntegrationsSecretsPage::class] as $page) {
            $ordinary = [];
            foreach ($this->integrationsViewers as $acceptKey => $viewer) {
                if ($viewer->page !== $page::PAGE || $viewer->suspended
                    || !self::keepsIntegrationsViewer($viewer, Hilos::$sr?->pageSubscription($acceptKey))) {
                    continue;
                }
                $reconcile = $viewer->presenceOwed;
                if ($reconcile && (!$snapshot || $this->integrationsWatchDue)) {
                    continue;
                }
                if (!$reconcile && ($viewer->lastConfirmedAt === null || !$snapshot || $before == $after)) {
                    $ordinary[] = $acceptKey;
                    continue;
                }
                // A current complete reply can follow an older full frame. Keep it owed when a
                // whole answer or a publication guard takes precedence this turn.
                $viewer->presenceOwed = true;
                $page::publishPresence($before, $after, [$acceptKey], static function () use ($viewer): void {
                    $viewer->presenceOwed = false;
                }, reconcile: $reconcile);
            }
            $page::publishPresence($before, $after, $ordinary);
        }
    }

    /**
     * @param ClusterServiceKeyViewer $viewer Evidence created after the page was answered
     * @param ?PageSubscription $subscription Current mirror of the socket
     * @return bool Whether its bound mirror is still current, or is yet to be booked
     */
    private static function keepsIntegrationsViewer(ClusterServiceKeyViewer $viewer, ?PageSubscription $subscription): bool
    {
        return $viewer->mirror === null || ($subscription !== null && $viewer->mirror->get() === $subscription);
    }

    /** Saves only successful answers that still have their serving mirror in this worker. */
    private function retainIntegrationsViewers(): void
    {
        foreach ($this->integrationsViewers as $acceptKey => $viewer) {
            $subscription = Hilos::$sr?->pageSubscription($acceptKey);
            if ($subscription !== null && $viewer->mirror?->get() === $subscription) {
                self::$integrationsMirrorEvidence ??= new WeakMap();
                self::$integrationsMirrorEvidence[$subscription] = $viewer;
            }
        }
    }

    /** Consumes the admission evidence of mirrors retained for this serving address. */
    private function restoreIntegrationsViewers(): void
    {
        $router = Hilos::$sr;
        $retained = self::$integrationsMirrorEvidence;
        if ($router === null || $retained === null || count($retained) === 0) {
            return;
        }

        foreach ($router->acceptKeysServedBy($this->getType(), $this->getIndex()) as $acceptKey) {
            $subscription = $router->pageSubscription($acceptKey);
            $viewer = $subscription === null ? null : $retained[$subscription] ?? null;
            if ($viewer instanceof ClusterServiceKeyViewer && !$viewer->refused) {
                $this->integrationsViewers[$acceptKey] = $viewer;
                unset($retained[$subscription]);
            }
        }
    }

    /**
     * Suspends the lease after grace while keeping the admission of the exact mirror.
     * Only a fact about the socket can reactivate or finally retire that admission.
     *
     * @param float $now Local lease clock in seconds
     * @throws HilosException When the membership roster or failover grace cannot be read
     */
    private function suspendDepartedIntegrationsViewers(float $now): void
    {
        if ($this->integrationsViewers === []) {
            return;
        }

        $rosterReady = Hilos::$rt !== null && SourceInterestRegistry::isReady(SourceChange::KIND_RT, HilosClusterNode::RT_COLLECTION);
        $graceSeconds = null;
        foreach ($this->integrationsViewers as $acceptKey => $viewer) {
            if (!self::keepsIntegrationsViewer($viewer, Hilos::$sr?->pageSubscription($acceptKey))) {
                unset($this->integrationsViewers[$acceptKey]);
                continue;
            }
            if (!$rosterReady || $viewer->suspended) {
                continue;
            }
            $node = Hilos::$rt->hilosClusterNodes[ClusterAcceptKey::nodeOf($acceptKey)];
            if ($node?->online !== false || $node->lastSeen < $viewer->admittedAt
                || ($viewer->lastConfirmedAt !== null && $node->lastSeen <= $viewer->lastConfirmedAt)) {
                continue;
            }
            $graceSeconds ??= Hilos::$env[EnvConstants::CLUSTER_FAILOVER_GRACE_MS]->int() / TimeConstants::MS_PER_SECOND;
            if ($now - $node->lastSeen >= $graceSeconds) {
                $viewer->suspended = true;
            }
        }
    }

    /** @return int Viewers that still count in the collector lease */
    private function countActiveIntegrationsViewers(): int
    {
        return count(array_filter($this->integrationsViewers, static fn (ClusterServiceKeyViewer $viewer): bool => !$viewer->suspended));
    }

    /** @throws InvalidArgumentException When the release signal cannot be named */
    private function releaseIntegrationsWatch(): void
    {
        ClusterServiceKeyPresence::forget();
        $this->integrationsWatchDue = false;
        $this->lastIntegrationsWatchCount = 0;
        $this->lastIntegrationsWatchAt = 0.0;
        $this->sendToAgent(HilosSignalConstants::INTEGRATIONS_ENV_WATCH, new DaemonPictureWatchSignalData(0));
    }

    /**
     * Uses the existing wait and reports every outcome as a frame, including late confirmation uncertainty.
     *
     * @param ManualMaintenanceEnableSignalData $ask Browser identity and deferred reply address
     * @throws InvalidArgumentException When an immediate refusal cannot be sent
     */
    private function handleManualMaintenanceEnable(ManualMaintenanceEnableSignalData $ask): void
    {
        $this->enableManualMaintenance($ask->acceptKey, $ask->sessionHash, function (ManualMaintenanceOutcome $outcome) use ($ask): void {
            $refusal = match ($outcome->status) {
                ManualMaintenanceOutcome::SUCCEEDED => null,
                ManualMaintenanceOutcome::REFUSED => ActionRefusal::said($outcome->reason),
                ManualMaintenanceOutcome::UNCONFIRMED => ActionRefusal::said(
                    'The result of turning on maintenance is unconfirmed. Check the state in Maintenance before trying again.'
                    . ' ' . $outcome->reason,
                ),
            };

            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
        });
    }

    /**
     * Rechecks the acting browser before using the existing exit and its wait for inactive.
     * Null runtime state means this process cannot admit an exit request.
     *
     * @param ManualMaintenanceDisableSignalData $ask Server-resolved browser identity and reply address
     * @throws InvalidArgumentException When an immediate refusal cannot be sent
     */
    private function handleManualMaintenanceDisable(ManualMaintenanceDisableSignalData $ask): void
    {
        try {
            PageAccessGate::assertAction(AbstractHilosMaintenancePage::class, $ask->acceptKey, HilosSignalConstants::MAINTENANCE_DISABLE);

            if (Hilos::$rt?->hilosProtectedModeRuntime === null) {
                throw new TableActionException('Protected-mode state is unavailable');
            }

            if (Hilos::$rt->hilosProtectedModeRuntime->locksOut($ask->acceptKey, $ask->sessionHash)) {
                throw new TableActionException('This browser session is not admitted to maintenance');
            }
        } catch (WiringRefusal $e) {
            // The waiting gatekeeper needs the wiring failure as an answer, never as an admission verdict.
            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, ActionRefusal::fromThrowable($e)));

            return;
        } catch (Throwable $e) {
            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, ActionRefusal::fromThrowable($e)));

            return;
        }

        $this->disableManualMaintenance(function (ManualMaintenanceOutcome $outcome) use ($ask): void {
            $refusal = match ($outcome->status) {
                ManualMaintenanceOutcome::SUCCEEDED => null,
                ManualMaintenanceOutcome::REFUSED => ActionRefusal::said($outcome->reason),
                ManualMaintenanceOutcome::UNCONFIRMED => ActionRefusal::said(
                    'The result of turning off maintenance is unconfirmed. Check the state in Maintenance before trying again.'
                    . ' ' . $outcome->reason,
                ),
            };

            $this->sendToAgent($ask->replySignal, HandoverAnswerSignalData::to($ask, $refusal));
        });
    }

    /**
     * Rechecks the current browser identity before minting through the existing owner wait.
     * Null runtime state means this process cannot admit a code request.
     *
     * @param ManualMaintenancePassSignalData $ask Server-resolved identity and tracked reply address
     * @throws InvalidArgumentException When an immediate outcome cannot be sent
     * @throws InvalidFormatException When an outcome lacks its code or correlation
     */
    private function handleManualMaintenancePass(ManualMaintenancePassSignalData $ask): void
    {
        try {
            PageAccessGate::assertAction(AbstractHilosMaintenancePage::class, $ask->acceptKey, HilosSignalConstants::MAINTENANCE_PASS);
            $sessionToken = Hilos::$rt?->sessionConnectionsSource()?->get($ask->acceptKey)?->sessionToken;
            if (
                $sessionToken === null || $sessionToken === ''
                || !hash_equals($ask->sessionHash, StateProtectedModeRuntime::hashSessionToken($sessionToken))
            ) {
                throw new TableActionException('The browser session changed before the code could be issued');
            }

            if (Hilos::$rt?->hilosProtectedModeRuntime === null) {
                throw new TableActionException('Protected-mode state is unavailable');
            }

            if (Hilos::$rt->hilosProtectedModeRuntime->locksOut($ask->acceptKey, $ask->sessionHash)) {
                throw new TableActionException('This browser session is not admitted to maintenance');
            }
        } catch (WiringRefusal $e) {
            // The waiting gatekeeper receives the wiring failure as an answer, never an admission verdict.
            $this->sendToAgent($ask->replySignal, new ManualMaintenancePassDoneSignalData(
                HandoverAnswerSignalData::to($ask, ActionRefusal::fromThrowable($e)), null,
            ));

            return;
        } catch (Throwable $e) {
            $this->sendToAgent($ask->replySignal, new ManualMaintenancePassDoneSignalData(
                HandoverAnswerSignalData::to($ask, ActionRefusal::fromThrowable($e)), null,
            ));

            return;
        }

        $this->mintManualMaintenancePass(function (ManualMaintenanceOutcome $outcome) use ($ask): void {
            $refusal = match ($outcome->status) {
                ManualMaintenanceOutcome::SUCCEEDED => null,
                ManualMaintenanceOutcome::REFUSED => ActionRefusal::said($outcome->reason),
                ManualMaintenanceOutcome::UNCONFIRMED => ActionRefusal::said(
                    'The result of issuing a code is unconfirmed. A code may have been issued, but it cannot be recovered.'
                    . ' Issue a new code if needed; turn maintenance off and on to invalidate all issued codes.'
                    . ' ' . $outcome->reason,
                ),
            };

            $this->sendToAgent($ask->replySignal, new ManualMaintenancePassDoneSignalData(
                HandoverAnswerSignalData::to($ask, $refusal),
                $outcome->status === ManualMaintenanceOutcome::SUCCEEDED ? $outcome->pass : null,
            ));
        });
    }

    /**
     * Translates a manual maintenance outcome into a single command reply.
     *
     * @param string $correlationId Command correlation identifier
     * @return Closure(ManualMaintenanceOutcome):void Callback translating the manual maintenance outcome
     */
    private function manualMaintenanceCommandReplyCallback(string $correlationId): Closure
    {
        return function (ManualMaintenanceOutcome $outcome) use ($correlationId): void {
            if ($outcome->status === ManualMaintenanceOutcome::SUCCEEDED) {
                $payload = [
                    ProtectedModeCommandConstants::FIELD_PHASE => (string)$outcome->phase,
                ];
                if ($outcome->pass !== null) {
                    $payload[ProtectedModeCommandConstants::FIELD_PASS] = $outcome->pass;
                }
                $this->replyToCommand(CommandReplyDTO::ok($correlationId, $payload));

                return;
            }

            $reason = (string)$outcome->reason;
            if ($outcome->status === ManualMaintenanceOutcome::UNCONFIRMED && $outcome->phase !== null) {
                $reason .= " (phase: {$outcome->phase})";
            }

            $this->replyToCommand(CommandReplyDTO::error($correlationId, $reason));
        };
    }

    /**
     * Admits a manual disable or pass only for this index agent's direct window.
     *
     * @param Closure(ManualMaintenanceOutcome):void $reply Refusal receiver
     * @return bool Whether the request may be sent to the protected-mode core
     */
    private function admitManualMaintenanceRequest(Closure $reply): bool
    {
        if ($this->protectedModeRequestInFlight()) {
            $reply(ManualMaintenanceOutcome::refused('another protected-mode request is still in flight'));

            return false;
        }

        $freeze = $this->manualMaintenanceRow();
        if ($freeze === null) {
            $reply(ManualMaintenanceOutcome::refused('protected mode is not mounted on this node'));

            return false;
        }

        if ($freeze->phase !== StateProtectedModeRuntime::PHASE_VERIFYING) {
            $reply(ManualMaintenanceOutcome::refused("the mode is '{$freeze->phase}', not verifying"));

            return false;
        }

        if (
            $freeze->operation !== StateProtectedModeRuntime::OPERATION_MANUAL_MAINTENANCE
            || $freeze->entryMode !== StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW
        ) {
            $reply(ManualMaintenanceOutcome::refused('the current window is not manual maintenance'));

            return false;
        }

        $index = $this->getIndex();
        if (
            $freeze->initiatorAgentType !== $this->getType()
            || $freeze->initiatorAgentIndex !== ($index === null ? null : (int)$index)
        ) {
            $reply(ManualMaintenanceOutcome::refused('manual maintenance was initiated by another agent'));

            return false;
        }

        return true;
    }

    /**
     * @return bool Whether any protected-mode path on this agent has an unresolved request
     */
    private function protectedModeRequestInFlight(): bool
    {
        return $this->manualMaintenanceReply !== null
            || $this->protectedModeTestCorrelationId !== null
            || $this->protectedModeOperatorCorrelationId !== null;
    }

    /**
     * @param string $action Manual request kind
     * @param Closure(ManualMaintenanceOutcome):void $reply Result receiver
     */
    private function armManualMaintenance(string $action, Closure $reply): void
    {
        $this->manualMaintenanceReply = $reply;
        $this->manualMaintenanceAction = $action;
        $this->manualMaintenanceSince = microtime(true);
    }

    /**
     * Completes a pending manual request after dropping its callback and clear pass.
     *
     * @param ManualMaintenanceOutcome $outcome Result delivered exactly once
     */
    private function finishManualMaintenance(ManualMaintenanceOutcome $outcome): void
    {
        $reply = $this->manualMaintenanceReply;
        $this->clearManualMaintenance();
        $reply?->__invoke($outcome);
    }

    /**
     * Clears the request and its only in-process clear pass copy.
     */
    private function clearManualMaintenance(): void
    {
        $this->manualMaintenanceReply = null;
        $this->manualMaintenanceAction = null;
        $this->manualMaintenanceSince = 0.0;
        $this->manualMaintenancePassHash = '';
        $this->manualMaintenancePass = null;
    }

    /**
     * Watches only the local runtime row and the clock while a manual request is pending.
     */
    private function tickManualMaintenance(): void
    {
        if ($this->manualMaintenanceReply === null) {
            return;
        }

        $freeze = $this->manualMaintenanceRow();
        $phase = $freeze?->phase;

        if (
            $this->manualMaintenanceAction === self::MANUAL_DISABLE
            && $freeze !== null
            && $phase === StateProtectedModeRuntime::PHASE_INACTIVE
        ) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::succeeded($phase));

            return;
        }

        if (
            $this->manualMaintenanceAction === self::MANUAL_PASS
            && $freeze !== null
            && in_array($this->manualMaintenancePassHash, $freeze->passHashes, true)
        ) {
            $this->finishManualMaintenance(ManualMaintenanceOutcome::succeeded($phase, $this->manualMaintenancePass));

            return;
        }

        if ((microtime(true) - $this->manualMaintenanceSince) < CommandChannelWindows::AGENT_WAIT_SECONDS) {
            return;
        }

        $waited = CommandChannelWindows::AGENT_WAIT_SECONDS;
        $reason = $this->manualMaintenanceAction === self::MANUAL_PASS
            ? "protected mode did not record the pass within {$waited}s; if it lands late, close and reopen the window to void it"
            : "protected mode did not complete {$this->manualMaintenanceAction} within {$waited}s";
        $this->finishManualMaintenance(ManualMaintenanceOutcome::unconfirmed($reason, $phase));
    }

    /**
     * @return ?ProtectedModeRuntime This worker's protected-mode row, or null when unmounted
     */
    private function manualMaintenanceRow(): ?ProtectedModeRuntime
    {
        return Hilos::$rt?->hilosProtectedModeRuntime;
    }
}

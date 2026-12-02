<?php

declare(strict_types=1);

namespace Hilos\Core\Agent\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\DaemonSection\ClusterDaemonNodeSlot;
use Hilos\DaemonSection\ClusterDaemonNodeView;
use Hilos\DaemonSection\ClusterDaemonPicture;
use Hilos\DaemonSection\DTO\DaemonClusterPicturePortionSignalData;
use Hilos\DaemonSection\DTO\DaemonNodePictureSignalData;
use Hilos\DaemonSection\DTO\DaemonPictureWatchSignalData;
use Hilos\DaemonSection\DTO\IntegrationsEnvPortionSignalData;
use Hilos\DaemonSection\IntegrationsEnvNodePresence;
use Hilos\DaemonSection\NodeDaemonPicture;
use Hilos\DaemonSection\NodeEnvironmentFingerprint;
use Hilos\Hilos;
use Hilos\Runtime\Exception\Actions\RtActionsStateCollectionNullException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotFoundException;
use Hilos\Runtime\Exception\Rt\RtCollectionNotReadableException;
use Hilos\Runtime\State\Item\HilosClusterNode;
use Hilos\Utils\Helpers\RandomHelper;
use Random\RandomException;

/** Cluster owner of the last whole Daemon frame from each node. */
final class DaemonCollectorAgent extends AbstractHilosAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_DAEMON_COLLECTOR;

    public const array AGENT_SIGNALS = [
        HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT => DaemonNodePictureSignalData::class,
        HilosSignalConstants::DAEMON_PICTURE_WATCH => DaemonPictureWatchSignalData::class,
        HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH => DaemonPictureWatchSignalData::class,
        HilosSignalConstants::INTEGRATIONS_ENV_WATCH => DaemonPictureWatchSignalData::class,
    ];

    /** @var list<string> Cluster membership used only at delivery time */
    public const array READS_RT = [HilosClusterNode::RT_COLLECTION];

    private const float FANOUT_WINDOW_SECONDS = 0.5;
    private const float WATCH_LEASE_SECONDS = 90.0;
    private const int LABEL_SALT_BYTES = 32;
    private const string WATCH_RENEWED_AT = 'renewedAt';
    private const string WATCH_SENT_REVISION = 'sentRevision';
    private const string WATCH_REPLY_SIGNAL = 'replySignal';
    private const array WATCH_REPLIES = [
        HilosSignalConstants::DAEMON_PICTURE_WATCH => HilosSignalConstants::DAEMON_CLUSTER_PICTURE_PORTION,
        HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH => HilosSignalConstants::STATUS_DAEMON_PICTURE_PORTION,
        HilosSignalConstants::INTEGRATIONS_ENV_WATCH => HilosSignalConstants::INTEGRATIONS_ENV_PORTION,
    ];

    private ClusterDaemonPicture $picture;
    private string $labelSalt;

    /** @var array<string, array{renewedAt: float, sentRevision: int, replySignal: string}> Sender-key consumer leases */
    private array $watchers = [];

    /** @var array<string, int> Node id to last report or roster-change revision */
    private array $nodeRevisions = [];

    /** @var array<string, true> Retained reports invalidated for presence by a disconnect */
    private array $stalePresence = [];

    /** @var array<string, array{online: bool, name: ?string}> Last roster projection observed by this collector */
    private array $lastRoster = [];

    private int $revision = 0;
    private float $lastFanoutAt = 0.0;
    private float $lastProjectionAt = 0.0;

    /**
     * Starts with no reports and a fresh salt for this collector lifetime.
     *
     * @throws RandomException When the secure random source refuses a salt
     */
    public function onStart(): void
    {
        $this->labelSalt = RandomHelper::secureBytes(self::LABEL_SALT_BYTES);
        $this->picture = ClusterDaemonPicture::empty();
    }

    /**
     * Replaces one slot whole, independent of its timestamp and of any old contents.
     *
     * @param NodeDaemonPicture $picture Node's latest complete report
     */
    public function applyNodePicture(NodeDaemonPicture $picture): void
    {
        $environment = $picture->environment;
        if ($environment !== null) {
            $fingerprints = array_map(
                fn (NodeEnvironmentFingerprint $fingerprint): NodeEnvironmentFingerprint => $fingerprint->withDigest(
                    $fingerprint->digest === null ? null : substr(
                        hash_hmac('sha256', $fingerprint->digest, $this->labelSalt),
                        0,
                        NodeEnvironmentFingerprint::DIGEST_HEX_LENGTH,
                    ),
                ),
                $environment->fingerprints,
            );
            $picture = $picture->withEnvironment($environment->withFingerprints($fingerprints));
        }
        $slot = new ClusterDaemonNodeSlot($picture->nodeId, $picture, time());
        $this->picture = $this->picture->withNode(new ClusterDaemonNodeView($picture->nodeId, false, $slot));
        $this->nodeRevisions[$picture->nodeId] = ++$this->revision;
        unset($this->stalePresence[$picture->nodeId]);
    }

    /**
     * @param AgentSignalData $data Parsed frame
     * @param string $sender Full sender address
     * @param string $name Signal name
     * @throws AgentUnknownSignalException When the signal is not this collector's
     * @throws InvalidAgentSignalPayloadException When the payload is not the one its name promises
     * @throws InvalidArgumentException When the answer cannot be routed
     * @throws RtCollectionNotFoundException When the cluster register is not mounted
     * @throws RtCollectionNotReadableException When this agent lacks reader interest
     * @throws RtActionsStateCollectionNullException When the register has no backing state
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::DAEMON_NODE_PICTURE_REPORT:
                $report = $data->data;
                if (!$report instanceof DaemonNodePictureSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DaemonNodePictureSignalData::class, $report);
                }

                $this->applyNodePicture($report->picture);

                return;

            case HilosSignalConstants::DAEMON_PICTURE_WATCH:
            case HilosSignalConstants::STATUS_DAEMON_PICTURE_WATCH:
            case HilosSignalConstants::INTEGRATIONS_ENV_WATCH:
                $watch = $data->data;
                if (!$watch instanceof DaemonPictureWatchSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, DaemonPictureWatchSignalData::class, $watch);
                }

                $this->applyWatch($sender, $watch->viewers, microtime(true), self::WATCH_REPLIES[$name]);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Invalidates retained presence on a disconnect, even between projections or when no lease is live.
     *
     * @param RtSyncUpdatedSignalData $data Runtime update
     * @param string $source Framework signal source (unused)
     * @param string $name Framework signal name (unused)
     */
    public function onSignalRtSyncUpdated(RtSyncUpdatedSignalData $data, string $source, string $name): void
    {
        if ($data->collectionKey === HilosClusterNode::RT_COLLECTION
            && ($data->row[HilosClusterNode::online] ?? null) === false
            && $this->picture->node($data->stateId) !== null) {
            $this->stalePresence[$data->stateId] = true;
            $this->nodeRevisions[$data->stateId] = ++$this->revision;
        }
    }

    /**
     * Merges roster members and retained reports; a missing member with a report is offline.
     *
     * @return list<ClusterDaemonNodeView> Whole node views sorted by id
     * @throws RtCollectionNotFoundException When the cluster register is not mounted
     * @throws RtCollectionNotReadableException When this agent lacks reader interest
     * @throws RtActionsStateCollectionNullException When the register has no backing state
     */
    public function nodeViews(): array
    {
        $views = [];
        foreach ($this->picture->nodes() as $node) {
            $views[$node->nodeId] = new ClusterDaemonNodeView($node->nodeId, false, $node->slot);
        }
        if (Hilos::$rt !== null) {
            foreach (Hilos::$rt->hilosClusterNodes as $row) {
                $slot = $views[$row->nodeId]->slot ?? null;
                $views[$row->nodeId] = new ClusterDaemonNodeView($row->nodeId, $row->online, $slot, $row->name);
            }
        }
        ksort($views);

        return array_values($views);
    }

    /** @return ClusterDaemonPicture Reports held by the collector before roster projection */
    public function clusterPicture(): ClusterDaemonPicture
    {
        return $this->picture;
    }

    /**
     * Sends changed whole nodes after the coalescing window, while leases remain live.
     *
     * @param float $now Wall clock of this tick
     * @throws InvalidArgumentException When a portion cannot be routed
     * @throws RtCollectionNotFoundException When the cluster register is not mounted
     * @throws RtCollectionNotReadableException When this agent lacks reader interest
     * @throws RtActionsStateCollectionNullException When the register has no backing state
     */
    public function fanOutIfDue(float $now): void
    {
        foreach ($this->watchers as $sender => $watcher) {
            if ($now - $watcher[self::WATCH_RENEWED_AT] >= self::WATCH_LEASE_SECONDS) {
                unset($this->watchers[$sender]);
            }
        }
        if ($this->watchers === []) {
            return;
        }
        if ($now - $this->lastFanoutAt < self::FANOUT_WINDOW_SECONDS
            || $now - $this->lastProjectionAt < self::FANOUT_WINDOW_SECONDS) {
            return;
        }

        $views = $this->nodeViews();
        $this->lastProjectionAt = $now;
        $this->noteOnlineChanges($views);
        foreach ($this->watchers as $sender => $watcher) {
            $changed = array_values(array_filter(
                $views,
                fn (ClusterDaemonNodeView $view): bool => ($this->nodeRevisions[$view->nodeId] ?? 0) > $watcher[self::WATCH_SENT_REVISION],
            ));
            if ($changed !== []) {
                $this->sendPortion($sender, $changed, false, $now);
            }
        }
    }

    /**
     * @throws InvalidArgumentException When a portion cannot be routed
     * @throws RtCollectionNotFoundException When the cluster register is not mounted
     * @throws RtCollectionNotReadableException When this agent lacks reader interest
     * @throws RtActionsStateCollectionNullException When the register has no backing state
     */
    public function onTick(): void
    {
        $this->fanOutIfDue(microtime(true));
    }

    /**
     * A positive claim renews its 90-second lease and receives a whole snapshot every time.
     *
     * @param string $sender Full consumer address
     * @param int $viewers Positive interest, or zero to release
     * @param float $now Local lease clock in seconds
     * @param string $replySignal Response selected from the fixed request pair
     * @throws InvalidArgumentException When a snapshot cannot be routed
     * @throws RtCollectionNotFoundException When the cluster register is not mounted
     * @throws RtCollectionNotReadableException When this agent lacks reader interest
     * @throws RtActionsStateCollectionNullException When the register has no backing state
     */
    private function applyWatch(string $sender, int $viewers, float $now, string $replySignal): void
    {
        if ($viewers === 0) {
            unset($this->watchers[$sender]);

            return;
        }

        $views = $this->nodeViews();
        $this->noteOnlineChanges($views);
        $this->watchers[$sender] = [
            self::WATCH_RENEWED_AT => $now,
            self::WATCH_SENT_REVISION => $this->revision,
            self::WATCH_REPLY_SIGNAL => $replySignal,
        ];
        $this->sendPortion($sender, $views, true, $now);
    }

    /**
     * @param list<ClusterDaemonNodeView> $views Current roster projection
     */
    private function noteOnlineChanges(array $views): void
    {
        $present = [];
        foreach ($views as $view) {
            $present[$view->nodeId] = true;
            if (!$view->online && $view->slot !== null
                && ($view->name !== null || ($this->lastRoster[$view->nodeId][DaemonClusterPicturePortionSignalData::online] ?? false))) {
                $this->stalePresence[$view->nodeId] = true;
            }
            $roster = [
                DaemonClusterPicturePortionSignalData::online => $view->online,
                DaemonClusterPicturePortionSignalData::name => $view->name,
            ];
            if (!array_key_exists($view->nodeId, $this->lastRoster) || $this->lastRoster[$view->nodeId] !== $roster) {
                $this->nodeRevisions[$view->nodeId] = ++$this->revision;
                $this->lastRoster[$view->nodeId] = $roster;
            }
        }
        $this->lastRoster = array_intersect_key($this->lastRoster, $present);
    }

    /**
     * @param list<ClusterDaemonNodeView> $nodes Whole views to send
     * @throws InvalidArgumentException When the frame cannot be routed
     */
    private function sendPortion(string $sender, array $nodes, bool $snapshot, float $now): void
    {
        $replySignal = $this->watchers[$sender][self::WATCH_REPLY_SIGNAL];
        $this->sendToAgent(
            $replySignal,
            $replySignal === HilosSignalConstants::INTEGRATIONS_ENV_PORTION
                ? new IntegrationsEnvPortionSignalData($snapshot, array_map(
                    fn (ClusterDaemonNodeView $node): IntegrationsEnvNodePresence => new IntegrationsEnvNodePresence(
                        $node->nodeId,
                        $node->online && !isset($this->stalePresence[$node->nodeId])
                            ? $node->slot?->picture->environment?->nonEmptyStringKeys
                            : null,
                    ),
                    $nodes,
                ))
                : new DaemonClusterPicturePortionSignalData($snapshot, $nodes),
        );
        $this->watchers[$sender][self::WATCH_SENT_REVISION] = $this->revision;
        $this->lastFanoutAt = $now;
    }
}

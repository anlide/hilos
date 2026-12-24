<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPicture;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Connections\ClusterClientLocation;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\AgentConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Hilos;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Transport\SocketTransportInterface;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\WorkerDTO;
use Hilos\Tests\Unit\Cluster\Placement\SnapshotTestLeadership;
use Hilos\Tests\Unit\PerInstanceIdentityTestAgent;
use Hilos\Tests\Unit\PerInstanceIdentityTestWorker;
use Hilos\Tests\Unit\PerInstancePublicIdentityPage;
use Hilos\Tests\Unit\PerInstanceRosterIdentityBrowser;
use Hilos\Tests\Unit\RosterConnection;
use Hilos\Tests\Unit\RosterRtContext;
use Closure;
use ReflectionProperty;
use Socket;

trait WebSocketRelayHandoffTrait
{
    /**
     * @param ?string $replacement Subsequent browser intent
     * @param bool $placementInFlight Whether the placement changes while the probe is handled
     * @param ?string $authorityEnds Transport stage where the original authority ends
     */
    private function exerciseRelayedHandoff(?string $replacement, bool $placementInFlight, ?string $authorityEnds): void
    {
        $previousRt = Hilos::$rt;
        $previousCluster = Hilos::$cluster;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        $previousApp = Hilos::appClass();
        $app->setValue(null, DeliveryFlowRelayHilos::class);
        $closeAtRelay = in_array($authorityEnds, ['exact before number', 'general before number', 'numbered', 'resume numbered'], true);
        $closeAtServing = $authorityEnds === 'close before relay arrival';
        $gap = in_array($authorityEnds, ['gap', 'plain gap'], true);
        $key = $closeAtRelay || $closeAtServing || $authorityEnds === 'gap'
            ? ClusterAcceptKey::compose('socket', str_repeat('r', ClusterAcceptKey::RANDOM_LENGTH)) : null;
        [$client, $socket] = $this->connect($key);
        $page = PerInstancePublicIdentityPage::PAGE;
        $type = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
        $acceptKey = $client->acceptKey;
        Hilos::$browser = new PerInstanceRosterIdentityBrowser();
        $socketRouter = Hilos::$sr;
        [$outbound, $socketLink, $replies] = $this->connectPeer('socket', 'serving');
        [, $socketRelayLink, $relayReplies] = $this->connectPeer('socket', 'relay', $outbound);
        [$inbound, $servingLink, $probes] = $this->connectPeer('serving', 'socket');
        [$relayInbound, $relayInboundLink, $relayInboundReader] = $this->connectPeer('serving', 'relay', $inbound);
        $historical = in_array($authorityEnds, ['historical expiry', 'historical reassess', 'historical completed'], true);
        $workerLink = null;
        $workerReader = null;
        $replacementLink = null;
        $replacementReader = null;
        try {
            $socketRt = $this->handoffRuntime($acceptKey);
            $workerRt = $this->handoffRuntime($acceptKey);
            Hilos::$rt = $socketRt;
            $this->master->registerServer($outbound);
            $socketCluster = new ClusterContext();
            Hilos::$cluster = $socketCluster;
            $socketCluster->registerClientSignalSink($this->master);
            $socketLeadership = new SnapshotTestLeadership('socket', 1);
            $socketCluster->registerLeadership($socketLeadership);
            $socketPlacement = new ClusterPlacement(
                'socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class),
            );
            $socketCluster->registerPlacement($socketPlacement);
            $socketCluster->registerWorkerPlacement($socketPlacement);
            $this->announceHandoffPlacement($socketPlacement, $type, 'relay', 1);
            $this->installPeerSession($outbound, $socketRelayLink, 'relay', remoteStart: 'relay-start');
            $this->installPeerSession($outbound, $socketLink, 'serving', remoteStart: $inbound->localStart());

            $this->subscribe($client, $page);
            $fact = $this->applyHandoffIdentity($this->master, $acceptKey);
            $this->master->drain();
            [$handoff] = $this->takePeerFrames($socketRelayLink, $relayReplies, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $handoff);
            self::assertSame(SignalTypeConstants::PAGE_ACCESS_REASSESS, $handoff->signal->signalType->getType());
            if ($replacement === 'disconnect') {
                $client->close();
            } elseif ($replacement !== null) {
                $client->acceptJson(json_encode(['type' => 'page_unsubscribe', 'page' => $page], JSON_THROW_ON_ERROR));
                $this->master->drain();
                if ($replacement === 'reopen') {
                    $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
                    $this->master->drain();
                }
                $orders = new ReflectionProperty(PeerServer::class, 'connectionsOrders')->getValue($outbound)->picture([])->orders;
                self::assertCount(1, $orders);
                self::assertSame('relay', $orders[0]->to);
                self::assertSame($handoff->signal->data->deliveryId, $orders[0]->pageRelease->deliveryId);
                if ($replacement === 'reopen') {
                    $this->takePeerFrames($socketRelayLink, $relayReplies, 1);
                }
            }

            if ($closeAtRelay) {
                [$neighbor] = $this->connect();
                $neighbor->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $next = Hilos::$sr->getNextQueuedSignal();
                self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $next?->data);
                $client->close();
                $this->relayHandoffAttempt($handoff->signal, $authorityEnds, $next);
                return;
            }
            $local = $authorityEnds === 'local' || $authorityEnds === 'local leave';
            $relay = $this->relayHandoffAttempt($handoff->signal, socketStart: $outbound->localStart(), local: $local);
            self::assertSame('socket', $relay->signal->meta[PageHandoffIdentity::META_SOCKET_NODE]);
            self::assertSame($outbound->localStart(), $relay->signal->meta[PageHandoffIdentity::META_SOCKET_START]);
            if ($local) {
                $this->exerciseLocalPageRelay($relay, $outbound, $socketRelayLink, $client, $socket, $authorityEnds === 'local leave');
                return;
            }
            if ($closeAtServing) {
                $client->close();
            }
            $serving = new DeliveryFlowMaster();
            $servingRouter = Hilos::$sr;
            $agents = $serving->getAgentManagerDaemon();
            $workerServer = new DeliveryFlowWorkerServer($agents);
            $serving->registerServer($workerServer);
            $serving->registerServer($inbound);
            $agent = new PerInstanceIdentityTestAgent('7');
            $worker = new PerInstanceIdentityTestWorker(2, $agent);
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $workerRt;
            Hilos::$cluster = new ClusterContext();
            $servingLeadership = new SnapshotTestLeadership('socket', 1);
            Hilos::$cluster->registerLeadership($servingLeadership);
            $servingPlacement = $this->mountHandoffPlacement('serving', $type, '7', new PlacementId('socket', 1, 2));
            Hilos::$cluster->registerAgentSignalSink($serving);
            $locations = new ClusterClientLocation('serving');
            $locations->applySnapshot('socket', [$acceptKey]);
            Hilos::$cluster->registerClientLocation($locations);
            if ($historical) {
                $neighbor = new PerInstanceIdentityTestAgent('8');
                $worker->addFixtureAgent($neighbor);
                [$workerLink, $workerReader] = $this->connectSharedWorker($workerServer, $agents, $agent, $neighbor);
                $neighborKey = $acceptKey . '-neighbor';
                $neighborConsumer = SourceConsumer::page($neighborKey);
                $workerRt->connectionsSource()->add(RosterConnection::create($neighborKey, 8));
                $worker->router->subscribeToPage($page, new WebSocketPageSubscribeSignalDTO($neighborKey, $page));
                $worker->router->bindPageAgent($neighborKey, $page, $type, $neighbor->getIndex());
                $neighborMirror = $worker->router->pageSubscription($neighborKey);
                SourceInterestRegistry::register(SourceChange::KIND_RT, RosterRtContext::connections, $neighborConsumer);
                $hookOrder = [];
                $agent->onRelease = static function () use (&$hookOrder): void {
                    $hookOrder[] = ['agent release', ExecutionContext::currentAgentId()];
                };
                $worker->onPageRelease = static function () use (&$hookOrder): void {
                    $hookOrder[] = ['page release', ExecutionContext::currentAgentId()];
                };
                $agent->onStopping = static function () use (&$hookOrder): void {
                    $hookOrder[] = ['agent stop', ExecutionContext::currentAgentId()];
                };
            }
            if (!$historical) {
                [$workerLink, $workerReader] = $this->connectSharedWorker($workerServer, $agents, $agent);
            }
            $this->registerRegularWorker($workerLink, $workerReader, 2);
            $workerServer->useWorkerAdmission = true;
            Hilos::$cluster->registerClientConnections($locations);
            Hilos::$cluster->registerClientSignalSink($serving);
            $this->installPeerSession($inbound, $relayInboundLink, 'relay', remoteStart: 'relay-start');
            $direct = $this->installPeerSession($inbound, $servingLink, 'socket', remoteStart: $outbound->localStart());
            new ReflectionProperty(PeerServer::class, 'connectionsOrders')->getValue($inbound)->beginPublisher($direct);
            $inbound->onTopicSnapshotReceived($direct,
                new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([$acceptKey])),
            );
            self::assertSame('socket', $locations->announcingNode($acceptKey));
            if ($closeAtServing || $gap) {
                $inbound->onTopicChangeReceived($direct, $closeAtServing
                    ? new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [$acceptKey]))
                    : new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsChange(['another-tab'], [])),
                );
                self::assertNull($locations->announcingNode($acceptKey));
                $serving->drain();
                PeerTestSession::drainWriter($servingLink, $probes);
            }
            self::assertSame($type, $relay->agentType);
            if ($authorityEnds === 'peer RT timeout') {
                $through = $direct->session->admittedThrough();
                $this->expireRelayBehindPeerRt($inbound, $relayInboundLink, $relayInboundReader, $relay);
                $serving->drain();
                self::assertSame([], $this->pending($serving));
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                self::assertSame($through, $direct->session->admittedThrough());
                return;
            }
            if ($authorityEnds === 'connect later') {
                $direct->session->end(PeerSessionEndReason::PeerEnded);
                $servingLink->close();
                socket_close($probes);
                [, $servingLink, $probes] = $this->connectPeer('serving', 'socket', $inbound);
            }
            $relayInbound->onSignalReceived($relayInboundLink, $relay);
            $serving->drain();
            if ($authorityEnds === 'connect later') {
                self::assertNull($inbound->pageRelayCandidates()->current()->challenge);
                self::assertFalse($servingLink->hasPendingWrite());
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                $direct = $this->installPeerSession($inbound, $servingLink, 'socket', '0000000000000002', $outbound->localStart());
                $inbound->onTopicSnapshotReceived($direct,
                    new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsPicture([$acceptKey])),
                );
                $serving->recoverPeerPageHandoffs('socket');
                $serving->drain();
            }
            self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
            self::assertSame([], $this->pending($serving));
            [$question] = $this->takePeerFrames($servingLink, $probes, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $question);
            self::assertSame(PageHandoffIdentity::RELAY_PROBE, $question->signal->meta[PageHandoffIdentity::META_PROOF]);
            self::assertSame('relay-start', $question->signal->meta[PageHandoffIdentity::META_RELAY_START]);
            self::assertSame($handoff->signal->data->toArray(), $question->signal->data->data->toArray());
            $token = $handoff->signal->data->deliveryId;
            $servingCluster = Hilos::$cluster;
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            Hilos::$cluster = $socketCluster;
            if (!$placementInFlight) {
                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2);
            }
            $live = !$closeAtServing && $replacement === null;
            $registration = $socketRouter->pageSubscription($acceptKey);
            if ($live) {
                self::assertSame('relay', $registration->releaseAddress?->nodeId);
                $original = $this->pending()[$acceptKey][$token];
            }
            $allowNumbering = null;
            if ($authorityEnds === 'before number') {
                $picture = new HostedAgentsPicture([new PeerPlacedAgentEntry($type, '7')], null);
                $outbound->registerPlacementTopic(PeerTopicName::HostedAgents, $picture, static function (): void {},
                    snapshotKeys: static fn (): array => $picture->entriesByOrderKey(),
                    snapshotBarrier: static function (PeerNodeSession $recipient, Closure $send) use (&$allowNumbering): void {
                        $allowNumbering = $send;
                    },
                );
                $outbound->startPlacementTopic($socketLink->nodeSession(), PeerTopicName::HostedAgents);
                self::assertInstanceOf(Closure::class, $allowNumbering);
            } elseif ($authorityEnds === 'socket timeout') {
                $client->now += (int) (2 * AgentConstants::START_DEADLINE_SECONDS * 1000);
                self::assertTrue($client->isPageHandoffDue($token));
                $live = false;
            } elseif ($authorityEnds === 'no authority') {
                $socketLeadership->leader = null;
                $socketLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($socketPlacement, 'next', 2);
                $live = false;
            }
            $outbound->onClientSignalReceived($socketLink, $question);
            $this->master->drain();
            if ($allowNumbering !== null) {
                self::assertSame(0, $socketLink->nodeSession()->session->admittedThrough());
                self::assertSame('relay', $registration->releaseAddress->nodeId);
                $this->leaveRelayedPage($client, $outbound, $page, $token, 'relay', 'relay-start');
                $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($this->master);
                $socketLink->nodeSession()->placementTopic(PeerTopicName::HostedAgents)->bind($loop);
                $allowNumbering();
                $loop->tick();
                $this->master->drain();
                [$picture, $permission] = $this->takePeerFrames($socketLink, $replies, 2);
                self::assertInstanceOf(PeerTopicSnapshotDTO::class, $picture);
                $live = false;
            } else {
                if ($live) {
                    self::assertSame(1, $socketLink->nodeSession()->session->admittedThrough());
                    self::assertSame('', $this->readBytes($replies));
                }
                [$permission] = $this->takePeerFrames($socketLink, $replies, 1);
            }
            if ($live) {
                self::assertSame($original, $this->pending()[$acceptKey][$token]);
                self::assertSame('relay', $original->nodeId);
                self::assertSame('relay', $registration->handoffServingNode);
                self::assertSame('serving', $registration->releaseAddress->nodeId);
                self::assertSame($inbound->localStart(), $registration->releaseAddress->remoteStart);
                self::assertSame('relay', $registration->releaseAddress->forwardedBy->nodeId);
                self::assertTrue($client->isDeliveryPending($page, $token));
            }
            self::assertInstanceOf(PeerSignalDTO::class, $permission);
            self::assertSame($live ? PageHandoffIdentity::RELAY_GRANTED : PageHandoffIdentity::RELAY_REFUSED,
                $permission->signal->meta[PageHandoffIdentity::META_PROOF]);
            self::assertSame($question->signal->meta[PageHandoffIdentity::META_CHALLENGE],
                $permission->signal->meta[PageHandoffIdentity::META_CHALLENGE]);
            if ($authorityEnds === 'socket timeout') {
                self::assertFalse($client->isDeliveryPending($page, $token));
                $client->write();
                self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($this->read($socket), 'type'));
            }
            $early = null;
            $replaced = $authorityEnds === 'late' || $authorityEnds === 'replacement first';
            if ($authorityEnds === 'after number' || $replaced) {
                $early = $this->leaveRelayedPage($client, $outbound, $page, $token, 'serving', $inbound->localStart());
            }
            if ($replaced) {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $this->master->drain();
                [$newer] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertNotSame($token, $newer->signal->data->deliveryId);
            }
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $workerRt;
            Hilos::$cluster = $servingCluster;
            $attempt = $inbound->pageRelayCandidates()->current();
            if ($authorityEnds === 'timeout') {
                new ReflectionProperty($attempt, 'deadline')->setValue($attempt, 0.0);
                $serving->recoverPeerPageHandoffs('socket');
                $serving->drain();
                self::assertNull($inbound->pageRelayCandidates());
                $live = false;
            }
            if ($early !== null && $authorityEnds !== 'replacement first') {
                $inbound->onTopicChangeReceived($direct, $early);
                self::assertNull($inbound->pageRelayCandidates());
                $live = false;
            }
            if ($replaced) {
                $inbound->onSignalReceived($servingLink, $newer);
                $serving->drain();
                $replacementPending = $this->pending($serving)[$acceptKey][$newer->signal->data->deliveryId];
            }
            if ($authorityEnds === 'resume') {
                $servingLink->close();
                socket_close($probes);
                [, $servingLink, $probes] = $this->connectPeer('serving', 'socket', $inbound);
                self::assertTrue($direct->attachTo($servingLink, 0));
                $serving->recoverPeerPageHandoffs('socket');
                $serving->drain();
                [$replay] = $this->takePeerFrames($servingLink, $probes, 1);
                self::assertSame($question->toArray(), $replay->toArray());
            }
            if ($authorityEnds === 'worker RT') {
                $turnReady = false;
                $workerLink->rtSyncStream()->reserveFreezeTurn(
                    static function () use (&$turnReady): bool { return $turnReady; },
                    static fn (): bool => true,
                );
            }
            $inbound->onSignalReceived($servingLink, $permission);
            $serving->drain();
            if ($replaced) {
                self::assertNull($inbound->pageRelayCandidates());
                if ($authorityEnds === 'replacement first') {
                    $inbound->onTopicChangeReceived($direct, $early);
                    $serving->drain();
                }
                self::assertSame($replacementPending, $this->pending($serving)[$acceptKey][$newer->signal->data->deliveryId]);
                self::assertArrayNotHasKey($token, $this->pending($serving)[$acceptKey]);
                self::assertSame($newer->signal->data->deliveryId, $this->onlyAgentIpcFrame($workerLink, $workerReader)->signal->data->deliveryId);
                return;
            }
            if (!$live) {
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                self::assertSame([], $this->pending($serving));
                self::assertNull($inbound->pageRelayCandidates());
                self::assertNull($worker->router->pageSubscription($acceptKey));
                self::assertNull($worker->router->getNextQueuedSignal());
                return;
            }
            self::assertSame($authorityEnds !== 'worker RT', $workerLink->hasPendingWrite());
            if (in_array($authorityEnds, ['unwritten', 'started', 'worker RT', 'close writer'], true)) {
                $prefix = $authorityEnds === 'started' ? $this->startRelayLine($workerLink, $workerReader) : null;
                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                if ($authorityEnds === 'close writer') {
                    $client->close();
                    $update = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [$acceptKey]));
                } else {
                    $update = $this->leaveRelayedPage($client, $outbound, $page, $token, 'serving', $inbound->localStart());
                }
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                $inbound->onTopicChangeReceived($direct, $update);
                self::assertNull($inbound->pageRelayCandidates());
                if ($authorityEnds === 'worker RT') {
                    $turnReady = true;
                    while ($workerLink->rtSyncStream()->pump(new RtWorkBudget())) {
                    }
                }
                if ($prefix === null) {
                    self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                }
                $serving->drain();
                if ($prefix !== null) {
                    $inbound->onTopicChangeReceived($direct,
                        new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 3, new ConnectionsChange([], [$acceptKey])),
                    );
                    $serving->drain();
                    $bytes = $prefix . $this->drainWorkerBytes($workerLink, $workerReader);
                    self::assertSame(2, substr_count($bytes, "\n"));
                    [$first, $second] = explode("\n", $bytes);
                    self::assertSame($token, WorkerDTO::factoryWorkerDTO($first)->signal->data->deliveryId);
                    $release = WorkerDTO::factoryWorkerDTO($second);
                    self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
                    self::assertSame($token, $release->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                }
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                self::assertSame([], $this->pending($serving));
                return;
            }
            if (in_array($authorityEnds, ['worker order', 'worker replaced', 'writer timeout'], true)) {
                if ($authorityEnds === 'worker order') {
                    $servingLeadership->leader = 'next';
                    $servingLeadership->currentTerm = 2;
                    PlacementTopicsFixture::recognize($servingPlacement, 'next', 2);
                } elseif ($authorityEnds === 'writer timeout') {
                    new ReflectionProperty($attempt, 'deadline')->setValue($attempt, 0.0);
                } else {
                    $agents->removeAgent($agent->getId());
                    [$replacementLink, $replacementReader] = $this->connectSharedWorker($workerServer, $agents, $agent);
                    $this->registerRegularWorker($replacementLink, $replacementReader, 3);
                    self::assertSame($replacementLink, $agents->getAgent($agent->getId())->getWorkerClient());
                }
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                self::assertNull($inbound->pageRelayCandidates());
                self::assertSame([], $this->pending($serving));
                return;
            }
            if ($authorityEnds === 'fresh' || $authorityEnds === 'restart') {
                $previousDeadline = new ReflectionProperty($attempt, 'deadline')->getValue($attempt);
                $direct->session->end(PeerSessionEndReason::PeerEnded);
                $servingLink->close();
                socket_close($probes);
                [, $servingLink, $probes] = $this->connectPeer('serving', 'socket', $inbound);
                $direct = $this->installPeerSession($inbound, $servingLink, 'socket', '0000000000000002',
                    $authorityEnds === 'fresh' ? $outbound->localStart() : 'restarted-socket');
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                $serving->recoverPeerPageHandoffs('socket');
                $serving->drain();
                if ($authorityEnds === 'restart') {
                    self::assertNull($inbound->pageRelayCandidates());
                    self::assertSame([], $this->pending($serving));
                    self::assertFalse($servingLink->hasPendingWrite());
                    return;
                }
                self::assertSame($previousDeadline, new ReflectionProperty($attempt, 'deadline')->getValue($attempt));
                [$again] = $this->takePeerFrames($servingLink, $probes, 1);
                self::assertNotSame($question->signal->meta[PageHandoffIdentity::META_CHALLENGE],
                    $again->signal->meta[PageHandoffIdentity::META_CHALLENGE]);
                $inbound->onSignalReceived($servingLink, $permission);
                $serving->drain();
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                $socketLink->nodeSession()->session->end(PeerSessionEndReason::PeerEnded);
                $socketLink->close();
                socket_close($replies);
                [, $socketLink, $replies] = $this->connectPeer('socket', 'serving', $outbound);
                $this->installPeerSession($outbound, $socketLink, 'serving', '0000000000000002', $inbound->localStart());
                $outbound->onClientSignalReceived($socketLink, $again);
                $this->master->drain();
                [$newGrant] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertSame(PageHandoffIdentity::RELAY_GRANTED, $newGrant->signal->meta[PageHandoffIdentity::META_PROOF]);
                self::assertSame($original, $this->pending()[$acceptKey][$token]);
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                $inbound->onTopicSnapshotReceived($direct,
                    new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsPicture([$acceptKey])),
                );
                $inbound->onSignalReceived($servingLink, $newGrant);
                $serving->drain();
            }
            $initial = $this->onlyAgentIpcFrame($workerLink, $workerReader);
            self::assertSame($token, $initial->signal->data->deliveryId);
            self::assertArrayNotHasKey(PageHandoffIdentity::META_SOCKET_START, $initial->signal->meta);
            self::assertArrayNotHasKey(PageHandoffIdentity::META_SOCKET_NODE, $initial->signal->meta);
            self::assertArrayNotHasKey(PageHandoffIdentity::META_RELAY_START, $initial->signal->meta);
            self::assertArrayNotHasKey(PageHandoffIdentity::META_CHALLENGE, $initial->signal->meta);
            self::assertNull($inbound->pageRelayCandidates());
            $worker->deliver($initial);
            self::assertNull($worker->router->getNextQueuedSignal());
            self::assertNull($worker->router->pageSubscription($acceptKey));
            if ($authorityEnds === 'before probe loss') {
                $token = $handoff->signal->data->deliveryId;
                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                $socketLink->close();
                $this->master->noteNodeUnreachable('serving', microtime(true));
                $this->master->drain();
                self::assertFalse($outbound->hasActiveLinkToNode('serving'));
                self::assertTrue($outbound->hasActiveLinkToNode('relay'));
                self::assertSame('relay', $this->pending()[$acceptKey][$token]->nodeId);
                $client->sendFrame('{"type":"neighbor","data":1}');
                $client->write();
                self::assertSame([], $this->read($socket));
                $client->now += (int) (2 * AgentConstants::START_DEADLINE_SECONDS * 1000);
                $client->onTick();
                self::assertFalse($client->isDeliveryPending($page, $token));
                self::assertSame([], $this->pending());

                $this->deliver($this->addressedPageReply($handoff->signal->data, false, 'late success'), $client);
                $client->write();
                [$frame] = $this->read($socket);
                self::assertSame(['neighbor', SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frame['data']['frames'], 'type'));
                self::assertSame(503, $frame['data']['frames'][1]['data']['httpCode']);
                $client->onTick();
                $client->write();
                self::assertSame([], $this->read($socket));

                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
                self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::pageHandoff($token), SourceChange::KIND_RT));
                return;
            }
            $worker->applyConnectionUpdate($fact);
            $probe = $worker->router->getNextQueuedSignal();
            self::assertSame(PageHandoffIdentity::PROBE, $probe?->meta[PageHandoffIdentity::META_PROOF]);
            self::assertNotSame($question->signal->meta[PageHandoffIdentity::META_CHALLENGE],
                $probe->meta[PageHandoffIdentity::META_CHALLENGE]);
            $this->queueServingWorkerReply($serving, $probe);
            [$query] = $this->takePeerFrames($servingLink, $probes, 1);
            self::assertInstanceOf(PeerClientSignalDTO::class, $query);
            self::assertNull($worker->router->pageSubscription($acceptKey));

            $servingCluster = Hilos::$cluster;
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            Hilos::$cluster = $socketCluster;
            if ($replacement === null && !$placementInFlight) {
                $token = $handoff->signal->data->deliveryId;
                $original = $this->pending()[$acceptKey][$token];
                self::assertSame('relay', $original->nodeId);
                $meta = $query->signal->meta;
                unset($meta[PageHandoffIdentity::META_RELAY_FROM]);
                $meta[PageHandoffIdentity::META_CHALLENGE] = str_repeat('a', PageHandoffIdentity::CHALLENGE_BYTES * 2);
                $outbound->onClientSignalReceived($socketRelayLink, new PeerClientSignalDTO(
                    'relay',
                    'socket',
                    $acceptKey,
                    new SignalDTO($query->signal->signalSource, $query->signal->signalType, $query->signal->signalName, $query->signal->data, $meta),
                ));
                $this->master->drain();
                [$staleProof] = $this->takePeerFrames($socketRelayLink, $relayReplies, 1);
                self::assertSame(PageHandoffIdentity::REFUSED, $staleProof->signal->meta[PageHandoffIdentity::META_PROOF]);
                self::assertSame($original, $this->pending()[$acceptKey][$token]);
            }
            if ($authorityEnds === 'probe' || $authorityEnds === 'expiry') {
                $token = $handoff->signal->data->deliveryId;
                $original = $this->pending()[$acceptKey][$token];
                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2);
                $socketLeadership->leader = null;
                $socketLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($socketPlacement, 'next', 2);
                $outbound->onClientSignalReceived($socketLink, $query);
                $this->master->drain();
                [$denied] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertSame(PageHandoffIdentity::REFUSED, $denied->signal->meta[PageHandoffIdentity::META_PROOF]);
                self::assertSame($original, $this->pending()[$acceptKey][$token]);
                self::assertTrue($client->isDeliveryPending($page, $token));

                if ($authorityEnds === 'expiry') {
                    Hilos::$cluster = $servingCluster;
                    Hilos::$sr = $servingRouter;
                    Hilos::$rt = $workerRt;
                    $inbound->onSignalReceived($servingLink, $denied);
                    $serving->drain();
                    $worker->deliver($this->onlyAgentIpcFrame($workerLink, $workerReader));
                    $worker->passAt(microtime(true) + AgentConstants::START_DEADLINE_SECONDS);
                    $this->queueServingWorkerReply($serving, $worker->router->getNextQueuedSignal());
                    [$expired] = $this->takePeerFrames($servingLink, $probes, 1);
                    self::assertNull($worker->router->pageSubscription($acceptKey));

                    Hilos::$cluster = $socketCluster;
                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    $outbound->onClientSignalReceived($socketLink, $expired);
                    $this->master->drain();
                    self::assertFalse($client->isDeliveryPending($page, $token));
                    self::assertArrayNotHasKey($token, $this->pending()[$acceptKey] ?? []);
                    $client->write();
                    self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($this->read($socket), 'type'));
                    return;
                }

                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2, 'next', 2);
                $outbound->onClientSignalReceived($socketLink, $query);
                $this->master->drain();
                [$unconfirmed] = $this->takePeerFrames($socketLink, $replies, 1);
                self::assertSame(PageHandoffIdentity::REFUSED, $unconfirmed->signal->meta[PageHandoffIdentity::META_PROOF]);
                $socketLeadership->leader = 'next';
                $socketLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($socketPlacement, 'next', 2);
                $this->announceHandoffPlacement($socketPlacement, $type, 'serving', 2, 'next', 2);
            }
            $outbound->onClientSignalReceived($socketLink, $query);
            $this->master->drain();
            [$proof] = $this->takePeerFrames($socketLink, $replies, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $proof);
            self::assertSame($replacement === null ? PageHandoffIdentity::GRANTED : PageHandoffIdentity::REFUSED,
                $proof->signal->meta[PageHandoffIdentity::META_PROOF]);
            if ($replacement === null) {
                self::assertSame('serving', $this->pending()[$acceptKey][$handoff->signal->data->deliveryId]->nodeId);
            }
            if ($authorityEnds === 'after probe loss') {
                $this->master->noteNodeUnreachable('serving', microtime(true));
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending($page, $handoff->signal->data->deliveryId));
                self::assertSame([], $this->pending());
                $client->write();
                self::assertSame([['type' => 'page_resubscribe', 'data' => ['page' => $page, 'params' => []]]], $this->read($socket));
                return;
            }

            Hilos::$cluster = $servingCluster;
            Hilos::$sr = $servingRouter;
            Hilos::$rt = $workerRt;
            if ($replacement === null) {
                foreach (['socket', 'relay'] as $claimedOrigin) {
                    $relayInbound->onSignalReceived($relayInboundLink, new PeerSignalDTO(
                        $claimedOrigin, 'serving', $type, '7', $proof->signal,
                    ));
                    $serving->drain();
                    self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                    self::assertNull($worker->router->pageSubscription($acceptKey));
                }
            }
            if ($authorityEnds === 'grant') {
                $servingLeadership->leader = 'next';
                $servingLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($servingPlacement, 'next', 2);
            } elseif ($authorityEnds === 'probe') {
                $servingLeadership->leader = 'next';
                $servingLeadership->currentTerm = 2;
                PlacementTopicsFixture::recognize($servingPlacement, 'next', 2);
                $this->announceHandoffPlacement($servingPlacement, $type, 'serving', 2, 'next', 2);
            }
            $inbound->onSignalReceived($servingLink, $proof);
            $serving->drain();
            if ($authorityEnds === 'grant') {
                self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                self::assertNull($worker->router->pageSubscription($acceptKey));
                return;
            }
            if ($authorityEnds === 'granted leave') {
                self::assertTrue($workerLink->hasPendingWrite());
                Hilos::$sr = $socketRouter;
                Hilos::$rt = $socketRt;
                Hilos::$cluster = $socketCluster;
                $leave = $this->leaveRelayedPage($client, $outbound, $page, $token, 'serving', $inbound->localStart());
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                $dispatcher = SignalDispatcherFixture::owner($serving);
                $dispatcher->attachEventLoop(new EventLoop(), $workerServer, $agents, $inbound);
                try {
                    $inbound->onTopicChangeReceived($direct, $leave);
                    self::assertArrayHasKey($token, $this->pending($serving)[$acceptKey]);
                    self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                    $serving->drain();
                    self::assertSame([], $this->pending($serving));
                    self::assertNotNull($attempt->opening->releaseWrite);
                    self::assertTrue($workerLink->hasPendingWrite());
                    $release = $this->onlyAgentIpcFrame($workerLink, $workerReader);
                    $serving->drain();
                } finally {
                    $dispatcher->detachEventLoop();
                }
                self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $release->signal->signalType->getType());
                self::assertSame($token, $release->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                self::assertSame([], $this->pending($serving));
                self::assertNull($worker->router->pageSubscription($acceptKey));
                return;
            }
            $worker->deliver($this->onlyAgentIpcFrame($workerLink, $workerReader));

            if ($gap) {
                self::assertNull($locations->announcingNode($acceptKey));
                $direct->session->end(PeerSessionEndReason::Left);
                $servingLink->close();
                socket_close($probes);
                [, $servingLink, $probes] = $this->connectPeer('serving', 'socket', $inbound);
                $direct = $this->installPeerSession($inbound, $servingLink, 'socket', '0000000000000002', $outbound->localStart());
                $inbound->onTopicSnapshotReceived($direct,
                    new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 4, new ConnectionsPicture([$acceptKey])),
                );
                $serving->drain();
                self::assertSame('socket', $locations->announcingNode($acceptKey));
            }
            self::assertSame($handoff->signal->data->deliveryId, $worker->router->pageSubscription($acceptKey)?->deliveryId);
            self::assertSame(SignalTypeConstants::RT_STALENESS, $worker->router->getNextQueuedSignal()?->signalName->getName());
            $answer = $worker->router->getNextQueuedSignal();
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $answer?->signalName->getName());
            $this->queueServingWorkerReply($serving, $answer);
            $complete = $worker->router->getNextQueuedSignal();
            self::assertSame(SignalConstants::DELIVERY_COMPLETE, $complete?->signalName->getName());
            $this->queueServingWorkerReply($serving, $complete);
            [$reply, $finished] = $this->takePeerFrames($servingLink, $probes, 2);
            self::assertInstanceOf(PeerClientSignalDTO::class, $reply);
            self::assertInstanceOf(PeerClientSignalDTO::class, $finished);
            self::assertSame([], $this->pending($serving));
            $token = $handoff->signal->data->deliveryId;
            if ($historical) {
                $agentId = $agent->getId();
                $consumer = SourceConsumer::page($acceptKey);
                self::assertSame([RosterRtContext::connections], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
                self::assertNull($worker->idleDeadline($agentId));
                $order = new PlacementId('socket', 1, 2);
                $servingPlacement->beginLocalPlacementRecovery($agentId, $order);
                $servingPlacement->suspendLocalPlacement($agentId, $order);
                $workerServer->revokePlacement($type, $agent->getIndex(), immediateStartSink: $serving);
                self::assertFalse($agents->isAgentStarted($agentId));
                $stop = WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($workerLink, $workerReader)));
                self::assertInstanceOf(AgentStopDTO::class, $stop);
                self::assertSame($agentId, $stop->agentId);
                $worker->deliver($stop);
                $serving->drain();
                self::assertNotNull($servingPlacement->placementRecovery($agentId));
                self::assertSame([], $this->pending($serving));
            }

            Hilos::$sr = $socketRouter;
            Hilos::$rt = $socketRt;
            if ($historical) {
                Hilos::$cluster = $socketCluster;
                if ($authorityEnds === 'historical completed') {
                    $outbound->onClientSignalReceived($socketLink, $reply);
                    $outbound->onClientSignalReceived($socketLink, $finished);
                    $this->master->drain();
                    self::assertSame([], $this->pending());
                    $client->write();
                    self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
                } else {
                    self::assertTrue($client->isDeliveryPending($page, $token));
                    self::assertSame('serving', $this->pending()[$acceptKey][$token]->nodeId);
                }
                $this->announceHandoffPlacement($socketPlacement, $type, 'next-owner', 3);
                self::assertSame('next-owner', $socketPlacement->locate($type, '7')->nodeId);
                if ($authorityEnds === 'historical expiry') {
                    $client->sendFrame('{"type":"neighbor","data":1}');
                    $client->now += (int) (2 * AgentConstants::START_DEADLINE_SECONDS * 1000);
                    $client->onTick();
                    self::assertFalse($client->isDeliveryPending($page, $token));
                } else {
                    $this->applyHandoffIdentity($this->master, $acceptKey, null);
                    $this->master->drain();
                    self::assertNotSame($token, Hilos::$sr->pageSubscription($acceptKey)?->deliveryId);
                }
                $picture = new ReflectionProperty(PeerServer::class, 'connectionsOrders')->getValue($outbound)->picture([$acceptKey]);
                self::assertCount(1, $picture->orders);
                [$release] = $picture->orders;
                self::assertSame(ConnectionsOrderKind::ReleasePage, $release->kind);
                self::assertSame('serving', $release->to);
                self::assertSame($inbound->localStart(), $release->toStart);
                self::assertSame($type . ':7', $release->pageRelease->agentId);
                self::assertSame($acceptKey, $release->acceptKey);
                self::assertSame($page, $release->pageRelease->page);
                self::assertSame($token, $release->pageRelease->deliveryId);
                $publication = new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [], putOrders: [$release]));
                if ($authorityEnds === 'historical expiry') {
                    $this->assertSocketHandoffExpiry($client, $socket, $page, $token);
                    [, $replacementLink, $replacementReader] = $this->connectPeer('socket', 'next-owner', $outbound);
                    $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
                    $this->master->drain();
                }
                $replacementSubscription = $socketRouter->pageSubscription($acceptKey);
                self::assertNotNull($replacementSubscription?->deliveryId);
                self::assertNotSame($token, $replacementSubscription->deliveryId);
                $replacementPending = $this->pending()[$acceptKey][$replacementSubscription->deliveryId];
                Hilos::$sr = $servingRouter;
                Hilos::$rt = $workerRt;
                Hilos::$cluster = $servingCluster;
                self::assertTrue($inbound->hasActiveLinkToNode('socket'));
                [, $nextLink, $nextReader] = $this->connectPeer('serving', 'next-owner', $inbound);
                try {
                    $inbound->onTopicChangeReceived($direct, $publication);
                    $serving->drain();
                    $held = $this->heldAgentFrames($serving);
                    $this->announceHandoffPlacement($servingPlacement, $type, 'next-owner', 3);
                    self::assertSame('next-owner', $servingPlacement->locate($type, '7')->nodeId);
                    $inbound->onTopicChangeReceived($direct, $publication);
                    $serving->drain();
                    $nextLink->write();
                    self::assertSame('', $this->readBytes($nextReader), 'The next worker must receive no release frame');
                    self::assertSame([], $held, 'The historical master must create no recovery hold');
                    self::assertSame([], $this->heldAgentFrames($serving, released: true));
                    self::assertSame(0, $workerServer->startRequests);
                    self::assertSame([], $workerServer->requests);
                    $retirement = $this->onlyAgentIpcFrame($workerLink, $workerReader);
                    self::assertSame($agentId, $retirement->agentId);
                    self::assertSame(SignalTypeConstants::PAGE_UNSUBSCRIBE, $retirement->signal->signalType->getType());
                    self::assertSame($token, $retirement->signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
                    $worker->deliver($retirement);
                    self::assertSame('', $this->drainWorkerBytes($workerLink, $workerReader));
                    self::assertSame([], $this->pending($serving));
                    self::assertNull($worker->router->pageSubscription($acceptKey));
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer($consumer, SourceChange::KIND_RT));
                    self::assertSame([], SourceInterestRegistry::collectionsOfConsumer(SourceConsumer::pageHandoff($token), SourceChange::KIND_RT));
                    self::assertSame([['agent release', $agentId], ['page release', $agentId], ['agent stop', $agentId]], $hookOrder);
                    self::assertSame($neighborMirror, $worker->router->pageSubscription($neighborKey));
                    self::assertSame([RosterRtContext::connections],
                        SourceInterestRegistry::collectionsOfConsumer($neighborConsumer, SourceChange::KIND_RT));
                    $neighborCalls = 0;
                    $neighbor->onSubscribe = static function () use ($neighborKey, &$neighborCalls): void {
                        self::assertSame(8, PageHandoffIdentity::current($neighborKey)?->userId);
                        ++$neighborCalls;
                    };
                    $workerLink->sendInTurn(new DaemonAgentMessageDTO($neighbor->getId(), new SignalDTO(
                        new SignalSource(SignalSource::WEBSOCKET), new SignalType(SignalTypeConstants::PAGE_SUBSCRIBE),
                        new SignalName($page), new WebSocketPageSubscribeSignalDTO($neighborKey, $page),
                    ))->toJson(), $neighbor->getId());
                    $worker->deliver(WorkerDTO::factoryWorkerDTO(trim($this->drainWorkerBytes($workerLink, $workerReader))));
                    self::assertSame(1, $neighborCalls);

                    Hilos::$sr = $socketRouter;
                    Hilos::$rt = $socketRt;
                    Hilos::$cluster = $socketCluster;
                    $outbound->onClientSignalReceived($socketLink, $reply);
                    $outbound->onClientSignalReceived($socketLink, $finished);
                    $this->master->drain();
                    self::assertSame($replacementSubscription, $socketRouter->pageSubscription($acceptKey));
                    self::assertSame($replacementPending, $this->pending()[$acceptKey][$replacementSubscription->deliveryId]);
                    self::assertTrue($client->isDeliveryPending($page, $replacementSubscription->deliveryId));
                    $client->write();
                    self::assertSame([], $this->read($socket));
                } finally {
                    $nextLink->close();
                    socket_close($nextReader);
                }
                return;
            }
            $this->deliver($reply->signal, $client, peer: true);
            $client->write();
            self::assertSame([], $this->read($socket));
            $this->deliver($finished->signal, $client, peer: true);
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
            $client->acceptJson(json_encode(['type' => 'page_subscribe', 'page' => $page], JSON_THROW_ON_ERROR));
            $this->deliver($reply->signal, $client, peer: true);
            $client->write();
            self::assertSame([], $this->read($socket));
        } finally {
            if (isset($neighborConsumer)) {
                SourceInterestRegistry::releaseConsumer($neighborConsumer);
            }
            $replacementLink?->close();
            if ($replacementReader !== null) {
                socket_close($replacementReader);
            }
            $workerLink?->close();
            if ($workerReader !== null) {
                socket_close($workerReader);
            }
            $socketLink->close();
            $socketRelayLink->close();
            $servingLink->close();
            $relayInboundLink->close();
            socket_close($replies);
            socket_close($relayReplies);
            socket_close($probes);
            socket_close($relayInboundReader);
            Hilos::$sr = $socketRouter;
            Hilos::$rt = $previousRt;
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    /**
     * @param PeerServer $receiver Master waiting for a peer RT prefix
     * @param PeerLink $link Reader of the numbered relay
     * @param Socket $input Peer end of the reader
     * @param PeerSignalDTO $relay Original forwarded opening
     */
    private function expireRelayBehindPeerRt(PeerServer $receiver, PeerLink $link, Socket $input, PeerSignalDTO $relay): void
    {
        [$source, $writer, $output] = $this->connectPeer('relay', 'serving');
        $loop = new EventLoop();
        try {
            $receiver->attachEventLoop($loop);
            $source->setRtSyncStreamWake(static function (): void {});
            $receiver->setRtSyncStreamWake(static function (): void {});
            $sender = $this->installPeerSession($source, $writer, 'serving');
            $this->stagePeerActionRtPrefix($sender, $writer, $output, $link, $input, $relay->signal->data->acceptKey);
            self::assertTrue($source->sendToNode('serving', $relay));
            $this->feedPeerWire($link, $input, PeerTestSession::drainWriter($writer, $output));
            $attempt = $receiver->pageRelayCandidates()->current();
            self::assertFalse($attempt->dispatched);
            $timer = new ReflectionProperty($attempt, 'timer')->getValue($attempt);
            self::assertSame(new ReflectionProperty($attempt, 'deadline')->getValue($attempt), $timer->getDeadline());
            $timer->armAt(0.0);
            $loop->tick();
            self::assertNull($receiver->pageRelayCandidates());
            self::assertSame(0, new ReflectionProperty($receiver, 'pageRelayBytes')->getValue($receiver));
            $receiver->detachEventLoop();
            $this->finishPeerActionRtPrefix($receiver, $link->nodeSession());
            self::assertFalse($attempt->dispatched);
            self::assertNull($receiver->pageRelayCandidates());
        } finally {
            $receiver->detachEventLoop();
            $writer->close();
            socket_close($output);
        }
    }

    /**
     * @param WorkerClient $link Original IPC
     * @param Socket $reader Worker side of the channel
     * @return string First physical byte
     */
    private function startRelayLine(WorkerClient $link, Socket $reader): string
    {
        $transport = $this->createMock(SocketTransportInterface::class);
        $native = $link->getSocket();
        $short = true;
        $transport->method('write')->willReturnCallback(static function (string $bytes) use ($native, &$short): int {
            $written = $short ? socket_write($native, $bytes, 1) : socket_write($native, $bytes);
            $short = false;
            return $written;
        });
        $transport->method('close')->willReturnCallback(static fn () => socket_close($native));
        new ReflectionProperty(AbstractClient::class, 'transport')->setValue($link, $transport);
        $link->write();
        $prefix = $this->readBytes($reader);
        self::assertSame('{', $prefix);
        return $prefix;
    }

    private function leaveRelayedPage(
        DeliveryFlowClient $client, PeerServer $socket, string $page, string $token, string $node, string $start,
    ): PeerTopicChangeDTO {
        $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_UNSUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
        $this->master->drain();
        $picture = new ReflectionProperty(PeerServer::class, 'connectionsOrders')->getValue($socket)->picture([$client->acceptKey]);
        self::assertCount(1, $picture->orders);
        [$release] = $picture->orders;
        self::assertSame($node, $release->to);
        self::assertSame($start, $release->toStart);
        self::assertSame($client->acceptKey, $release->acceptKey);
        self::assertSame($token, $release->pageRelease->deliveryId);
        self::assertSame($page, $release->pageRelease->page);
        return new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [], putOrders: [$release]));
    }

    /**
     * @param PeerSignalDTO $relay Numbered relay returning to the socket master
     * @param PeerServer $peer Socket master's peer transport
     * @param PeerLink $link Session with the original placement
     * @param DeliveryFlowClient $client Live browser
     * @param Socket $socket Browser's end of the connection
     * @param bool $leave Whether the tab leaves before the local worker writes
     */
    private function exerciseLocalPageRelay(
        PeerSignalDTO $relay, PeerServer $peer, PeerLink $link, DeliveryFlowClient $client, Socket $socket, bool $leave,
    ): void {
        $agent = new PerInstanceIdentityTestAgent('7');
        $masterRouter = Hilos::$sr;
        $worker = new PerInstanceIdentityTestWorker(2, $agent);
        Hilos::$sr = $masterRouter;
        $key = $client->acceptKey;
        $token = $relay->signal->data->deliveryId;
        $page = $relay->signal->data->page;
        $placement = $this->mountHandoffPlacement('socket', $agent->getType(), '7', new PlacementId('socket', 1, 2));
        $this->announceHandoffPlacement($placement, $agent->getType(), 'socket', 2);
        Hilos::$cluster->registerWorkerPlacement($placement);
        Hilos::$cluster->registerAgentSignalSink($this->master);
        [$ipc, $reader] = $this->connectSharedWorker($this->worker, $this->master->getAgentManagerDaemon(), $agent);
        try {
            $this->registerRegularWorker($ipc, $reader, 2);
            $this->worker->useWorkerAdmission = true;
            $original = $this->pending()[$key][$token];
            $peer->onSignalReceived($link, $relay);
            $this->master->drain();
            self::assertSame($original, $this->pending()[$key][$token]);
            self::assertSame('relay', $original->nodeId);
            self::assertSame('relay', $masterRouter->pageSubscription($key)->handoffServingNode);
            self::assertSame('socket', $masterRouter->pageSubscription($key)->releaseAddress->nodeId);
            self::assertTrue($ipc->hasPendingWrite());
            if ($leave) {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_UNSUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $this->master->drain();
                self::assertSame('', $this->drainWorkerBytes($ipc, $reader));
                self::assertNull($peer->pageRelayCandidates());
                self::assertSame([], $this->pending());
                return;
            }
            $worker->deliver($this->onlyAgentIpcFrame($ipc, $reader));
            $probe = $worker->router->getNextQueuedSignal();
            self::assertSame(PageHandoffIdentity::PROBE, $probe->meta[PageHandoffIdentity::META_PROOF]);
            $this->queueServingWorkerReply($this->master, $probe);
            $grant = $this->onlyAgentIpcFrame($ipc, $reader);
            self::assertSame(PageHandoffIdentity::GRANTED, $grant->signal->meta[PageHandoffIdentity::META_PROOF]);
            self::assertNull($this->pending()[$key][$token]->nodeId);
            self::assertNull($masterRouter->pageSubscription($key)->handoffServingNode);
            $worker->deliver($grant);
            $this->flushLocalHandoffWorker($worker);
            $client->write();
            self::assertSame([SignalTypeConstants::PAGE_RESPONSE], array_column($this->read($socket), 'type'));
            self::assertFalse($link->hasPendingWrite());
        } finally {
            $ipc->close();
            socket_close($reader);
        }
    }

    /**
     * @param SignalDTO $handoff Original socket master's handoff
     * @param ?string $closeAt Admission point at which the relay sees the socket close
     * @param ?SignalDTO $next Neighboring browser opening sent after the test relay
     * @param string $socketStart Authenticated start of the socket master
     * @param bool $local Whether the confirmed destination is the socket master
     * @return ?PeerSignalDTO Forwarded handoff in the live serving-path control
     */
    private function relayHandoffAttempt(
        SignalDTO $handoff, ?string $closeAt = null, ?SignalDTO $next = null, string $socketStart = 'start', bool $local = false,
    ): ?PeerSignalDTO {
        $previousRouter = Hilos::$sr;
        $previousCluster = Hilos::$cluster;
        $type = PerInstancePublicIdentityPage::SUBSCRIPTION_AGENT_TYPE;
        [$peer, $link, $reader] = $this->connectPeer('relay', 'serving');
        [, $socketLink, $socketReader] = $this->connectPeer('relay', 'socket', $peer);
        try {
            $relay = new DeliveryFlowMaster();
            $relay->registerServer(new DeliveryFlowWorkerServer());
            $relay->registerServer($peer);
            $placement = $this->beginRelayRecovery($type, '7');
            Hilos::$cluster->registerAgentSignalSink($relay);
            $key = $handoff->data->acceptKey;
            $allowNumbering = null;
            $numbered = $closeAt === 'numbered' || $closeAt === 'resume numbered';
            $source = $this->installPeerSession($peer, $socketLink, 'socket', remoteStart: $socketStart);
            $destination = $this->installPeerSession($peer, $link, 'serving');
            if ($closeAt !== null) {
                Hilos::$cluster->registerClientConnections(new ClusterClientLocation('relay'));
                Hilos::$cluster->registerClientSignalSink($relay);
                $peer->onTopicSnapshotReceived($source,
                    new PeerTopicSnapshotDTO(PeerTopicName::BrowserConnections, 1, new ConnectionsPicture([$key])),
                );
                if (!$numbered) {
                    $picture = new HostedAgentsPicture([new PeerPlacedAgentEntry($type, '7')], null);
                    $peer->registerPlacementTopic(PeerTopicName::HostedAgents, $picture, static function (): void {},
                        snapshotKeys: static fn (): array => $picture->entriesByOrderKey(),
                        snapshotBarrier: static function (PeerNodeSession $recipient, Closure $send) use (&$allowNumbering): void {
                            $allowNumbering = $send;
                        },
                    );
                    $peer->startPlacementTopic($destination, PeerTopicName::HostedAgents);
                    self::assertInstanceOf(Closure::class, $allowNumbering);
                }
            }
            $incoming = PeerDTO::fromWire(new PeerSignalDTO('socket', 'relay', $type, '7', $handoff)->toJson());
            self::assertInstanceOf(PeerSignalDTO::class, $incoming);
            $peer->onSignalReceived($socketLink, $incoming);
            $relay->drain();
            self::assertCount(1, $this->heldAgentFrames($relay));
            if ($closeAt !== 'general before number') {
                $this->announceHandoffPlacement($placement, $type, $local ? 'socket' : 'serving', 2);
                $relay->drain();
            } else {
                $opening = $this->pending($relay)[$key][$handoff->data->deliveryId]->peerOpening;
                self::assertNotNull($opening);
                $general = new SignalDTO($opening, $handoff->signalType, $handoff->signalName, $handoff->data, $handoff->meta);
                self::assertTrue($peer->sendSignalToNode('serving', $type, '7', $general, placementRecoveryRelay: true));
            }
            if ($closeAt !== null) {
                $beforeClose = $destination->session->admittedThrough();
                self::assertSame($numbered ? 1 : 0, $beforeClose);
                self::assertSame('', $this->readBytes($reader));
                $peer->onTopicChangeReceived($source,
                    new PeerTopicChangeDTO(PeerTopicName::BrowserConnections, 2, new ConnectionsChange([], [$key])),
                );
                self::assertNull(Hilos::$cluster->clientConnections()->announcingNode($key));
                if ($allowNumbering !== null) {
                    $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($relay);
                    $destination->placementTopic(PeerTopicName::HostedAgents)->bind($loop);
                    $allowNumbering();
                    $loop->tick();
                    self::assertSame($beforeClose + 1, $destination->session->admittedThrough(), 'Only the hosted picture takes a new position');
                }
                if ($closeAt === 'resume numbered') {
                    $link->close();
                    socket_close($reader);
                    [, $link, $reader] = $this->connectPeer('relay', 'serving', $peer);
                    self::assertTrue($destination->attachTo($link, 0));
                }
                self::assertTrue($peer->sendSignalToNode('serving', $type, '7', $next));
                $bytes = PeerTestSession::drainWriter($link, $reader);
                $lines = explode("\n", rtrim($bytes, "\n"));
                self::assertCount(2, $lines);
                foreach ($lines as $offset => $line) {
                    self::assertSame($offset + 1, json_decode($line, true, flags: JSON_THROW_ON_ERROR)['seq']);
                }
                if ($numbered) {
                    $first = PeerDTO::fromWire($lines[0]);
                    self::assertInstanceOf(PeerSignalDTO::class, $first);
                    self::assertSame($handoff->data->deliveryId, $first->signal->data->deliveryId);
                }
                $following = PeerDTO::fromWire($lines[1]);
                self::assertInstanceOf(PeerSignalDTO::class, $following);
                self::assertSame($next->data->deliveryId, $following->signal->data->deliveryId);
                return null;
            }
            [$forwarded] = $local ? $this->takePeerFrames($socketLink, $socketReader, 1) : $this->takePeerFrames($link, $reader, 1);
            self::assertInstanceOf(PeerSignalDTO::class, $forwarded);
            self::assertTrue($forwarded->placementRecoveryRelay);
            self::assertSame($handoff->data->deliveryId, $forwarded->signal->data->deliveryId);
            return $forwarded;
        } finally {
            $link->close();
            $socketLink->close();
            socket_close($reader);
            socket_close($socketReader);
            Hilos::$sr = $previousRouter;
            Hilos::$cluster = $previousCluster;
        }
    }
}

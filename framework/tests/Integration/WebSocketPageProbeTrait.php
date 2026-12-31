<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Cluster\Peer\Topic\ConnectionsChange;
use Hilos\Cluster\Peer\Topic\ConnectionsOrderKind;
use Hilos\Cluster\Peer\Topic\ConnectionsPageRelease;
use Hilos\Cluster\Peer\Topic\HostedAgentsPicture;
use Hilos\Cluster\Peer\Topic\PeerTopicName;
use Hilos\Cluster\Peer\Topic\PlacementView;
use Hilos\Tests\Unit\Cluster\Placement\PlacementTopicsFixture;
use Hilos\Socket\DeliveryOutcome;
use Hilos\Tests\Fixtures\SignalDispatcherFixture;
use Hilos\Cluster\ClusterContext;
use Hilos\Cluster\Connections\ClusterAcceptKey;
use Hilos\Cluster\Peer\DTO\PeerClientSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerDbSyncDTO;
use Hilos\Cluster\Peer\DTO\PeerPlacedAgentEntry;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicSnapshotDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerSessionAckDTO;
use Hilos\Cluster\Peer\PeerLink;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Tests\Unit\Cluster\Peer\PeerTestSession;
use Hilos\Cluster\Peer\Session\PeerFrameOutcome;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEnd;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Placement\ClusterPlacement;
use Hilos\Cluster\Placement\PlacementExecutor;
use Hilos\Cluster\Placement\PlacementId;
use Hilos\Cluster\Placement\PlacementMesh;
use Hilos\Cluster\Placement\PlacementRecord;
use Hilos\Cluster\Placement\PlacementSnapshot;
use Hilos\Cluster\Placement\PlacementState;
use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AgentId;
use Hilos\Core\Daemon\DaemonManager;
use Hilos\Core\Daemon\PageReleaseAddress;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use Hilos\Tests\Unit\Cluster\Placement\SnapshotTestLeadership;
use Closure;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use Socket;

trait WebSocketPageProbeTrait
{
    private const string PAGE_PROBE_ORIGIN = 'host-a';
    private const string PAGE_PROBE_SUCCESSOR = 'host-b';
    private const string PAGE_PROBE_TOKEN = 'probe-opening';

    public function testPageProbeHoldsOnlyTheArmedTabAndReleasesItsOpeningOnce(): void
    {
        $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
            $hash = hash('sha256', 'policy-page-probe-browser');
            $page = DeliveryFlowPage::PAGE;
            [$closing, $closingSocket] = $this->connectPageProbeTab('a', $hash);
            [$first, $firstSocket] = $this->connectPageProbeTab('b', $hash);
            self::assertNotNull($this->server->clientTarget($closing->acceptKey));
            self::assertNotNull($this->server->clientTarget($first->acceptKey));
            self::assertFalse($this->armPageProbe($gate, $hash)->isOk());
            self::assertFalse($this->pageProbeCommand($gate, ProbePageGate::STATUS)->isOk());
            $closing->markShouldClose();
            self::assertContains($closing, $this->server->getClients());
            self::assertNull($this->server->clientTarget($closing->acceptKey));

            try {
                $armed = $this->armPageProbe($gate, $hash);
                self::assertSame('armed', $armed->payload[ProbePageGate::FIELD_PHASE] ?? null,
                    $armed->payload[CommandConstants::FIELD_MESSAGE] ?? 'Expected the remaining tab to be armed');
                [$second, $secondSocket] = $this->connectPageProbeTab('c', $hash);
                $session = $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN);
                self::assertNotNull($session);
                $position = $session->session->nextPosition();
                $firstId = $this->openPageProbeTab($first);
                self::assertSame([
                    ProbePageGate::FIELD_PHASE => 'held', ProbePageGate::FIELD_TOKEN => self::PAGE_PROBE_TOKEN,
                    ProbePageGate::FIELD_PAGE => $page, ProbePageGate::FIELD_KIND => SignalTypeConstants::PAGE_SUBSCRIBE,
                    CommandConstants::FIELD_NODE_ID => self::PAGE_PROBE_ORIGIN, ProbePageGate::FIELD_DELIVERY_ID => '1',
                ], $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload);
                self::assertSame('', PeerTestSession::drainWriter($link, $reader));
                self::assertSame($position, $session->session->nextPosition());
                self::assertNull(Hilos::$sr->pageSubscription($first->acceptKey)?->releaseAddress);

                $host = $this->connectPageProbeHost(self::PAGE_PROBE_ORIGIN, $first, $second);
                try {
                    $params = ['sort' => 'initial'];
                    $secondId = $this->openPageProbeTab($second);
                    $secondPayload = $this->servePageProbeOpening($host, $link, $reader, $second, $secondSocket, $secondId, $params);
                    self::assertSame(['d'], array_column($secondPayload['windows']['hilosLogKeys']['rows'], 'rowKey'));
                    $first->write();
                    self::assertSame([], $this->read($firstSocket));
                    self::assertTrue($first->isDeliveryPending($page, $firstId));

                    $released = $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload;
                    self::assertSame('released', $released[ProbePageGate::FIELD_PHASE]);
                    self::assertSame('1', $released[ProbePageGate::FIELD_DELIVERY_ID]);
                    self::assertSame(self::PAGE_PROBE_ORIGIN, Hilos::$sr->pageSubscription($first->acceptKey)?->releaseAddress?->nodeId);
                    self::assertSame($secondPayload, $this->servePageProbeOpening($host, $link, $reader, $first, $firstSocket, $firstId, $params));
                    self::assertSame('', $this->readBytes($closingSocket));
                    $this->server->dropClient($closing);
                    $position = $session->session->nextPosition();
                    self::assertSame($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                    $wire = trim(PeerTestSession::drainWriter($link, $reader));
                    foreach ($wire === '' ? [] : explode("\n", $wire) as $line) {
                        self::assertInstanceOf(PeerSessionAckDTO::class, PeerDTO::fromWire($line));
                    }
                    self::assertSame($position, $session->session->nextPosition());
                    self::assertSame([], $this->pending());

                    $first->markShouldClose();
                    $second->markShouldClose();
                    self::assertFalse($this->armPageProbe($gate, $hash)->isOk());
                    self::assertSame($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                    self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));
                } finally {
                    $host->close();
                }
            } finally {
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
            }
        });
    }

    public function testPageProbeReleaseRefusesTheOriginalAttemptBeforePeerAdmission(): void
    {
        $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
            $hash = hash('sha256', 'policy-page-probe-browser');
            $page = DeliveryFlowPage::PAGE;
            [$client, $socket] = $this->connectPageProbeTab('a', $hash);
            $factory = new ReflectionProperty(PeerServer::class, 'prepareRefusal');
            $prepare = $factory->getValue($peer);
            try {
                self::assertSame('armed', $this->armPageProbe($gate, $hash)->payload[ProbePageGate::FIELD_PHASE]);
                $deliveryId = $this->openPageProbeTab($client);
                $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                self::assertSame('1', $held[ProbePageGate::FIELD_DELIVERY_ID]);
                $pages = SignalDispatcherFixture::owner($this->master)->pendingPageIndex();
                $pending = $pages->get($client->acceptKey, $deliveryId);
                self::assertNotNull($pending);
                $sourceId = $pages->sourceId($pending);
                self::assertNotNull($sourceId);
                $session = $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN);
                self::assertNotNull($session);
                $position = $session->session->nextPosition();
                $attempts = 0;
                $peer->setPeerRefusalFactory(static function (PeerDTO $frame) use ($prepare, $deliveryId, &$attempts): ?Closure {
                    if ($frame instanceof PeerSignalDTO && $frame->signal->data instanceof WebSocketPageSubscribeSignalDTO
                        && $frame->signal->data->deliveryId === $deliveryId) {
                        ++$attempts;
                        throw new PeerTransportException('The page frame was refused during packing');
                    }
                    return $prepare($frame);
                });

                $released = $this->pageProbeCommand($gate, ProbePageGate::RELEASE);
                self::assertFalse($released->isOk());
                self::assertSame(
                    [CommandConstants::FIELD_MESSAGE => 'The peer refused the page attempt before accepting it'],
                    $released->payload,
                );
                $this->master->drain();
                $client->write();
                $frames = $this->unpackActionPageFrames($this->read($socket));
                self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frames, 'type'));
                self::assertSame('node_unreachable', $frames[0]['data']['errorCode']);
                self::assertSame($page, $frames[0]['data']['page']);
                self::assertNull($pages->candidate($sourceId));
                self::assertFalse($client->isDeliveryPending($page, $deliveryId));
                self::assertNull(Hilos::$sr->pageSubscription($client->acceptKey)?->releaseAddress);
                self::assertSame($session, $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN));
                self::assertSame($position, $session->session->nextPosition());
                self::assertEquals($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE));
                self::assertEquals($released, $this->pageProbeCommand($gate, ProbePageGate::STATUS));
                self::assertSame(1, $attempts);
                self::assertSame('', PeerTestSession::drainWriter($link, $reader));
            } finally {
                $peer->setPeerRefusalFactory($prepare);
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
            }
        });
    }

    public function testPageProbeRetiresAnUpdateSupersededOnTheSameOpening(): void
    {
        $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
            $page = DeliveryFlowPage::PAGE;
            $hash = hash('sha256', 'policy-page-probe-browser');
            [$client, $socket] = $this->connectPageProbeTab('a', $hash);
            $host = $this->connectPageProbeHost(self::PAGE_PROBE_ORIGIN, $client);
            try {
                $openingId = $this->openPageProbeTab($client);
                $this->servePageProbeOpening($host, $link, $reader, $client, $socket, $openingId, ['sort' => 'initial']);
                self::assertTrue($this->armPageProbe($gate, $hash, SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION)->isOk());
                $first = $this->acceptUpdate($client, ['sort' => 'older', 'filter' => 'in-stock']);
                Hilos::$sr->queueSignalEnvelope($first);
                $this->master->drain();
                $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                self::assertSame('2', $held[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));

                $second = $this->acceptUpdate($client, ['sort' => 'newer']);
                self::assertSame($held, $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload);
                Hilos::$sr->queueSignalEnvelope($second);
                $this->master->drain();
                self::assertFalse($client->isDeliveryPending($page, $first->data->deliveryId));
                self::assertArrayNotHasKey($first->data->deliveryId, $this->pending()[$client->acceptKey]);
                $params = ['sort' => 'newer', 'filter' => 'in-stock'];
                self::assertSame($params, Hilos::$sr->pageSubscription($client->acceptKey)?->params);

                $frames = $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader));
                self::assertCount(1, $frames);
                self::assertSame(self::PAGE_PROBE_ORIGIN, $frames[0]->targetNodeId);
                self::assertSame(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, $frames[0]->signal->signalType->getType());
                $update = $frames[0]->signal->data;
                self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $update);
                self::assertSame($second->data->deliveryId, $update->deliveryId);
                self::assertSame($params, $update->params);

                $retired = [...$held, ProbePageGate::FIELD_PHASE => 'retired'];
                self::assertSame($retired, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                self::assertSame($retired, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));
            } finally {
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
                $host->close();
            }
        });
    }

    public function testPageProbeReleasesUpdateToOriginalHostAfterPlacementMoves(): void
    {
        $this->exercisePageProbeMovedUpdate(recoverBeforeRelease: false);
    }

    public function testPageProbeRetiresUpdateWhenSuccessorRecoveryWins(): void
    {
        $this->exercisePageProbeMovedUpdate(recoverBeforeRelease: true);
    }

    private function exercisePageProbeMovedUpdate(bool $recoverBeforeRelease): void
    {
        $this->withPolicyPageProbe(function (
            ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader, ClusterPlacement $placement, PlacementTopicsFixture $view,
        ) use ($recoverBeforeRelease): void {
            $page = DeliveryFlowPage::PAGE;
            $address = new AgentId(DeliveryFlowAgent::AGENT_TYPE);
            $hash = hash('sha256', 'policy-page-probe-browser');
            [$client, $socket] = $this->connectPageProbeTab('a', $hash);
            $originStart = $placement->currentPageMirrorProof($address);
            self::assertNotNull($originStart);
            [, $toSuccessor, $successorInput] = $this->connectPeer('socket', self::PAGE_PROBE_SUCCESSOR, $peer, logicalSession: true);
            $origin = $successor = null;
            try {
                $origin = $this->connectPageProbeHost(self::PAGE_PROBE_ORIGIN, $client);
                $successor = $this->connectPageProbeHost(self::PAGE_PROBE_SUCCESSOR, $client);
                $originSession = $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN);
                $successorSession = $peer->pageDeliverySession(self::PAGE_PROBE_SUCCESSOR);
                self::assertNotNull($originSession);
                self::assertNotNull($successorSession);
                $openingId = $this->openPageProbeTab($client);
                $this->servePageProbeOpening($origin, $link, $reader, $client, $socket, $openingId, ['sort' => 'initial']);
                self::assertTrue($client->ownsPolicyPageOpening($page, $openingId));
                $this->advancePolicyRecovery();

                self::assertSame('armed', $this->armPageProbe($gate, $hash, SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION)
                    ->payload[ProbePageGate::FIELD_PHASE]);
                $patch = ['filter' => 'new'];
                $request = $this->acceptUpdate($client, $patch);
                Hilos::$sr->queueSignalEnvelope($request);
                $this->master->drain();
                $updateId = $request->data->deliveryId;
                self::assertNotSame($openingId, $updateId);
                $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                self::assertSame(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, $held[ProbePageGate::FIELD_KIND]);
                self::assertSame(self::PAGE_PROBE_ORIGIN, $held[CommandConstants::FIELD_NODE_ID]);
                self::assertSame('2', $held[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertTrue($client->isDeliveryPending($page, $updateId));
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));

                $order = new PlacementId($originStart->order->leaderNodeId, $originStart->order->term, $originStart->order->sequence + 1);
                $this->confirmPageProbePlacement($view, $placement, self::PAGE_PROBE_SUCCESSOR, $order);
                self::assertTrue($order->equals($placement->confirmedWorkerOrder(DeliveryFlowAgent::AGENT_TYPE, self::PAGE_PROBE_SUCCESSOR)));
                self::assertNull($placement->currentPageMirrorProof($address));
                $this->advancePolicyRecovery();
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertSame($held, $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload);

                $generation = str_repeat('b', 32);
                if ($recoverBeforeRelease) {
                    $this->publishPageProbeStart($peer, self::PAGE_PROBE_SUCCESSOR, $order, $generation);
                    $replacement = $placement->currentPageMirrorProof($address);
                    self::assertTrue($replacement?->replaces($originStart));
                    $this->advancePolicyRecovery();
                    self::assertFalse($client->isDeliveryPending($page, $updateId));
                    self::assertSame('retired', $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload[ProbePageGate::FIELD_PHASE]);
                } else {
                    $admission = $client->pageReturnAdmission($updateId);
                    self::assertNotNull($admission);
                    $released = $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload;
                    self::assertSame('released', $released[ProbePageGate::FIELD_PHASE]);
                    self::assertSame('2', $released[ProbePageGate::FIELD_DELIVERY_ID]);
                    $wire = PeerTestSession::drainWriter($link, $reader);
                    $frames = $this->pageProbeSignals($wire);
                    self::assertCount(1, $frames);
                    $frame = $frames[0];
                    self::assertSame(self::PAGE_PROBE_ORIGIN, $frame->targetNodeId);
                    self::assertSame(SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION, $frame->signal->signalType->getType());
                    self::assertInstanceOf(WebSocketPageUpdateSubscriptionSignalDTO::class, $frame->signal->data);
                    self::assertSame($client->acceptKey, $frame->signal->data->acceptKey);
                    self::assertSame($updateId, $frame->signal->data->deliveryId);
                    self::assertSame($patch, $frame->signal->data->params);

                    $returnWire = $this->returnPageProbeUpdate($origin, $client, $wire, $originStart->order, $order, $updateId);
                    $return = PeerDTO::fromWire(trim($returnWire));
                    self::assertInstanceOf(PeerClientSignalDTO::class, $return);
                    self::assertSame(SignalConstants::PAGE_RESUBSCRIBE, $return->signal->signalName->getName());
                    self::assertSame($admission->peer->id, $return->pageAdmissionId);
                    self::assertSame($client->acceptKey, $return->acceptKey);
                    self::assertSame($updateId, $return->pageRecoveryDeliveryId);
                    $this->feedPeerWire($link, $reader, $returnWire);
                    $this->master->drain();
                }

                $client->write();
                $params = ['sort' => 'initial', 'filter' => 'new'];
                $control = $this->read($socket);
                self::assertSame([['type' => SignalConstants::PAGE_RESUBSCRIBE, 'data' => ['page' => $page, 'params' => $params]]], $control);
                self::assertFalse($client->isDeliveryPending($page, $updateId));
                self::assertSame([], $this->pending());
                $released = $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload;
                self::assertSame($recoverBeforeRelease ? 'retired' : 'released', $released[ProbePageGate::FIELD_PHASE]);
                self::assertSame('2', $released[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($toSuccessor, $successorInput)));
                self::assertSame($originSession, $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN));
                self::assertSame($successorSession, $peer->pageDeliverySession(self::PAGE_PROBE_SUCCESSOR));

                if (!$recoverBeforeRelease) {
                    $this->publishPageProbeStart($peer, self::PAGE_PROBE_SUCCESSOR, $order, $generation);
                    self::assertTrue($placement->currentPageMirrorProof($address)?->replaces($originStart));
                }
                $this->advancePolicyRecovery();
                $client->write();
                self::assertSame([], $this->read($socket));
                $reopened = $this->openPageProbeTab($client, $control[0]['data']['params']);
                self::assertNotSame($openingId, $reopened);
                $this->servePageProbeOpening($successor, $toSuccessor, $successorInput, $client, $socket, $reopened, $params);
                $this->advancePolicyRecovery();
                $client->write();
                self::assertSame([], $this->read($socket));
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));
            } finally {
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
                $origin?->close();
                $successor?->close();
                $toSuccessor->close();
                socket_close($successorInput);
            }
        });
    }

    public function testPageProbeRetiresClosedTabAndArmsReopenedSession(): void
    {
        $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
            $page = DeliveryFlowPage::PAGE;
            $hash = hash('sha256', 'policy-page-probe-browser');
            $newToken = 'probe-reopened';
            [$old] = $this->connectPageProbeTab('a', $hash);
            $host = null;
            try {
                self::assertSame('armed', $this->armPageProbe($gate, $hash)->payload[ProbePageGate::FIELD_PHASE]);
                $oldId = $this->openPageProbeTab($old);
                $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                self::assertSame('1', $held[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertTrue($old->isDeliveryPending($page, $oldId));
                self::assertNull(Hilos::$sr->pageSubscription($old->acceptKey)?->releaseAddress);
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));

                $this->server->dropClient($old);
                $this->master->drain();
                self::assertNull($this->server->clientTarget($old->acceptKey));
                self::assertFalse($old->isDeliveryPending($page, $oldId));
                self::assertSame([], $this->pending());
                [$reopened, $socket] = $this->connectPageProbeTab('b', $hash);
                self::assertNotSame($old->acceptKey, $reopened->acceptKey);

                $retired = $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload;
                self::assertSame('retired', $retired[ProbePageGate::FIELD_PHASE]);
                self::assertSame('1', $retired[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));

                self::assertSame('armed', $this->armPageProbe($gate, $hash, token: $newToken)->payload[ProbePageGate::FIELD_PHASE]);
                $newId = $this->openPageProbeTab($reopened);
                self::assertNotSame($oldId, $newId);
                self::assertFalse($this->pageProbeCommand($gate, ProbePageGate::RELEASE)->isOk());
                $fresh = $this->pageProbeCommand($gate, ProbePageGate::STATUS, token: $newToken)->payload;
                self::assertSame('held', $fresh[ProbePageGate::FIELD_PHASE]);
                self::assertSame('1', $fresh[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));

                $host = $this->connectPageProbeHost(self::PAGE_PROBE_ORIGIN, $reopened);
                $released = $this->pageProbeCommand($gate, ProbePageGate::RELEASE, token: $newToken)->payload;
                self::assertSame('released', $released[ProbePageGate::FIELD_PHASE]);
                self::assertSame('1', $released[ProbePageGate::FIELD_DELIVERY_ID]);
                $this->servePageProbeOpening($host, $link, $reader, $reopened, $socket, $newId, ['sort' => 'initial']);
                self::assertSame([], $this->pending());
            } finally {
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL, token: $newToken);
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
                $host?->close();
            }
        });
    }

    public function testPageProbeUnsubscribeClosesTheHeldOpeningWithoutSendingToThePeer(): void
    {
        $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
            $page = DeliveryFlowPage::PAGE;
            $hash = hash('sha256', 'policy-page-probe-browser');
            [$client] = $this->connectPageProbeTab('a', $hash);
            try {
                self::assertTrue($this->armPageProbe($gate, $hash)->isOk());
                $opening = $this->openPageProbeTab($client);
                $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                self::assertTrue($client->isDeliveryPending($page, $opening));
                $session = $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN);
                self::assertNotNull($session);
                $position = $session->session->nextPosition();

                $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_UNSUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $retired = [...$held, ProbePageGate::FIELD_PHASE => 'retired'];
                self::assertSame($retired, $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload);
                $this->master->drain();

                self::assertNull(Hilos::$sr->pageSubscription($client->acceptKey));
                self::assertFalse($client->isDeliveryPending($page, $opening));
                self::assertSame([], $this->pending());
                self::assertSame($retired, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                self::assertSame($position, $session->session->nextPosition());
                self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));
                self::assertTrue($this->armPageProbe($gate, $hash)->isOk());
            } finally {
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
            }
        });
    }

    /**
     * @param bool $leaveBeforeNumbering Whether the browser leaves while the released FULL is still queued
     */
    #[TestWith([true], 'leave while transport owns the unnumbered FULL')]
    #[TestWith([false], 'leave after the numbered FULL receives its ordinary answer')]
    public function testPageProbeLeaveAcrossDelayedNumbering(bool $leaveBeforeNumbering): void
    {
        $allowNumbering = null;
        $snapshotBarrier = static function (PeerNodeSession $recipient, Closure $send) use (&$allowNumbering): void {
            $allowNumbering = $send;
        };
        $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader) use (
            $leaveBeforeNumbering, &$allowNumbering,
        ): void {
            $page = DeliveryFlowPage::PAGE;
            $hash = hash('sha256', 'policy-page-probe-browser');
            [$client, $socket] = $this->connectPageProbeTab('a', $hash);
            $session = $link->nodeSession();
            new ReflectionMethod(PeerServer::class, 'subscribeConnectionsTopic')->invoke($peer, $session);
            $peer->startPlacementTopic($session, PeerTopicName::HostedAgents);
            self::assertInstanceOf(Closure::class, $allowNumbering);
            $hosted = $session->placementTopic(PeerTopicName::HostedAgents);
            $loop = new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($this->master);
            $hosted->bind($loop);
            $position = $session->session->nextPosition();
            $leave = function () use ($client, $page): void {
                $client->acceptJson(json_encode(['type' => SignalTypeConstants::PAGE_UNSUBSCRIBE, 'page' => $page], JSON_THROW_ON_ERROR));
                $this->master->drain();
            };

            try {
                self::assertTrue($this->armPageProbe($gate, $hash)->isOk());
                $opening = $this->openPageProbeTab($client);
                $registration = Hilos::$sr->pageSubscription($client->acceptKey);
                self::assertSame('held', $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload[ProbePageGate::FIELD_PHASE]);
                self::assertTrue($client->isDeliveryPending($page, $opening));
                $released = $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload;
                self::assertSame('released', $released[ProbePageGate::FIELD_PHASE]);
                self::assertSame('1', $released[ProbePageGate::FIELD_DELIVERY_ID]);
                self::assertSame($position, $session->session->nextPosition());
                self::assertNull($registration->releaseAddress);
                self::assertSame($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);

                if ($leaveBeforeNumbering) {
                    $leave();
                    self::assertNull(Hilos::$sr->pageSubscription($client->acceptKey));
                    self::assertSame([], $this->pending());
                }
                $allowNumbering();
                $loop->tick();
                self::assertFalse($hosted->holdsAgent(DeliveryFlowAgent::AGENT_TYPE));
                self::assertFalse($registration->isProbeOpeningHeld());

                if ($leaveBeforeNumbering) {
                    self::assertSame($position + 1, $session->session->nextPosition(), 'Only the hosted snapshot took a position');
                    self::assertNull($registration->releaseAddress);
                } else {
                    self::assertSame($position + 2, $session->session->nextPosition());
                    self::assertEquals(
                        new PageReleaseAddress($session->nodeId, $session->remoteStart, DeliveryFlowAgent::AGENT_TYPE),
                        $registration->releaseAddress,
                    );
                    $host = $this->connectPageProbeHost(self::PAGE_PROBE_ORIGIN, $client);
                    try {
                        $this->servePageProbeOpening($host, $link, $reader, $client, $socket, $opening, ['sort' => 'initial']);
                    } finally {
                        $host->close();
                    }
                    $leave();
                }
                self::assertSame($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                $wire = PeerTestSession::drainWriter($link, $reader);
                self::assertSame([], $this->pageProbeSignals($wire));
                $orders = [];
                foreach ($wire === '' ? [] : explode("\n", trim($wire)) as $line) {
                    $frame = PeerDTO::fromWire($line);
                    if ($frame instanceof PeerTopicChangeDTO && $frame->change instanceof ConnectionsChange) {
                        array_push($orders, ...$frame->change->putOrders);
                    }
                }
                self::assertCount($leaveBeforeNumbering ? 0 : 1, $orders);
                if (!$leaveBeforeNumbering) {
                    self::assertSame(ConnectionsOrderKind::ReleasePage, $orders[0]->kind);
                    self::assertSame($session->nodeId, $orders[0]->to);
                    self::assertSame($session->remoteStart, $orders[0]->toStart);
                    self::assertSame($client->acceptKey, $orders[0]->acceptKey);
                    self::assertEquals(new ConnectionsPageRelease(DeliveryFlowAgent::AGENT_TYPE, $page, $opening), $orders[0]->pageRelease);
                }
                self::assertFalse($client->isDeliveryPending($page, $opening));
                self::assertSame([], $this->pending());
            } finally {
                $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
            }
        }, snapshotBarrier: $snapshotBarrier, registeredSession: true);
    }

    public function testPageProbeNewPageRetiresTheHeldOpeningAtAnotherOwner(): void
    {
        $environment = [
            'CLUSTER_ENABLED' => 'true', 'CLUSTER_NODE_ID' => 'socket', 'CLUSTER_NODE_NAME' => 'Socket',
            'CLUSTER_NODE_ROLE' => 'master', 'CLUSTER_PEER_ADVERTISE' => '127.0.0.1:7000',
        ];
        $restore = [];
        foreach ($environment as $key => $value) {
            $restore[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        try {
            $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
                $hash = hash('sha256', 'policy-page-probe-browser');
                [$client, $socket] = $this->connectPageProbeTab('a', $hash);
                [, $toNext, $nextInput] = $this->connectPeer('socket', self::PAGE_PROBE_SUCCESSOR, $peer, logicalSession: true);
                $host = $this->connectPageProbeHost(self::PAGE_PROBE_SUCCESSOR, $client);
                $router = Hilos::$sr;
                $router->useBoundNodePageRoute = true;
                try {
                    Hilos::$cluster->registry()->recordPeer($toNext->remoteIdentity(), microtime(true));
                    self::assertTrue($this->armPageProbe($gate, $hash)->isOk());
                    $opening = $this->openPageProbeTab($client);
                    $original = Hilos::$sr->pageSubscription($client->acceptKey);
                    $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                    self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                    self::assertTrue($client->isDeliveryPending(DeliveryFlowPage::PAGE, $opening));
                    self::assertSame(self::PAGE_PROBE_ORIGIN, $this->pending()[$client->acceptKey][$opening]->nodeId);
                    $session = $link->nodeSession();
                    $position = $session->session->nextPosition();

                    $page = DeliveryFlowNodePage::PAGE;
                    $params = ['nodeId' => self::PAGE_PROBE_SUCCESSOR];
                    $client->acceptJson(json_encode([
                        'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => $params,
                    ], JSON_THROW_ON_ERROR));
                    $this->master->drain();
                    $nextOpening = $client->pageOpeningId($page);
                    self::assertNotNull($nextOpening);
                    self::assertNotSame($opening, $nextOpening);
                    self::assertFalse($client->isDeliveryPending(DeliveryFlowPage::PAGE, $opening));
                    self::assertArrayNotHasKey($opening, $this->pending()[$client->acceptKey]);
                    $this->servePageProbeOpening($host, $toNext, $nextInput, $client, $socket, $nextOpening, $params, $page);
                    $retired = [...$held, ProbePageGate::FIELD_PHASE => 'retired'];
                    self::assertSame($retired, $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload);
                    self::assertSame($retired, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                    self::assertSame([], $this->pending());
                    self::assertSame($session, $peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN));
                    self::assertSame($position, $session->session->nextPosition());
                    self::assertSame([], $this->pageProbeSignals(PeerTestSession::drainWriter($link, $reader)));
                    self::assertFalse($original->isProbeOpeningHeld());
                } finally {
                    $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
                    $router->useBoundNodePageRoute = false;
                    $host->close();
                    $toNext->close();
                    socket_close($nextInput);
                }
            });
        } finally {
            foreach ($restore as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    public function testPageProbeReleaseLeavesTheOverflowPositionToSessionCompletion(): void
    {
        $limit = 'CLUSTER_SESSION_RESEND_WINDOW_BYTES';
        $previousLimit = getenv($limit);
        putenv($limit . '=16384');
        try {
            $this->withPolicyPageProbe(function (ProbePageGate $gate, PeerServer $peer, PeerLink $link, Socket $reader): void {
                $hash = hash('sha256', 'policy-page-probe-browser');
                [$client, $socket] = $this->connectPageProbeTab('a', $hash);
                try {
                    self::assertTrue($this->armPageProbe($gate, $hash)->isOk());
                    $opening = $this->openPageProbeTab($client);
                    $held = $this->pageProbeCommand($gate, ProbePageGate::STATUS)->payload;
                    self::assertSame('held', $held[ProbePageGate::FIELD_PHASE]);
                    $session = $link->nodeSession();
                    self::assertSame('', PeerTestSession::drainWriter($link, $reader));
                    $session->detachFrom($link);

                    // Fill both the resend window and the waiting suffix, as in PeerSessionWaitTest.
                    $fact = static fn (string $value): PeerDbSyncDTO => new PeerDbSyncDTO(
                        'socket', SignalTypeConstants::DB_SYNC_UPDATED, new SignalDTO(
                            new SignalSource(SignalSource::DAEMON), new SignalType(SignalTypeConstants::DB_SYNC_UPDATED),
                            new SignalName(SignalConstants::DB_SYNC_UPDATED), new DbSyncUpdatedSignalData('products', '1', ['description' => $value]),
                        ),
                    );
                    $empty = $fact('');
                    $packedEmpty = PeerSessionWire::packAfter($empty->toJson(), $empty->frameDelivery(), $session->outgoingRtRevision());
                    $full = $fact(str_repeat('x', $session->session->resendWindowBytes() - strlen($packedEmpty)));
                    self::assertTrue($peer->sendToNode(self::PAGE_PROBE_ORIGIN, $full));
                    self::assertTrue($peer->sendToNode(self::PAGE_PROBE_ORIGIN, $full));
                    $position = $session->session->nextPosition();

                    $outcomes = [];
                    $peer->onSessionFrameOutcome(static function (PeerSessionEnd $end, PeerFrameOutcome $frame) use (&$outcomes): void {
                        if ($frame->frameType === PeerSignalDTO::MESSAGE_TYPE) {
                            $outcomes[] = [$end->nodeId, $end->sessionId, $end->reason, $frame->sequence, $frame->outcome];
                        }
                    });
                    $released = [...$held, ProbePageGate::FIELD_PHASE => 'released'];
                    self::assertSame($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                    self::assertSame($position, $session->session->counters()->sent);
                    self::assertSame(PeerSessionEndReason::ResendBufferFull, $session->session->endReason());
                    self::assertSame([], $outcomes);
                    $this->master->drain();
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    self::assertTrue($client->isDeliveryPending(DeliveryFlowPage::PAGE, $opening));

                    $peer->onTick();
                    $this->master->drain();
                    $client->write();
                    $frames = $this->unpackActionPageFrames($this->read($socket));
                    self::assertSame([SignalConstants::SUBSCRIPTION_PAGE_ERROR], array_column($frames, 'type'));
                    self::assertSame('node_unreachable', $frames[0]['data']['errorCode']);
                    self::assertSame(DeliveryFlowPage::PAGE, $frames[0]['data']['page']);
                    self::assertFalse($client->isDeliveryPending(DeliveryFlowPage::PAGE, $opening));
                    self::assertSame([], $this->pending());
                    self::assertSame($released, $this->pageProbeCommand($gate, ProbePageGate::RELEASE)->payload);
                    $peer->onTick();
                    $this->master->drain();
                    $client->write();
                    self::assertSame([], $this->read($socket));
                    self::assertSame([[
                        $session->nodeId, $session->id, PeerSessionEndReason::ResendBufferFull, $position, DeliveryOutcome::NotDelivered,
                    ]], $outcomes);
                } finally {
                    $this->pageProbeCommand($gate, ProbePageGate::CANCEL);
                }
            }, registeredSession: true);
        } finally {
            putenv($previousLimit === false ? $limit : $limit . '=' . $previousLimit);
        }
    }

    /**
     * @param Closure(ProbePageGate, PeerServer, PeerLink, Socket, ClusterPlacement, PlacementTopicsFixture): void $run Remote POLICY scenario
     * @param ?Closure(PeerNodeSession, Closure(): void): void $snapshotBarrier Controls when the local hosted publication can take its position
     * @param bool $registeredSession Whether the session participates in the server's fan-out and session cleanup
     */
    private function withPolicyPageProbe(Closure $run, ?Closure $snapshotBarrier = null, bool $registeredSession = false): void
    {
        $previousApp = Hilos::appClass();
        $previousCluster = Hilos::$cluster;
        $socketRouter = Hilos::$sr;
        $app = new ReflectionProperty(Hilos::class, 'appClass');
        [$peer, $link, $reader] = $this->connectPeer('socket', self::PAGE_PROBE_ORIGIN, logicalSession: !$registeredSession);
        $gate = new ProbePageGate($this->server->uniqueSessionTarget(...), $peer->pageDeliverySession(...));
        try {
            $app->setValue(null, DeliveryPolicyWindowHilos::class);
            Hilos::$cluster = $cluster = new ClusterContext();
            $cluster->registerLeadership(new SnapshotTestLeadership('leader', 1));
            $cluster->registerClientSignalSink($this->master);
            $placement = new ClusterPlacement('socket', $this->createStub(PlacementMesh::class), $this->createStub(PlacementExecutor::class));
            $cluster->registerPlacement($placement);
            $cluster->registerWorkerPlacement($placement);
            $cluster->registerProbePageGate($gate);
            $gate->bind(new ReflectionProperty(DaemonManager::class, 'eventLoop')->getValue($this->master));
            new ReflectionProperty(PeerServer::class, 'probePageGate')->setValue($peer, $gate);
            new ReflectionProperty(PeerServer::class, 'placement')->setValue($peer, $placement);
            $view = PlacementTopicsFixture::forPlacement($placement);
            if ($snapshotBarrier === null) {
                $peer->registerHostedAgentsTopic($placement);
            } else {
                $topic = $peer->registerPlacementTopic(
                    PeerTopicName::HostedAgents,
                    new HostedAgentsPicture([new PeerPlacedAgentEntry(DeliveryFlowAgent::AGENT_TYPE, null)], null),
                    static function (PeerNodeSession $source, ?HostedAgentsPicture $picture) use ($placement): void {
                        $placement->observeHostedAgents($source, $picture, null);
                    },
                    snapshotBarrier: $snapshotBarrier,
                );
                $placement->bindHostedAgentsTopic(
                    $topic,
                    static fn (): array => [$peer->pageDeliverySession(self::PAGE_PROBE_ORIGIN)],
                    pageMirrorSource: $peer->pageDeliverySession(...),
                );
            }
            if ($registeredSession) {
                $this->installPeerSession($peer, $link, self::PAGE_PROBE_ORIGIN);
            }
            $this->master->registerServer($peer);
            new ReflectionMethod(DaemonManager::class, 'bindPageMirrorReader')->invoke($this->master);

            $order = new PlacementId('leader', 1, 1);
            $this->confirmPageProbePlacement($view, $placement, self::PAGE_PROBE_ORIGIN, $order);
            $generation = str_repeat('a', 32);
            $this->publishPageProbeStart($peer, self::PAGE_PROBE_ORIGIN, $order, $generation);
            self::assertSame($generation, $placement->currentPageMirrorProof(new AgentId(DeliveryFlowAgent::AGENT_TYPE))?->generation);
            $run($gate, $peer, $link, $reader, $placement, $view);
        } finally {
            new ReflectionMethod(DaemonManager::class, 'detachPageMirrorReader')->invoke($this->master);
            $gate->bind(null);
            $link->close();
            socket_close($reader);
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $previousCluster;
            $app->setValue(null, $previousApp);
        }
    }

    private function confirmPageProbePlacement(
        PlacementTopicsFixture $view, ClusterPlacement $placement, string $node, PlacementId $order,
    ): void {
        $type = DeliveryFlowAgent::AGENT_TYPE;
        $view->view($order->leaderNodeId, new PlacementView(
            $order->leaderNodeId, [$node => [new PeerPlacedAgentEntry($type, null)]],
            new PlacementSnapshot($order->leaderNodeId, $order->term, $order->sequence, [
                new PlacementRecord($type, null, $node, PlacementState::Started, placementId: $order, workerStarted: true),
            ]),
        ));
        new ReflectionMethod(ClusterPlacement::class, 'confirmPlacementTopicView')->invoke($placement);
    }

    private function publishPageProbeStart(PeerServer $peer, string $node, PlacementId $order, string $generation): void
    {
        $copy = new ReflectionMethod(PeerServer::class, 'placementTopicSession')->invoke(
            $peer, $peer->pageDeliverySession($node), PeerTopicName::HostedAgents,
        );
        $frame = PeerDTO::fromWire(new PeerTopicSnapshotDTO(
            PeerTopicName::HostedAgents, $copy->copyVersion() + 1,
            new HostedAgentsPicture([
                new PeerPlacedAgentEntry(DeliveryFlowAgent::AGENT_TYPE, null, $order, PlacementState::Started, true, $generation),
            ], null),
        )->toJson());
        self::assertInstanceOf(PeerTopicSnapshotDTO::class, $frame);
        $copy->receive($frame);
    }

    private function connectPageProbeHost(string $node, DeliveryFlowClient ...$clients): DeliveryPageProbeHost
    {
        $socketRouter = Hilos::$sr;
        [$peer, $link, $output] = $this->connectPeer($node, 'socket', logicalSession: true);
        $master = new DeliveryFlowMaster();
        $router = Hilos::$sr;
        $worker = new DeliveryFlowWorkerServer($master->getAgentManagerDaemon());
        $master->registerServer($worker);
        $master->registerServer($peer);
        $cluster = new ClusterContext();
        $this->registerPagePeer($cluster, $master, $node, ...array_map(static fn (DeliveryFlowClient $tab): string => $tab->acceptKey, $clients));
        Hilos::$sr = $socketRouter;
        return new DeliveryPageProbeHost($master, $worker, $router, $cluster, $link, $output);
    }

    /**
     * @param array<string, mixed> $params Expected full page parameters
     * @param string $page Page opened through this peer
     * @return array<string, mixed> Payload written to the browser by the original worker
     */
    private function servePageProbeOpening(
        DeliveryPageProbeHost $host, PeerLink $link, Socket $reader,
        DeliveryFlowClient $client, Socket $socket, string $openingId, array $params, string $page = DeliveryFlowPage::PAGE,
    ): array {
        $wire = PeerTestSession::drainWriter($link, $reader);
        $frames = $this->pageProbeSignals($wire);
        self::assertCount(1, $frames);
        $frame = $frames[0];
        self::assertSame(SignalTypeConstants::PAGE_SUBSCRIBE, $frame->signal->signalType->getType());
        self::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $frame->signal->data);
        self::assertSame($client->acceptKey, $frame->signal->data->acceptKey);
        self::assertSame($page, $frame->signal->data->page);
        self::assertSame($openingId, $frame->signal->data->deliveryId);
        self::assertSame($params, $frame->signal->data->params);

        $socketRouter = Hilos::$sr;
        $socketCluster = Hilos::$cluster;
        Hilos::$sr = $host->router;
        Hilos::$cluster = $host->cluster;
        try {
            $this->feedPeerWire($host->link, $host->output, $wire);
            $host->master->drain();
            self::assertCount(1, $host->worker->requests);
            [$answer] = $this->runPolicyWindowWorker(array_pop($host->worker->requests), $client->acceptKey, false);
            foreach ($answer as $signal) {
                $this->queueServingWorkerReply($host->master, $signal);
            }
            $reply = PeerTestSession::drainWriter($host->link, $host->output);
        } finally {
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
        }

        $this->feedPeerWire($link, $reader, $reply);
        $this->master->drain();
        $client->write();
        $frames = $this->unpackActionPageFrames($this->read($socket));
        self::assertSame(
            [SignalTypeConstants::RT_STALENESS, 'own_state', SignalTypeConstants::PAGE_RESPONSE, 'after_response'],
            array_column($frames, 'type'),
        );
        self::assertSame($page, $frames[2]['data']['page']);
        self::assertFalse($client->isDeliveryPending($page, $openingId));
        return $frames[2]['data']['payload'];
    }

    private function returnPageProbeUpdate(
        DeliveryPageProbeHost $host, DeliveryFlowClient $client, string $wire,
        PlacementId $originOrder, PlacementId $successorOrder, string $updateId,
    ): string {
        $socketRouter = Hilos::$sr;
        $socketCluster = Hilos::$cluster;
        Hilos::$sr = $host->router;
        try {
            $placement = $this->beginRelayRecovery(
                DeliveryFlowAgent::AGENT_TYPE, nodeId: self::PAGE_PROBE_ORIGIN, sequence: $originOrder->sequence,
                leader: $originOrder->leaderNodeId,
            );
            $this->registerPagePeer(Hilos::$cluster, $host->master, self::PAGE_PROBE_ORIGIN, $client->acceptKey);
            $this->feedPeerWire($host->link, $host->output, $wire);
            $host->master->drain();
            $queued = $this->heldAgentFrames($host->master);
            self::assertCount(1, $queued);
            self::assertSame($updateId, $queued[0]->signal->data->deliveryId);
            self::assertSame([], $host->worker->requests);
            self::assertSame([], $this->takePeerClientSignalLines($host->link, $host->output));

            $this->confirmPageProbePlacement(PlacementTopicsFixture::forPlacement($placement), $placement, self::PAGE_PROBE_SUCCESSOR,
                $successorOrder);
            $host->master->drain();
            self::assertSame([], $this->heldAgentFrames($host->master));
            self::assertSame([], $host->worker->requests);
            $lines = $this->takePeerClientSignalLines($host->link, $host->output);
            self::assertCount(1, $lines);
            return $lines[0] . "\n";
        } finally {
            Hilos::$sr = $socketRouter;
            Hilos::$cluster = $socketCluster;
        }
    }

    /** @return list<PeerSignalDTO> Agent requests on the wire, excluding acknowledgements and connection release orders */
    private function pageProbeSignals(string $wire): array
    {
        if ($wire === '') {
            return [];
        }
        return array_values(array_filter(
            array_map(PeerDTO::fromWire(...), explode("\n", trim($wire))),
            static fn (?PeerDTO $frame): bool => $frame instanceof PeerSignalDTO,
        ));
    }

    /** @return array{DeliveryFlowClient, Socket} Tab indexed under the fixture's shared session hash */
    private function connectPageProbeTab(string $keyCharacter, string $hash): array
    {
        return $this->connect(ClusterAcceptKey::compose('socket', str_repeat($keyCharacter, ClusterAcceptKey::RANDOM_LENGTH)), sessionHash: $hash);
    }

    private function armPageProbe(
        ProbePageGate $gate, string $hash, string $kind = SignalTypeConstants::PAGE_SUBSCRIBE, string $token = self::PAGE_PROBE_TOKEN,
    ): CommandReplyDTO {
        return $this->pageProbeCommand($gate, ProbePageGate::ARM, [
            ProbePageGate::FIELD_SESSION_TOKEN_HASH => $hash,
            ProbePageGate::FIELD_PAGE => DeliveryFlowPage::PAGE,
            ProbePageGate::FIELD_KIND => $kind,
            CommandConstants::FIELD_NODE_ID => self::PAGE_PROBE_ORIGIN,
        ], $token);
    }

    /** @param array<string, string> $args Additional coordinates for arm */
    private function pageProbeCommand(
        ProbePageGate $gate, string $operation, array $args = [], string $token = self::PAGE_PROBE_TOKEN,
    ): CommandReplyDTO {
        return $gate->answer(new CommandRequestDTO('page-probe', CliCommands::CLUSTER_TEST_PAGE_GATE, [
            ProbePageGate::FIELD_OPERATION => $operation, ProbePageGate::FIELD_TOKEN => $token,
            ...$args,
        ]));
    }

    /** @param array<string, mixed> $params Full page parameters sent by the browser */
    private function openPageProbeTab(DeliveryFlowClient $client, array $params = ['sort' => 'initial']): string
    {
        $page = DeliveryFlowPage::PAGE;
        $client->acceptJson(json_encode([
            'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => $params,
            'tableWindows' => ['hilosLogKeys' => [
                'limit' => 1, 'pageIndex' => 0, 'filter' => ['search' => 'match', 'class' => 'agent'],
                'sort' => [['field' => 'id', 'direction' => 'desc']], 'rendered' => ['id', 'class', 'label'],
            ]],
        ], JSON_THROW_ON_ERROR));
        $this->master->drain();
        $openingId = $client->pageOpeningId($page);
        self::assertNotNull($openingId);
        return $openingId;
    }
}

final readonly class DeliveryPageProbeHost
{
    public function __construct(
        public DeliveryFlowMaster $master,
        public DeliveryFlowWorkerServer $worker,
        public SignalRouter $router,
        public ClusterContext $cluster,
        public PeerLink $link,
        public Socket $output,
    ) {
    }

    public function close(): void
    {
        $this->link->close();
        socket_close($this->output);
    }
}

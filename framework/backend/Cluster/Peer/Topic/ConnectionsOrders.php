<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use SplQueue;

/** Orders and outcomes owned by this process, independent of any one peer session. */
final class ConnectionsOrders
{
    /** @var array<int, ConnectionsOrder> Open orders by number */
    public private(set) array $orders = [];

    /** @var array<string, array<int, ConnectionsApplied>> Local outcomes by publisher and number */
    public private(set) array $applied = [];

    /** @var array<string, SplQueue<array{ConnectionsOrderKind, string|int, bool}|ConnectionsGroupRequest|ConnectionsPageReleaseRequest>> */
    private array $unbound = [];

    /** @var array<int, ConnectionsGroupRequest> Issuer-local waits, held only while the numbered debt is open */
    private array $groupRequests = [];

    /** @var array<string, ConnectionsOrderObservation> Last observed open orders, for identity checks across sessions */
    private array $observed = [];

    /** @var array<string, int> Highest observed order number in each authenticated publisher start */
    private array $observedTail = [];

    /** @var array<string, string> Authenticated process starts owning the publisher memory */
    private array $publisherStarts = [];

    private int $lastId = 0;

    /** @param string $localNodeId Address whose orders are eligible for local application */
    public function __construct(private readonly string $localNodeId)
    {
    }

    /**
     * @param list<string> $keys Announced connection index of the publisher
     * @return ConnectionsPicture All facts at the publisher's current version
     * @throws PeerTransportException When the picture has conflicting order numbers
     */
    public function picture(array $keys): ConnectionsPicture
    {
        $applied = [];
        foreach ($this->applied as $records) {
            array_push($applied, ...array_values($records));
        }
        return new ConnectionsPicture($keys, array_values($this->orders), $applied);
    }

    /**
     * @param string $nodeId Recipient fixed at issue time
     * @param ?string $start Recipient start when witnessed directly
     * @param ConnectionsOrderKind $kind Close or page reassessment
     * @param string|int $target Accept key or user id
     * @param bool $window Local origin of already released debt waiting for an address
     * @return ?ConnectionsOrder Published order, or null until the first direct handshake binds it
     * @throws PeerTransportException When the address or target is invalid
     */
    public function request(
        string $nodeId, ?string $start, ConnectionsOrderKind $kind, string|int $target, bool $window = false,
    ): ?ConnectionsOrder {
        if ($start === null || isset($this->unbound[$nodeId])) {
            ($this->unbound[$nodeId] ??= new SplQueue())->enqueue([$kind, $target, $window]);
            return null;
        }
        return $this->issue($this->prepare($nodeId, $start, $kind, $target));
    }

    /**
     * @param string $nodeId Only recipient of this group request
     * @param ?string $start Last direct start, absent when still unwitnessed
     * @param ConnectionsGroupRequest $request Original requester and operation
     * @return ?ConnectionsOrder Published debt, or null until the unbound FIFO reaches it
     * @throws PeerTransportException When the address or order number is invalid
     */
    public function requestGroup(string $nodeId, ?string $start, ConnectionsGroupRequest $request): ?ConnectionsOrder
    {
        if ($start === null || isset($this->unbound[$nodeId])) {
            ($this->unbound[$nodeId] ??= new SplQueue())->enqueue($request);
            return null;
        }
        return $this->issueGroup($nodeId, $start, $request);
    }

    /**
     * @param string $nodeId Node that received the opening
     * @param ConnectionsPageReleaseRequest $request Release addressed to its original process
     * @return ?ConnectionsOrder Published debt, or null until earlier requests take their numbers
     * @throws PeerTransportException When the address or order number is invalid
     */
    public function requestPageRelease(string $nodeId, ConnectionsPageReleaseRequest $request): ?ConnectionsOrder
    {
        if (isset($this->unbound[$nodeId])) {
            $this->unbound[$nodeId]->enqueue($request);
            return null;
        }
        return $this->issue($request->bind($this->nextId(), $nodeId));
    }

    /**
     * @param string $nodeId Recipient of an already addressed request
     * @param string $start Immutable process start of that recipient
     * @param ConnectionsGroupRequest $request Original requester and operation
     * @return ConnectionsOrder Published debt at the exact address
     * @throws PeerTransportException When the address or order number is invalid
     */
    public function issueGroup(string $nodeId, string $start, ConnectionsGroupRequest $request): ConnectionsOrder
    {
        $order = $this->issue($request->bind($this->nextId(), $nodeId, $start));
        $this->groupRequests[$order->id] = $request;
        $request->notePublished($order);
        return $order;
    }

    /**
     * @param string $start Current local process
     * @param ConnectionsGroupRequest $request Original local group request
     * @return ConnectionsOrder Direct order with a number that never enters the peer topic
     * @throws PeerTransportException When the order cannot be addressed
     */
    public function bindLocalGroup(string $start, ConnectionsGroupRequest $request): ConnectionsOrder
    {
        $order = $request->bind($this->nextId(), $this->localNodeId, $start);
        $this->lastId = $order->id;
        return $order;
    }

    /**
     * @param string $nodeId Recipient whose start was witnessed
     * @param string $start Authenticated process start
     * @param ConnectionsOrderKind $kind Close or page reassessment
     * @param string|int $target Accept key or user id
     * @return ConnectionsOrder Proposed order before the owner admits it
     * @throws PeerTransportException When the address or target is invalid
     */
    public function prepare(string $nodeId, string $start, ConnectionsOrderKind $kind, string|int $target): ConnectionsOrder
    {
        return new ConnectionsOrder(
            $this->nextId(),
            $nodeId,
            $start,
            $kind,
            acceptKey: is_string($target) ? $target : null,
            userId: is_int($target) ? $target : null,
        );
    }

    /** @return int Number available to the next addressed publication */
    public function nextId(): int
    {
        return $this->lastId + 1;
    }

    /**
     * @param ConnectionsOrder $order Next prepared order, admitted in the same turn
     * @return ConnectionsOrder Recorded debt
     * @throws PeerTransportException When the next number has already been assigned
     */
    public function issue(ConnectionsOrder $order): ConnectionsOrder
    {
        if ($order->id !== $this->nextId()) {
            throw new PeerTransportException('The next browser connections order has changed');
        }
        $this->lastId = $order->id;
        $this->orders[$order->id] = $order;
        return $order;
    }

    /**
     * @param string $nodeId Recipient at issue time
     * @param string $start Witnessed process start at issue time
     * @param string $acceptKey Connection whose memberships changed
     * @param int $throughMembershipGeneration Largest generation removed by this order
     * @return ConnectionsOrder Published order for this exact recipient start
     * @throws PeerTransportException When the address or target is invalid
     */
    public function leaveGroups(string $nodeId, string $start, string $acceptKey, int $throughMembershipGeneration): ConnectionsOrder
    {
        $order = new ConnectionsOrder(
            ++$this->lastId,
            $nodeId,
            $start,
            ConnectionsOrderKind::LeaveGroups,
            $acceptKey,
            throughMembershipGeneration: $throughMembershipGeneration,
        );
        $this->orders[$order->id] = $order;
        return $order;
    }

    /**
     * @param string $nodeId Recipient of unbound requests
     * @return bool Whether a direct start must be bound before serving the first picture
     */
    public function hasUnboundRequests(string $nodeId): bool
    {
        return isset($this->unbound[$nodeId]);
    }

    /**
     * @param string $nodeId Recipient whose first snapshot still awaits binding
     * @return array{ConnectionsOrderKind, string|int, bool}|ConnectionsGroupRequest|ConnectionsPageReleaseRequest|null Head, kept until issue commits
     */
    public function unboundHead(string $nodeId): array|ConnectionsGroupRequest|ConnectionsPageReleaseRequest|null
    {
        return ($this->unbound[$nodeId] ?? null)?->bottom();
    }

    /**
     * @param PeerNodeSession $recipient Recipient whose start is authenticated
     * @param ConnectionsOrder $order Next reserved order for the current queue head
     * @throws PeerTransportException When its number is no longer available
     */
    public function bindRequest(PeerNodeSession $recipient, ConnectionsOrder $order): void
    {
        $this->issue($order);
        $request = $this->takeUnboundHead($recipient->nodeId);
        if ($request instanceof ConnectionsGroupRequest) {
            $this->groupRequests[$order->id] = $request;
            $request->notePublished($order);
        }
    }

    /**
     * @param string $nodeId Recipient with a nonempty unbound FIFO
     * @return array{ConnectionsOrderKind, string|int, bool}|ConnectionsGroupRequest|ConnectionsPageReleaseRequest Original queue head
     */
    public function takeUnboundHead(string $nodeId): array|ConnectionsGroupRequest|ConnectionsPageReleaseRequest
    {
        $queue = $this->unbound[$nodeId];
        $request = $queue->dequeue();
        if ($queue->isEmpty()) {
            unset($this->unbound[$nodeId]);
        }
        return $request;
    }

    /**
     * @param PeerNodeSession $publisher Authenticated source of this exact version
     * @param ConnectionsPicture|ConnectionsChange $input Snapshot or consecutive delta
     * @param bool $freeze Whether to yield freeze charges for the whole input without classifying removals first
     * @return Generator<int, ?int, mixed, ConnectionsOrderObservation> Ordinary steps or freeze byte charges before accepting a version
     * @throws PeerTransportException When an old order changes meaning or returns after removal
     */
    public function prepareObservation(PeerNodeSession $publisher, ConnectionsPicture|ConnectionsChange $input, bool $freeze = true): Generator
    {
        $nodeId = $publisher->nodeId;
        $tail = $this->observedTail[$nodeId] ?? 0;
        $previous = $this->observed[$nodeId] ?? null;
        $snapshot = $input instanceof ConnectionsPicture;
        // Keep the resolved prefix for removal. After the first reassessment, the remaining lookups are paid by freeze work.
        $classified = [];
        if (!$freeze && $input instanceof ConnectionsChange) {
            foreach ($input->removeOrders as $id) {
                yield null;
                if (!array_key_exists($id, $classified)) {
                    $classified[$id] = $previous?->all->get($id);
                }
                if ($classified[$id]?->kind->requiresAfterWrites() === true) {
                    $freeze = true;
                    break;
                }
            }
        }

        yield $freeze ? 0 : null;
        if ($snapshot) {
            $orders = $input->copyOrderIndex() ?? new ConnectionsOrderIndex();
            $local = new ConnectionsOrderIndex();
        } else {
            $orders = $previous === null ? new ConnectionsOrderIndex() : clone $previous->all;
            $local = $previous === null ? new ConnectionsOrderIndex() : clone $previous->local;
        }
        foreach ($snapshot ? $input->visitOrders() : $input->putOrders as $order) {
            yield $freeze ? $order->usefulBytes() : null;
            $inVersion = $orders->get($order->id);
            $known = $previous?->all->get($order->id);
            if ($inVersion !== null && !$inVersion->matches($order)
                || ($order->id <= $tail && ($known === null || !$known->matches($order)))) {
                throw new PeerTransportException("Connections order {$order->id} changed meaning or returned");
            }
            $canonical = $known ?? $inVersion ?? $order;
            $orders->replace($order->id, $canonical);
            if ($order->to === $this->localNodeId) {
                $local->replace($order->id, $canonical);
            }
            if (array_key_exists($order->id, $classified)) {
                $classified[$order->id] = $canonical;
            }
        }
        if ($input instanceof ConnectionsChange) {
            foreach ($input->removeOrders as $id) {
                yield $freeze ? strlen((string)$id) : null;
                if (array_key_exists($id, $classified)) {
                    $removed = $classified[$id];
                    // A repeated number in the same delta must leave both indexes unchanged.
                    $classified[$id] = null;
                } else {
                    $removed = $orders->get($id);
                }
                if ($removed !== null) {
                    $orders->remove($removed);
                    if ($removed->to === $this->localNodeId) {
                        $local->remove($removed);
                    }
                }
            }
        }
        return new ConnectionsOrderObservation($orders, $local);
    }

    /**
     * @param PeerNodeSession $publisher Exact publisher of the accepted version
     * @param ConnectionsOrderObservation $orders Completely checked indexes for this publisher start
     */
    public function observe(PeerNodeSession $publisher, ConnectionsOrderObservation $orders): void
    {
        $nodeId = $publisher->nodeId;
        $this->observed[$nodeId] = $orders;
        $this->observedTail[$nodeId] = max($this->observedTail[$nodeId] ?? 0, $orders->all->lastId() ?? 0);
    }

    /**
     * @param PeerNodeSession $publisher Exact source of the accepted picture
     * @return iterable<ConnectionsOrder> Original local candidates in publisher-issued order
     */
    public function addressedOrders(PeerNodeSession $publisher): iterable
    {
        return $this->observedFor($publisher)?->local->orders() ?? [];
    }

    /**
     * @param PeerNodeSession $publisher Authenticated owner of the current copy
     * @param int $id Number in the publisher's process
     * @return ?ConnectionsOrder Stable order instance for the lifetime of the publisher's debt
     */
    public function observedOrder(PeerNodeSession $publisher, int $id): ?ConnectionsOrder
    {
        return $this->observedFor($publisher)?->all->get($id);
    }

    /**
     * @param PeerNodeSession $publisher Authenticated source of the current read
     * @return ?ConnectionsOrderObservation Facts owned by that publisher's process
     */
    private function observedFor(PeerNodeSession $publisher): ?ConnectionsOrderObservation
    {
        $nodeId = $publisher->nodeId;
        return ($this->publisherStarts[$nodeId] ?? null) === $publisher->remoteStart ? ($this->observed[$nodeId] ?? null) : null;
    }

    /**
     * @param PeerNodeSession $publisher Authenticated source of the next connection picture
     * @return ?Generator<int, ConnectionsOrder> Open local orders when the authenticated process has changed
     */
    public function replacedPublisherOrders(PeerNodeSession $publisher): ?Generator
    {
        $start = $this->publisherStarts[$publisher->nodeId] ?? null;
        return $start !== null && $start !== $publisher->remoteStart
            ? ($this->observed[$publisher->nodeId] ?? null)?->local->orders() : null;
    }

    /**
     * @param PeerNodeSession $recipient Newly authenticated recipient of original admission cancellations
     * @return list<int> Cancellation orders whose exact recipient process has gone
     */
    public function settleReplacedAdmissionRecipients(PeerNodeSession $recipient): array
    {
        $removed = [];
        foreach ($this->orders as $order) {
            if ($order->kind === ConnectionsOrderKind::CancelGroupAdmission
                && $order->to === $recipient->nodeId && $order->toStart !== $recipient->remoteStart) {
                $removed[] = $order->id;
                $this->settle($order->id);
            }
        }
        return $removed;
    }

    /**
     * @param PeerNodeSession $publisher Authenticated source of the next connection picture
     * @return list<ConnectionsApplied> Outcomes retired when this is a different process
     */
    public function beginPublisher(PeerNodeSession $publisher): array
    {
        $nodeId = $publisher->nodeId;
        $previous = $this->publisherStarts[$nodeId] ?? null;
        $this->publisherStarts[$nodeId] = $publisher->remoteStart;
        if ($previous === null || $previous === $publisher->remoteStart) {
            return [];
        }
        $records = array_values($this->applied[$nodeId] ?? []);
        unset($this->applied[$nodeId], $this->observed[$nodeId], $this->observedTail[$nodeId]);
        return $records;
    }

    /**
     * @param int $id Number confirmed by the addressed node
     * @return ?ConnectionsGroupRequest Original wait, to be notified after the removal is published
     */
    public function settle(int $id): ?ConnectionsGroupRequest
    {
        $request = $this->groupRequests[$id] ?? null;
        unset($this->orders[$id], $this->groupRequests[$id]);
        return $request;
    }

    /** @param ConnectionsApplied $record Locally completed effect */
    public function markApplied(ConnectionsApplied $record): void
    {
        $this->applied[$record->originNodeId][$record->id] ??= $record;
    }

    /** @param ConnectionsApplied $record Outcome no longer owed to its publisher */
    public function forgetApplied(ConnectionsApplied $record): void
    {
        unset($this->applied[$record->originNodeId][$record->id]);
        if (($this->applied[$record->originNodeId] ?? null) === []) {
            unset($this->applied[$record->originNodeId]);
        }
    }
}

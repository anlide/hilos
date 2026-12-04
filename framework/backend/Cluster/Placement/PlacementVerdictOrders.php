<?php

declare(strict_types=1);

namespace Hilos\Cluster\Placement;

use Hilos\Cluster\Peer\PeerCleanup;

/** Exact IPC request memberships ordered by address, worker term, issuing leader, sequence and request. */
final class PlacementVerdictOrders
{
    private readonly PlacementProofMap $orders;

    /** @param PeerCleanup $cleanup Master queue for superseded ranges */
    public function __construct(private readonly PeerCleanup $cleanup)
    {
        $this->orders = new PlacementProofMap();
    }

    /**
     * @param PlacementAsk $ask Exact request whose outcome is observed
     * @param PlacementId $order Worker order admitted by the FIFO
     * @return string Stable membership key for the guard and its terminal
     */
    public static function key(PlacementAsk $ask, PlacementId $order): string
    {
        return self::address($ask->agentId) . self::worker($order) . pack('J', spl_object_id($ask));
    }

    /**
     * @param string $agentId Address whose IPC head asked for placement
     * @param string $key Exact request and worker order
     * @param PlacementId $order Original FIFO order
     */
    public function accept(string $agentId, string $key, PlacementId $order): void
    {
        $prefix = self::address($agentId);
        $this->orders->set($key, $order);
        $checked = $this->orders->get($prefix);
        if ($checked !== null && !$checked->placementId->precedes($order)) {
            $this->orders->set($prefix, null);
        }
    }

    /**
     * @param string $key Exact request and worker order
     * @return bool Whether that admitted request still belongs to this authority
     */
    public function contains(string $key): bool
    {
        return $this->orders->get($key) !== null;
    }

    /**
     * @param string $agentId Address whose original request has ended
     * @param string $key Exact registration
     */
    public function remove(string $agentId, string $key): void
    {
        $this->orders->set($key, null);
        if (!$this->hasAddress($agentId)) {
            $this->orders->set(self::address($agentId), null);
        }
    }

    /**
     * @param string $agentId Address in the newly accepted view
     * @return bool Whether any admitted IPC request still observes the address
     */
    public function hasAddress(string $agentId): bool
    {
        $prefix = self::address($agentId);
        $first = $this->orders->successor($prefix);
        return $first !== null && str_starts_with($first, $prefix);
    }

    /**
     * Keep orders in later terms, and later sequences of this term's issuing leader.
     * An equal order also survives on its own local worker. A repeated confirmation costs one lookup.
     *
     * @param string $agentId Address of the confirmed worker
     * @param PlacementRecord $record Confirmed worker record carrying its host and order
     * @param bool $local Whether this node is the confirmed host
     */
    public function confirm(string $agentId, PlacementRecord $record, bool $local): void
    {
        $prefix = self::address($agentId);
        $order = $record->placementId;
        $checked = $this->orders->get($prefix);
        if ($checked?->nodeId === $record->nodeId && $order->equals($checked->placementId)) {
            return;
        }
        // The first cut also withdraws the previous checked-view marker at the bare address key.
        $this->orders->retire($this->cleanup, $prefix, $prefix . self::worker($order) . ($local ? '' : "\xff"));
        $term = $prefix . pack('J', $order->term);
        $this->orders->retire($this->cleanup, $term . bin2hex($order->leaderNodeId) . "\1", $term . "\xff");
        if ($this->hasAddress($agentId)) {
            $this->orders->set($prefix, $record);
        }
    }

    /** @param ?string $agentId Address being revoked, or null for a new authority */
    public function forget(?string $agentId = null): void
    {
        $prefix = $agentId === null ? null : self::address($agentId);
        $this->orders->retire($this->cleanup, $prefix, $prefix === null ? null : $prefix . "\xff");
    }

    /**
     * @param string $agentId Agent address, including any index
     * @return string Prefix-free address component of a binary membership key
     */
    public static function address(string $agentId): string
    {
        return bin2hex($agentId) . "\0";
    }

    /**
     * @param PlacementId $order Original or confirmed worker order
     * @return string Sortable worker component, with a terminated leader between the two nonnegative integers
     */
    private static function worker(PlacementId $order): string
    {
        return pack('J', $order->term) . bin2hex($order->leaderNodeId) . "\0" . pack('J', $order->sequence);
    }
}

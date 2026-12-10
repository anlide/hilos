<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;

/** Storage already validated by its JSON collection cursor and ready to move into a freeze fact. */
final class FreezeWireStorage
{
    /**
     * @internal Owned by the receive cursor until a matching freeze value takes it.
     * @param FreezeWireShape $shape Shape validated while reading
     * @param array<array-key, mixed>|FreezeIssuerHistory $items Entries held in original order
     * @param array<array-key, mixed>|FreezeStringIndex $index Temporary or published membership index
     * @param Closure(Generator<int, ?int>): void $retire Schedules the abandoned collection for retirement
     */
    public function __construct(
        private readonly FreezeWireShape $shape,
        private array|FreezeIssuerHistory $items,
        private array|FreezeStringIndex $index,
        Closure $retire,
    ) {
        FreezePayloadRetirement::bind($this, $retire);
    }

    /** Retires indexes and entries that the published value did not take. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, is_array($this->items) ? $this->items : [], is_array($this->index) ? $this->index : []);
    }

    /**
     * @param FreezeWireShape $shape Collection required by the receiving fact
     * @return array<array-key, mixed> Validated values handed to the receiving fact
     * @throws PeerTransportException When the wire carried a different collection
     */
    public function takeItems(FreezeWireShape $shape): array
    {
        $this->requireShape($shape);
        $items = $this->items;
        $this->items = [];

        if (!is_array($items)) {
            throw new PeerTransportException('Use the prepared issuer history for released-through ordinals');
        }
        return $items;
    }

    /**
     * @return array<string|int, int>|FreezeIssuerHistory Validated ordinal history
     * @throws PeerTransportException When the wire carried a different collection
     */
    public function takeIssuers(): array|FreezeIssuerHistory
    {
        $this->requireShape(FreezeWireShape::Issuers);
        $items = $this->items;
        $this->items = [];

        return $items;
    }

    /**
     * @param FreezeWireShape $shape Collection required by the receiving fact
     * @return array<array-key, mixed>|FreezeStringIndex Validated membership index handed to the receiving fact
     * @throws PeerTransportException When the wire carried a different collection
     */
    public function takeIndex(FreezeWireShape $shape): array|FreezeStringIndex
    {
        $this->requireShape($shape);
        $index = $this->index;
        $this->index = [];

        return $index;
    }

    /**
     * @param FreezeWireShape $shape Shape required by the receiving fact
     * @throws PeerTransportException When the wire carried a different collection
     */
    private function requireShape(FreezeWireShape $shape): void
    {
        if ($this->shape !== $shape) {
            throw new PeerTransportException('Invalid collection in freeze JSON');
        }
    }
}

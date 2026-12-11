<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;

/** The topic owner's browser connections, outstanding orders, and applied records. */
final class ConnectionsPicture extends ConnectionsPayload implements PeerTopicPicture
{
    public const string FIELD_ACCEPT_KEYS = 'acceptKeys';
    public const string FIELD_ORDERS = 'orders';
    public const string FIELD_APPLIED = 'applied';

    protected const array LIST_FIELDS = [
        self::FIELD_ACCEPT_KEYS => false,
        self::FIELD_ORDERS => true,
        self::FIELD_APPLIED => true,
    ];

    /** @var list<ConnectionsOrder> Outstanding orders sorted by id */
    public array $orders {
        get => iterator_to_array($this->visitOrders(), preserve_keys: false);
    }

    /** @var list<ConnectionsApplied> Applied records, each with a distinct key */
    public array $applied {
        get => array_values($this->byKey);
    }

    private readonly ?ConnectionsOrderIndex $byId;

    /** @var list<ConnectionsOrder> Decoded reassessment snapshot entries awaiting their local order check */
    private readonly array $decodedOrders;

    /** @var array<string, ConnectionsApplied> Applied records by exact publisher coordinates */
    private readonly array $byKey;

    /**
     * @param list<string> $acceptKeys Connections held by the owner
     * @param list<ConnectionsOrder>|ConnectionsOrderIndex $orders Outstanding orders or their prepared index
     * @param array<array-key, ConnectionsApplied> $applied Orders from other publishers already applied here
     * @param bool $indexedApplied Whether the applied records are already keyed by their coordinates
     * @param bool $deferOrderIndex Whether native acceptance will build a received reassessment snapshot's index
     * @throws PeerTransportException When the picture assigns conflicting meanings to an order number
     */
    public function __construct(
        public readonly array $acceptKeys, array|ConnectionsOrderIndex $orders = [], array $applied = [],
        bool $indexedApplied = false, bool $deferOrderIndex = false,
    ) {
        if ($deferOrderIndex && is_array($orders)
            && array_any($orders, static fn (ConnectionsOrder $order): bool => $order->kind->requiresAfterWrites())) {
            $this->byId = null;
            $this->decodedOrders = $orders;
        } else {
            $this->byId = is_array($orders) ? self::indexOrders($orders) : $orders;
            $this->decodedOrders = [];
        }

        if (!$indexedApplied) {
            $byKey = [];
            foreach ($applied as $record) {
                $byKey[$record->key()] = $record;
            }
            $applied = $byKey;
        }
        $this->byKey = $applied;
    }

    /**
     * @param int $id Number in the publisher's process
     * @return ?ConnectionsOrder Current order with that number
     */
    public function order(int $id): ?ConnectionsOrder
    {
        return $this->byId === null
            ? array_find($this->decodedOrders, static fn (ConnectionsOrder $order): bool => $order->id === $id)
            : $this->byId->get($id);
    }

    /** @return Generator<int, ConnectionsOrder> Open orders without materializing another list */
    public function visitOrders(): Generator
    {
        if ($this->byId !== null) {
            yield from $this->byId->orders();
        } else {
            foreach ($this->decodedOrders as $order) {
                yield $order->id => $order;
            }
        }
    }

    /** @return bool Whether a snapshot needs a preceding RT barrier */
    public function carriesReassessment(): bool
    {
        return $this->byId === null || $this->byId->reassessments > 0;
    }

    /** @return ?ConnectionsOrderIndex Writable copy of the prepared branches, absent for decoded reassessment orders */
    public function copyOrderIndex(): ?ConnectionsOrderIndex
    {
        return $this->byId === null ? null : clone $this->byId;
    }

    /**
     * @param ConnectionsApplied $record Exact coordinates of a recorded outcome
     * @return ?ConnectionsApplied Matching outcome still in this picture
     */
    public function appliedRecord(ConnectionsApplied $record): ?ConnectionsApplied
    {
        return $this->byKey[$record->key()] ?? null;
    }

    /**
     * @param PeerTopicChange $change Index openings and closings, order changes and applied records
     * @param ?ConnectionsOrderIndex $prepared Already validated new orders, including removals
     * @return self Connections at the next version
     * @throws PeerTransportException When the change belongs to another topic or changes an order's meaning
     */
    public function withChange(PeerTopicChange $change, ?ConnectionsOrderIndex $prepared = null): self
    {
        if (!$change instanceof ConnectionsChange) {
            throw new PeerTransportException('Connections picture requires a connections change');
        }

        if ($prepared === null) {
            $prepared = $this->copyOrderIndex() ?? self::indexOrders($this->decodedOrders);
            foreach ($change->putOrders as $order) {
                $known = $prepared->get($order->id);
                if ($known !== null && !$known->matches($order)) {
                    throw new PeerTransportException("Connections order {$order->id} changed meaning");
                }
                $prepared->replace($order->id, $known ?? $order);
            }
            foreach ($change->removeOrders as $id) {
                $prepared->replace($id, null);
            }
        }

        $applied = $this->byKey;
        foreach ($change->putApplied as $record) {
            $applied[$record->key()] = $record;
        }
        foreach ($change->removeApplied as $record) {
            unset($applied[$record->key()]);
        }

        $keys = $this->acceptKeys;
        if ($change->opened !== [] || $change->closed !== []) {
            $keys = array_values(array_diff(array_unique([...$keys, ...$change->opened]), $change->closed));
        }
        return new self($keys, $prepared, $applied, indexedApplied: true);
    }

    /**
     * @param ConnectionsOrderIndex $orders Fully checked snapshot index with canonical order identities
     * @return self The same picture with the checked order index
     * @throws PeerTransportException Never: the order index already passed validation
     */
    public function withOrderIndex(ConnectionsOrderIndex $orders): self
    {
        return new self($this->acceptKeys, $orders, $this->byKey, indexedApplied: true);
    }

    /**
     * @param self $previous Accepted picture on the same publisher session
     * @throws PeerTransportException When this picture changes a known order's meaning
     */
    public function requireUnchangedOrders(self $previous): void
    {
        foreach ($this->visitOrders() as $id => $order) {
            $known = $previous->order($id);
            if ($known !== null && !$known->matches($order)) {
                throw new PeerTransportException("Connections order {$id} changed meaning");
            }
        }
    }

    /** @return array<string, mixed> Complete connection picture */
    public function toArray(): array
    {
        return [
            self::FIELD_ACCEPT_KEYS => $this->acceptKeys,
            self::FIELD_ORDERS => array_map(static fn (ConnectionsOrder $order): array => $order->toArray(), $this->orders),
            self::FIELD_APPLIED => array_map(static fn (ConnectionsApplied $record): array => $record->toArray(), $this->applied),
        ];
    }

    /**
     * @param array<string, mixed> $data Complete picture from the owner
     * @param bool $deferOrderIndex Whether native acceptance will build a received reassessment snapshot's index
     * @return static Restored connection picture
     * @throws PeerTransportException When a required list or any of its entries is invalid
     */
    public static function fromArray(array $data, bool $deferOrderIndex = false): static
    {
        return new static(
            PeerDTO::readAcceptKeys($data, self::FIELD_ACCEPT_KEYS, 'picture'),
            self::readRecords($data, self::FIELD_ORDERS, ConnectionsOrder::class),
            self::readRecords($data, self::FIELD_APPLIED, ConnectionsApplied::class),
            deferOrderIndex: $deferOrderIndex,
        );
    }

    /**
     * @param list<ConnectionsOrder> $orders Complete list of outstanding orders
     * @return ConnectionsOrderIndex Checked, ordered snapshot index
     * @throws PeerTransportException When the picture assigns conflicting meanings to an order number
     */
    private static function indexOrders(array $orders): ConnectionsOrderIndex
    {
        $index = new ConnectionsOrderIndex();
        foreach ($orders as $order) {
            $known = $index->get($order->id);
            if ($known !== null && !$known->matches($order)) {
                throw new PeerTransportException("Connections order {$order->id} changed meaning");
            }
            $index->replace($order->id, $order);
        }
        return $index;
    }
}

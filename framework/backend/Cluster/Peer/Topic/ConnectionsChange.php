<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;

/** The changes to connections, orders and applied records at one version. */
final class ConnectionsChange extends ConnectionsPayload implements PeerTopicChange
{
    public const string FIELD_OPENED = 'opened';
    public const string FIELD_CLOSED = 'closed';
    public const string FIELD_PUT_ORDERS = 'putOrders';
    public const string FIELD_REMOVE_ORDERS = 'removeOrders';
    public const string FIELD_PUT_APPLIED = 'putApplied';
    public const string FIELD_REMOVE_APPLIED = 'removeApplied';

    protected const array LIST_FIELDS = [
        self::FIELD_OPENED => false,
        self::FIELD_CLOSED => false,
        self::FIELD_PUT_ORDERS => true,
        self::FIELD_REMOVE_ORDERS => false,
        self::FIELD_PUT_APPLIED => true,
        self::FIELD_REMOVE_APPLIED => true,
    ];

    /**
     * @param list<string> $opened Newly held accept keys
     * @param list<string> $closed Accept keys the owner no longer holds
     * @param list<ConnectionsOrder> $putOrders Orders added to the picture
     * @param list<int> $removeOrders Numbers removed from this publisher's orders
     * @param list<ConnectionsApplied> $putApplied Applied records added to the picture
     * @param list<ConnectionsApplied> $removeApplied Exact applied records removed from the picture
     * @param bool $freezeTransport Local accounting mark for an original window publication
     */
    public function __construct(
        public readonly array $opened,
        public readonly array $closed,
        public readonly array $putOrders = [],
        public readonly array $removeOrders = [],
        public readonly array $putApplied = [],
        public readonly array $removeApplied = [],
        public readonly bool $freezeTransport = false,
    ) {
    }

    /** @return bool Whether there is no fact to publish at a new version */
    public function isEmpty(): bool
    {
        return $this->opened === [] && $this->closed === [] && $this->putOrders === [] && $this->removeOrders === []
            && $this->putApplied === [] && $this->removeApplied === [];
    }

    /** @return bool Whether a newly added order needs a preceding RT barrier */
    public function carriesReassessment(): bool
    {
        return array_any($this->putOrders, static fn (ConnectionsOrder $order): bool => $order->kind->requiresAfterWrites());
    }

    /** @return array<string, mixed> Change to the owner's connection picture */
    public function toArray(): array
    {
        return [
            self::FIELD_OPENED => $this->opened,
            self::FIELD_CLOSED => $this->closed,
            self::FIELD_PUT_ORDERS => array_map(static fn (ConnectionsOrder $order): array => $order->toArray(), $this->putOrders),
            self::FIELD_REMOVE_ORDERS => $this->removeOrders,
            self::FIELD_PUT_APPLIED => array_map(static fn (ConnectionsApplied $record): array => $record->toArray(), $this->putApplied),
            self::FIELD_REMOVE_APPLIED => array_map(static fn (ConnectionsApplied $record): array => $record->toArray(), $this->removeApplied),
        ];
    }

    /**
     * @param array<string, mixed> $data Change from the owner
     * @return static Restored connection change
     * @throws PeerTransportException When a required list or any of its entries is invalid
     */
    public static function fromArray(array $data): static
    {
        $opened = PeerDTO::readAcceptKeys($data, self::FIELD_OPENED, 'change');
        $closed = PeerDTO::readAcceptKeys($data, self::FIELD_CLOSED, 'change');
        $orders = self::readRecords($data, self::FIELD_PUT_ORDERS, ConnectionsOrder::class);
        ConnectionsOrder::index($orders);
        $applied = ConnectionsApplied::index(self::readRecords($data, self::FIELD_PUT_APPLIED, ConnectionsApplied::class));
        $removed = ConnectionsApplied::index(self::readRecords($data, self::FIELD_REMOVE_APPLIED, ConnectionsApplied::class));

        return new static(
            $opened,
            $closed,
            $orders,
            self::readRemovedOrders($data),
            array_values($applied),
            array_values($removed),
        );
    }

    /**
     * @param array<string, mixed> $data Change from the owner
     * @return list<int> Positive order numbers to remove
     * @throws PeerTransportException When the list or any order number is invalid
     */
    private static function readRemovedOrders(array $data): array
    {
        $ids = self::readList($data, self::FIELD_REMOVE_ORDERS);
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new PeerTransportException('Removed connections orders must have positive integer ids');
            }
        }

        return $ids;
    }
}

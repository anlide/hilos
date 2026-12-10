<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\DTO;

use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\PeerFrameDelivery;
use Hilos\Cluster\Peer\PeerLane;
use Hilos\Cluster\Peer\Topic\FreezePayloadRetirement;
use Hilos\Core\Page\DTO\PageAccessReassessConnectionsSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Socket\DeliveryClass;
use Throwable;

/**
 * Carries a page access re-decision announcement verbatim to every other node.
 *
 * Slaves receive it too: the page subscription mirror lives in a worker of the node
 * serving the page's agent. The receiver writes to its workers on arrival and never
 * forwards the frame (HIL-1306).
 */
final class PeerPageAccessReassessDTO extends PeerDTO
{
    /** @var string Wire message type for a cross-node page access re-decision */
    public const string MESSAGE_TYPE = 'peer_page_access_reassess';

    /** @var string Payload key: node that announced the re-decision */
    public const string FIELD_ORIGIN_NODE_ID = 'originNodeId';

    /** @var string Payload key: serialized announcement */
    public const string FIELD_SIGNAL = 'signal';

    /**
     * @param string $originNodeId Id of the announcing node
     * @param SignalDTO $signal Page access re-decision announcement
     */
    public function __construct(
        public readonly string $originNodeId,
        public readonly SignalDTO $signal,
    ) {
    }

    /**
     * @return string Wire message type
     */
    public function getType(): string
    {
        return self::MESSAGE_TYPE;
    }

    /**
     * @return PeerFrameDelivery Delivery of the page access reassess frame
     */
    public static function delivery(): PeerFrameDelivery
    {
        return new PeerFrameDelivery(DeliveryClass::State, PeerLane::Control, afterWrites: true, orderGroups: []);
    }

    /**
     * @return array<string, mixed> Wire payload
     */
    public function toArray(): array
    {
        return [
            self::TYPE => self::MESSAGE_TYPE,
            self::FIELD_ORIGIN_NODE_ID => $this->originNodeId,
            self::FIELD_SIGNAL => $this->signal->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Wire payload
     * @return static Restored frame
     * @throws PeerTransportException When the origin or inner signal is malformed
     */
    public static function fromArray(array $data): static
    {
        return static::fromSignalFields($data);
    }

    /**
     * @param array<string, mixed> $data Completed native wire fields
     * @param object $reader Reader with the native retirement owner bound before decoding
     * @return Generator<int, int, mixed, static> One visit per connection before the common envelope factory
     * @throws PeerTransportException When the origin or inner signal is malformed
     */
    public static function fromStreamedFields(array $data, object $reader): Generator
    {
        $signal = $data[self::FIELD_SIGNAL] ?? null;
        $prepared = null;
        if (is_array($signal) && ($signal[SignalDTO::FIELD_DATA_TYPE] ?? null) === PageAccessReassessConnectionsSignalData::class
            && is_array($signal[SignalDTO::FIELD_DATA] ?? null)) {
            $keys = $signal[SignalDTO::FIELD_DATA][PageAccessReassessConnectionsSignalData::acceptKeys] ?? null;
            if (is_array($keys)) {
                $accepted = [];
                try {
                    foreach ($keys as $key) {
                        yield 0;
                        if (is_string($key) && $key !== '') {
                            $accepted[] = $key;
                        }
                    }
                    $prepared = new PageAccessReassessConnectionsSignalData($accepted);
                    $retire = FreezePayloadRetirement::owner($reader);
                    if ($retire !== null) {
                        FreezePayloadRetirement::bind($prepared, $retire);
                    }
                    $accepted = [];
                } finally {
                    if ($accepted !== []) {
                        FreezePayloadRetirement::release($reader, $accepted);
                    }
                }
            }
        }
        yield 0;
        return static::fromSignalFields($data, $prepared);
    }

    /**
     * @param array<string, mixed> $data Completed wire fields
     * @param ?PageAccessReassessConnectionsSignalData $prepared Already visited connection list
     * @return static Restored frame
     * @throws PeerTransportException When the origin or inner signal is malformed
     */
    private static function fromSignalFields(array $data, ?PageAccessReassessConnectionsSignalData $prepared = null): static
    {
        $originNodeId = $data[self::FIELD_ORIGIN_NODE_ID] ?? null;
        if (!is_string($originNodeId) || $originNodeId === '') {
            throw new PeerTransportException('Peer page access re-decision is missing the origin node id');
        }

        $signalRaw = $data[self::FIELD_SIGNAL] ?? null;
        if (!is_array($signalRaw)) {
            throw new PeerTransportException('Peer page access re-decision is missing the inner signal payload');
        }

        try {
            $signal = SignalDTO::fromArray($signalRaw, $prepared);
        } catch (Throwable $e) {
            throw new PeerTransportException('Peer page access re-decision carries a malformed inner signal: ' . $e->getMessage());
        }

        return new static($originNodeId, $signal);
    }
}

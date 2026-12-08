<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerSignalDTO;
use Hilos\Cluster\Peer\DTO\PeerUploadReserveDTO;

/** Upload bytes ready for admission, with the receipt that covers a reserved portion. */
final readonly class PeerPackedUpload
{
    /**
     * @param string $json Serialized payload before the stream adds its positions
     * @param ?string $receiptId Source receipt for a reserved signal
     */
    private function __construct(public string $json, public ?string $receiptId, public bool $reserve)
    {
    }

    /**
     * @param PeerDTO $frame Upload control or reserved signal
     * @param ?string $json Payload already packed by a sender
     * @return self Packed upload ready for its session
     * @throws PeerTransportException When the frame cannot be encoded
     */
    public static function pack(PeerDTO $frame, ?string $json = null): self
    {
        $json ??= $frame->toJson();
        if ($json === PeerDTO::JSON_ENCODING_FAILURE) {
            throw new PeerTransportException("Peer send refused: JSON encoding failed in the {$frame->getType()} upload");
        }
        $receiptId = $frame instanceof PeerSignalDTO ? $frame->uploadReservation?->receiptId : null;
        return new self($json, $receiptId, $frame instanceof PeerUploadReserveDTO);
    }
}

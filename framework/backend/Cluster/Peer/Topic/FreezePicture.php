<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The freeze intent and locally applied fact last published by one node. */
final class FreezePicture extends FreezePayload implements PeerTopicPicture
{
    public const string FIELD_INTENT = 'intent';
    public const string FIELD_APPLIED = 'applied';

    /**
     * @param ?FreezeIntent $intent Authority last declared by this owner, if any
     * @param ?FreezeApplied $applied Local effect last confirmed by this owner, if any
     */
    public function __construct(
        public readonly ?FreezeIntent $intent,
        public readonly ?FreezeApplied $applied,
    ) {
    }

    /**
     * @param PeerTopicChange $change One newly published fact
     * @return self Picture carrying that fact alongside the unchanged one
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof FreezeChange) {
            throw new PeerTransportException('Freeze picture requires a freeze change');
        }

        return $change->kind === FreezeChange::KIND_INTENT
            ? new self($change->value, $this->applied)
            : new self($this->intent, $change->value);
    }

    /** @return array<string, mixed> Complete freeze picture */
    public function toArray(): array
    {
        return [
            self::FIELD_INTENT => $this->intent?->toArray(),
            self::FIELD_APPLIED => $this->applied?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Picture supplied by the topic owner
     * @return static Restored freeze picture
     * @throws PeerTransportException When a fact is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $intent = self::requireNullableArray($data, self::FIELD_INTENT);
            $applied = self::requireNullableArray($data, self::FIELD_APPLIED);
            return new static(
                $intent === null ? null : FreezeIntent::fromArray($intent),
                $applied === null ? null : FreezeApplied::fromArray($applied),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}

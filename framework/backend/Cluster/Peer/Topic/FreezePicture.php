<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The freeze intent, local effect and window input last published by one node. */
final class FreezePicture extends FreezePayload implements PeerTopicPicture
{
    public const string FIELD_INTENT = 'intent';
    public const string FIELD_APPLIED = 'applied';
    public const string FIELD_WINDOW_INPUT = 'windowInput';

    /**
     * @param ?FreezeIntent $intent Authority last declared by this owner, if any
     * @param ?FreezeApplied $applied Local effect last confirmed by this owner, if any
     * @param ?FreezeWindowInput $windowInput Local window facts for an occupied generation, if any
     */
    public function __construct(
        public readonly ?FreezeIntent $intent,
        public readonly ?FreezeApplied $applied,
        public readonly ?FreezeWindowInput $windowInput = null,
    ) {
    }

    /**
     * @param PeerTopicChange $change One newly published fact
     * @return self Picture carrying that fact alongside the unchanged facts
     * @throws PeerTransportException When the change belongs to another topic
     */
    public function withChange(PeerTopicChange $change): self
    {
        if (!$change instanceof FreezeChange) {
            throw new PeerTransportException('Freeze picture requires a freeze change');
        }

        return match ($change->kind) {
            FreezeChange::KIND_INTENT => new self($change->value, $this->applied, $this->windowInput),
            FreezeChange::KIND_APPLIED => new self($this->intent, $change->value, $this->windowInput),
            FreezeChange::KIND_WINDOW_INPUT => new self($this->intent, $this->applied, $change->value),
        };
    }

    /** @return array<string, mixed> Freeze picture */
    public function toArray(): array
    {
        return [
            self::FIELD_INTENT => $this->intent?->toArray(),
            self::FIELD_APPLIED => $this->applied?->toArray(),
            self::FIELD_WINDOW_INPUT => $this->windowInput?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Freeze picture supplied by the topic owner
     * @return static Restored freeze picture
     * @throws PeerTransportException When a fact is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $intent = self::requireNullableArray($data, self::FIELD_INTENT);
            $applied = self::requireNullableArray($data, self::FIELD_APPLIED);
            $input = self::requireNullableArray($data, self::FIELD_WINDOW_INPUT);
            return new static(
                $intent === null ? null : FreezeIntent::fromArray($intent),
                $applied === null ? null : FreezeApplied::fromArray($applied),
                $input === null ? null : FreezeWindowInput::fromArray($input),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}

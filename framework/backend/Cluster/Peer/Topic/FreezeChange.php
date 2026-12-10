<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The replacement for one freeze fact, including clearing it. */
final class FreezeChange extends FreezePayload implements PeerTopicChange
{
    public const string FIELD_KIND = 'kind';
    public const string FIELD_VALUE = 'value';
    public const string KIND_INTENT = FreezePicture::FIELD_INTENT;
    public const string KIND_APPLIED = FreezePicture::FIELD_APPLIED;
    public const string KIND_WINDOW_INPUT = FreezePicture::FIELD_WINDOW_INPUT;

    /**
     * @param string $kind Fact that changes
     * @param FreezeIntent|FreezeApplied|FreezeWindowInput|null $value Replacement value or an explicit null
     * @throws PeerTransportException When the kind is unknown or does not describe the value
     */
    public function __construct(
        public readonly string $kind,
        public readonly FreezeIntent|FreezeApplied|FreezeWindowInput|null $value,
    ) {
        $matches = match ($kind) {
            self::KIND_INTENT => $value === null || $value instanceof FreezeIntent,
            self::KIND_APPLIED => $value === null || $value instanceof FreezeApplied,
            self::KIND_WINDOW_INPUT => $value === null || $value instanceof FreezeWindowInput,
            default => false,
        };
        if (!$matches) {
            throw new PeerTransportException('Freeze change kind does not match its value');
        }
    }

    /** @return array<string, mixed> Tagged replacement on the wire */
    public function toArray(): array
    {
        return [self::FIELD_KIND => $this->kind, self::FIELD_VALUE => $this->value?->toArray()];
    }

    /**
     * @param array<string, mixed> $data Change supplied by the topic owner
     * @return static Restored replacement
     * @throws PeerTransportException When the kind or value is missing or malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $kind = self::requireString($data, self::FIELD_KIND);
            $value = self::requireNullableArray($data, self::FIELD_VALUE);
            return new static($kind, $value === null ? null : match ($kind) {
                self::KIND_INTENT => FreezeIntent::fromArray($value),
                self::KIND_APPLIED => FreezeApplied::fromArray($value),
                self::KIND_WINDOW_INPUT => FreezeWindowInput::fromArray($value),
                default => throw new PeerTransportException('Unknown freeze change kind'),
            });
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}

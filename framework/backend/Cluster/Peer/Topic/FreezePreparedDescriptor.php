<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\Runtime\RtRowValues;

/** Generation descriptor with its nonblank fields validated before target assembly. */
final readonly class FreezePreparedDescriptor
{
    /** Short local fields can be compared together within one freeze work step. */
    private const int SHORT_FIELD_BYTES = 128;

    public const array REQUIRED_TEXT = [
        ProtectedModeQuiesceData::freezeId,
        ProtectedModeQuiesceData::operation,
        ProtectedModeQuiesceData::initiatorAgentType,
    ];

    /** @param ProtectedModeQuiesceData $value Descriptor shared with the runtime and older decisions */
    private function __construct(public ProtectedModeQuiesceData $value)
    {
    }

    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->value->toArray());
    }

    /** @return bool Whether a field requires a portioned RT update */
    public function hasLongText(): bool
    {
        foreach ($this->textFields() as $field) {
            if ($field !== null && strlen($field) > self::SHORT_FIELD_BYTES) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param RtRowValues $installed Installed generation
     * @return ?bool Exact short comparison, or null when the incoming generation needs a cursor
     */
    public function matchesShortGeneration(RtRowValues $installed): ?bool
    {
        return strlen($this->value->freezeId) <= self::SHORT_FIELD_BYTES
            ? $installed->shortText(self::SHORT_FIELD_BYTES) === $this->value->freezeId : null;
    }

    /**
     * @param self $other Separately accepted descriptor
     * @return ?bool Whether the generations match, or null when the equal-length IDs need a cursor
     */
    public function generationMatchesBriefly(self $other): ?bool
    {
        if ($this->value === $other->value) {
            return true;
        }
        $length = strlen($this->value->freezeId);
        if ($length !== strlen($other->value->freezeId)) {
            return false;
        }

        return $length <= self::SHORT_FIELD_BYTES ? $this->value->freezeId === $other->value->freezeId : null;
    }

    /**
     * @param self $other Proposed replacement for this descriptor
     * @return ?bool Exact verdict for short local values, or null when it needs a cursor
     */
    public function matchesBriefly(self $other): ?bool
    {
        if ($this->value === $other->value) {
            return true;
        }
        $long = false;
        foreach ($this->textFields() as $key => $left) {
            $right = $other->value->{$key};
            if (($left === null) !== ($right === null) || ($left !== null && $right !== null && strlen($left) !== strlen($right))) {
                return false;
            }
            if ($left !== null && strlen($left) > self::SHORT_FIELD_BYTES) {
                $long = true;
            } elseif ($left !== $right) {
                return false;
            }
        }
        if ($this->value->initiatorAgentIndex !== $other->value->initiatorAgentIndex) {
            return false;
        }

        return $long ? null : true;
    }

    /**
     * @param ProtectedModeQuiesceData $other Other complete descriptor or local runtime equivalent
     * @return Generator<int, int, mixed, bool> Exact comparison in bounded fragments
     */
    public function matches(ProtectedModeQuiesceData $other): Generator
    {
        if ($this->value === $other) {
            return true;
        }
        if ($this->value->initiatorAgentIndex !== $other->initiatorAgentIndex) {
            return false;
        }
        foreach ($this->textFields() as $key => $left) {
            $right = $other->{$key};
            if ($left === null || $right === null) {
                if ($left !== $right) {
                    return false;
                }
            } elseif (!(yield from FreezeScannedText::equal($left, $right))) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, ?string> Text fields of the descriptor, including nullable initiator fields */
    private function textFields(): array
    {
        return [
            ProtectedModeQuiesceData::freezeId => $this->value->freezeId,
            ProtectedModeQuiesceData::operation => $this->value->operation,
            ProtectedModeQuiesceData::initiatorAgentType => $this->value->initiatorAgentType,
            ProtectedModeQuiesceData::initiatorNodeId => $this->value->initiatorNodeId,
            ProtectedModeQuiesceData::initiatorSessionTokenHash => $this->value->initiatorSessionTokenHash,
            ProtectedModeQuiesceData::freezeAttemptId => $this->value->freezeAttemptId,
        ];
    }

    /**
     * @param string $generation Fresh generation minted by the local issuer
     * @param ?string $session Optional browser session carried into the next round
     * @param ?string $attempt Enable attempt behind the next generation
     * @return self Descriptor preserving the prepared operation and initiator identity
     */
    public function nextRound(string $generation, ?string $session, ?string $attempt): self
    {
        return new self($this->value->withInitiatorSessionTokenHash($session)->withFreezeId($generation)->withFreezeAttemptId($attempt));
    }

    /**
     * @param array<string, mixed> $fields Original bounded set of record fields
     * @param array<string, bool> $hasText Nonblank verdict for each required string
     * @param Closure(Generator<int, ?int>): void $retire Receives storage on cancellation or replacement
     * @return self Prepared descriptor
     * @throws PeerTransportException When the descriptor is missing a nonblank field
     * @throws InvalidFormatException When a descriptor field has the wrong type
     */
    public static function fromWire(array $fields, array $hasText, Closure $retire): self
    {
        foreach (self::REQUIRED_TEXT as $key) {
            if (($hasText[$key] ?? false) !== true) {
                throw new PeerTransportException('Freeze target requires a generation descriptor');
            }
        }
        $descriptor = new self(ProtectedModeQuiesceData::fromArray($fields));
        FreezePayloadRetirement::bind($descriptor, $retire);

        return $descriptor;
    }

    /**
     * @param ProtectedModeQuiesceData $value Unvalidated local generation descriptor
     * @return self Prepared descriptor
     * @throws PeerTransportException When the descriptor has no operation, initiator or generation
     */
    public static function fromLocal(ProtectedModeQuiesceData $value): self
    {
        if ($value->freezeId === null || trim($value->freezeId) === '' || trim($value->operation) === '' || trim($value->initiatorAgentType) === '') {
            throw new PeerTransportException('Freeze target requires a generation descriptor');
        }

        return new self($value);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;

/** The initiator's accumulated facts for the source node's window input. */
final class FreezeWindowInitiator extends FreezePayload
{
    public const string FIELD_AGENT_TYPE = 'agentType';
    public const string FIELD_AGENT_INDEX = 'agentIndex';
    public const string FIELD_VERIFY = 'verify';
    public const string FIELD_REFREEZE = 'refreeze';
    public const string FIELD_PASS_HASHES = 'passHashes';
    public const string FIELD_CIRCLE = 'circle';
    public const string FIELD_PROGRESS = 'progress';

    /** @var list<string> All passes issued by the initiator in the generation */
    public array $passHashes {
        get => $this->passLog === null ? $this->wirePasses : iterator_to_array($this->passes());
    }

    /** @var list<string> Passes read from an independent publication */
    private readonly array $wirePasses;

    /** @var ?FreezeWindowFactLog<string> Shared history for local versions */
    private readonly ?FreezeWindowFactLog $passLog;
    private readonly int $passCount;
    private readonly ?self $passStorageOwner;

    public readonly string $agentType;

    /**
     * @param string|FreezeScannedText $agentType Initiating agent type
     * @param ?int $agentIndex Initiating agent index
     * @param bool $verify Whether the agent requested verification
     * @param bool $refreeze Whether the agent requested closing the window
     * @param list<string>|FreezeWireStorage|FreezeWindowFactLog<string>|self $passHashes Passes after preparation or from the caller
     * @param ?FreezeCircle $circle Photograph if taken
     * @param ?FreezeProgress $progress Latest real progress if observed
     * @throws PeerTransportException When the agent type or pass set is invalid
     */
    public function __construct(
        string|FreezeScannedText $agentType,
        public readonly ?int $agentIndex,
        public readonly bool $verify,
        public readonly bool $refreeze,
        array|FreezeWireStorage|FreezeWindowFactLog|self $passHashes,
        public readonly ?FreezeCircle $circle,
        public readonly ?FreezeProgress $progress,
    ) {
        $type = FreezeScannedText::nonBlank($agentType);
        if ($type === null) {
            throw new PeerTransportException('Freeze window input requires a nonempty agent type');
        }
        $this->agentType = $type;
        $this->passLog = $passHashes instanceof self ? $passHashes->passLog
            : ($passHashes instanceof FreezeWindowFactLog ? $passHashes : null);
        $this->passStorageOwner = $passHashes instanceof self && $this->passLog === null
            ? ($passHashes->passStorageOwner ?? $passHashes) : null;
        if ($this->passLog !== null) {
            $this->passCount = $passHashes instanceof self ? $passHashes->passCount : $this->passLog->count();
            $this->wirePasses = [];
            return;
        }
        $this->wirePasses = $passHashes instanceof self ? $this->passStorageOwner->wirePasses : self::uniqueHashes($passHashes);
        $this->passCount = count($this->wirePasses);
    }

    public function __destruct()
    {
        if (($this->passStorageOwner ?? null) === null) {
            FreezePayloadRetirement::release($this, $this->wirePasses ?? []);
        }
        FreezePayloadRetirement::releaseLongText($this, $this->agentType ?? null);
    }

    /** @return Generator<int, string> Passes in original issuance order */
    public function passes(): Generator
    {
        yield from $this->passLog?->prefix($this->passCount) ?? $this->wirePasses;
    }

    /** @param Closure $owner Receiver of the storage that outlives the original input */
    public function deferRelease(Closure $owner): void
    {
        FreezePayloadRetirement::bind($this, $owner);
        FreezePayloadRetirement::bind($this->passLog ?? $this->passStorageOwner ?? $this, $owner);
        if ($this->circle !== null) {
            FreezePayloadRetirement::bind($this->circle, $owner);
        }
    }

    /** @return array<string, mixed> Initiator facts on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_AGENT_TYPE => $this->agentType,
            self::FIELD_AGENT_INDEX => $this->agentIndex,
            self::FIELD_VERIFY => $this->verify,
            self::FIELD_REFREEZE => $this->refreeze,
            self::FIELD_PASS_HASHES => $this->passHashes,
            self::FIELD_CIRCLE => $this->circle?->toArray(),
            self::FIELD_PROGRESS => $this->progress?->toArray(),
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded initiator facts
     * @return static Restored initiator facts
     * @throws PeerTransportException When the facts are malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $circle = self::requireNullableArray($data, self::FIELD_CIRCLE);
            $progress = self::requireNullableArray($data, self::FIELD_PROGRESS);
            return new static(
                self::requireString($data, self::FIELD_AGENT_TYPE),
                self::requireNullableInt($data, self::FIELD_AGENT_INDEX),
                self::requireBool($data, self::FIELD_VERIFY),
                self::requireBool($data, self::FIELD_REFREEZE),
                self::requireArray($data, self::FIELD_PASS_HASHES),
                $circle === null ? null : FreezeCircle::fromArray($circle),
                $progress === null ? null : FreezeProgress::fromArray($progress),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Core\Exception\InvalidFormatException;
use stdClass;

/**
 * A single node's accumulated window facts for one freeze generation.
 * The freeze topic will publish this value at the protocol cutover.
 */
final class FreezeWindowInput extends FreezePayload
{
    public const string FIELD_FREEZE_ID = 'freezeId';
    public const string FIELD_INITIATOR = 'initiator';
    public const string FIELD_ADMISSIONS = 'admissions';

    /** @var list<FreezeWindowAdmission> Distinct pass and session pairs admitted on this node */
    public array $admissions {
        get => $this->admissionLog === null ? $this->wireAdmissions : iterator_to_array($this->admissionEntries());
    }

    /** @var list<FreezeWindowAdmission> Admissions of an independently received publication */
    private readonly array $wireAdmissions;

    /** @var array{}|FreezeStringIndex Exact pairs prepared when validating the publication */
    private readonly array|FreezeStringIndex $wireAdmissionPairs;

    /** @var ?FreezeWindowFactLog<FreezeWindowAdmission> Shared history for local versions */
    private readonly ?FreezeWindowFactLog $admissionLog;
    private readonly int $admissionCount;
    private readonly ?self $admissionStorageOwner;

    public readonly string $freezeId;

    /**
     * @param string|FreezeScannedText $freezeId Generation the input belongs to
     * @param ?FreezeWindowInitiator $initiator Facts observed at the local initiator, if any
     * @param list<FreezeWindowAdmission>|FreezeWireStorage|FreezeWindowFactLog<FreezeWindowAdmission>|self $admissions Prepared admissions
     * @throws PeerTransportException When the generation or admission list is invalid
     */
    public function __construct(
        string|FreezeScannedText $freezeId,
        public readonly ?FreezeWindowInitiator $initiator,
        array|FreezeWireStorage|FreezeWindowFactLog|self $admissions,
    ) {
        $generation = FreezeScannedText::nonBlank($freezeId);
        if ($generation === null || (is_array($admissions) && !array_is_list($admissions))) {
            throw new PeerTransportException('Freeze window input requires a generation and an admission list');
        }
        $this->freezeId = $generation;
        $this->admissionLog = $admissions instanceof self ? $admissions->admissionLog
            : ($admissions instanceof FreezeWindowFactLog ? $admissions : null);
        $this->admissionStorageOwner = $admissions instanceof self && $this->admissionLog === null
            ? ($admissions->admissionStorageOwner ?? $admissions) : null;
        if ($this->admissionLog !== null) {
            $this->admissionCount = $admissions instanceof self ? $admissions->admissionCount : $this->admissionLog->count();
            $this->wireAdmissions = $this->wireAdmissionPairs = [];
            return;
        }
        $pairs = [];
        $this->wireAdmissions = match (true) {
            $admissions instanceof self => $this->admissionStorageOwner->wireAdmissions,
            $admissions instanceof FreezeWireStorage => $admissions->takeItems(FreezeWireShape::Admissions),
            default => self::validateAdmissions($admissions, $pairs),
        };
        $this->wireAdmissionPairs = match (true) {
            $admissions instanceof self => $this->admissionStorageOwner->wireAdmissionPairs,
            $admissions instanceof FreezeWireStorage => $admissions->takeIndex(FreezeWireShape::Admissions),
            default => $pairs,
        };
        $this->admissionCount = count($this->wireAdmissions);
    }

    public function __destruct()
    {
        if (($this->admissionStorageOwner ?? null) === null) {
            FreezePayloadRetirement::release($this, $this->wireAdmissions ?? []);
        }
        FreezePayloadRetirement::releaseLongText($this, $this->freezeId ?? null);
    }

    /** @return Generator<int, FreezeWindowAdmission> Admissions in original fact order */
    public function admissionEntries(): Generator
    {
        yield from $this->admissionLog?->prefix($this->admissionCount) ?? $this->wireAdmissions;
    }

    /**
     * @param int $position Position in this publication
     * @return ?FreezeWindowAdmission A locally earned pair
     */
    public function admissionAt(int $position): ?FreezeWindowAdmission
    {
        return $position >= $this->admissionCount ? null : ($this->admissionLog?->at($position) ?? $this->wireAdmissions[$position]);
    }

    /**
     * @param string $session Browser session admitted by this publisher
     * @return bool Whether a local admission belongs to this pinned version
     */
    public function hasLocalAdmission(string $session): bool
    {
        $position = $this->admissionLog?->firstSessionPosition($session);

        return $position !== null && $position < $this->admissionCount;
    }

    /**
     * @param string $pass Code already proved for the accepted window
     * @param string $session Session admitted with that code
     * @return bool Whether the same fixed-size pair appears in this publication
     */
    public function hasAdmissionPair(string $pass, string $session): bool
    {
        if ($this->admissionLog !== null) {
            $position = $this->admissionLog->position($pass, $session);
            return $position !== null && $position < $this->admissionCount;
        }

        return $this->wireAdmissionPairs instanceof FreezeStringIndex && $this->wireAdmissionPairs->containsShortPair($pass, $session);
    }

    /**
     * @param list<FreezeWindowAdmission> $admissions Admissions from a non-streaming reader
     * @param array{}|FreezeStringIndex $seen Exact prepared pairs in this publication
     * @return list<FreezeWindowAdmission> Distinct pairs in the supplied order
     * @throws PeerTransportException When the list repeats a pair or has a different entry type
     */
    private static function validateAdmissions(array $admissions, array|FreezeStringIndex &$seen): array
    {
        foreach ($admissions as $admission) {
            if (!$admission instanceof FreezeWindowAdmission) {
                throw new PeerTransportException('Freeze window input requires distinct pass and session pairs');
            }
            if (!$seen instanceof FreezeStringIndex) {
                $seen = new FreezeStringIndex(null);
            }
            $pair = $seen->includePair($admission->passHash, $admission->sessionTokenHash);
            foreach ($pair as $_) {
            }
            if ($pair->getReturn()) {
                throw new PeerTransportException('Freeze window input requires distinct pass and session pairs');
            }
        }
        return $admissions;
    }

    /**
     * @param Closure $owner Receiver of the storage that survives this picture's last reader
     */
    public function deferRelease(Closure $owner): void
    {
        FreezePayloadRetirement::bind($this, $owner);
        FreezePayloadRetirement::bind($this->admissionLog ?? $this->admissionStorageOwner ?? $this, $owner);
        if ($this->wireAdmissionPairs instanceof FreezeStringIndex) {
            FreezePayloadRetirement::bind($this->wireAdmissionPairs, $owner);
        }
        $this->initiator?->deferRelease($owner);
    }

    /** @return array<string, mixed> This node's window input on the wire */
    public function toArray(): array
    {
        return [
            self::FIELD_FREEZE_ID => $this->freezeId,
            self::FIELD_INITIATOR => $this->initiator?->toArray(),
            self::FIELD_ADMISSIONS => array_map(static fn(FreezeWindowAdmission $admission): array => $admission->toArray(), $this->admissions),
        ];
    }

    /**
     * @param array<string, mixed> $data Decoded window input
     * @return static Restored window input
     * @throws PeerTransportException When the input is malformed
     */
    public static function fromArray(array $data): static
    {
        try {
            $initiator = self::requireNullableArray($data, self::FIELD_INITIATOR);
            $admissions = self::requireArray($data, self::FIELD_ADMISSIONS);
            if (!array_is_list($admissions)) {
                throw new PeerTransportException('Freeze window input requires an admission list');
            }
            return new static(
                self::requireString($data, self::FIELD_FREEZE_ID),
                $initiator === null ? null : FreezeWindowInitiator::fromArray($initiator),
                array_map(self::readAdmission(...), $admissions),
            );
        } catch (InvalidFormatException $e) {
            throw new PeerTransportException($e->getMessage(), previous: $e);
        }
    }

    /**
     * @param mixed $value Decoded element of the admission list
     * @return FreezeWindowAdmission Restored admission
     * @throws PeerTransportException When the element is malformed
     */
    private static function readAdmission(mixed $value): FreezeWindowAdmission
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            throw new PeerTransportException('Freeze window admission must be a record');
        }
        return FreezeWindowAdmission::fromArray((array) $value);
    }
}

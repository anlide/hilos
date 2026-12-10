<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;

/** Grammar and incrementally validated storage for one open freeze JSON container. */
final class FreezeJsonReaderContainer
{
    /** The largest accepted record has eight fields. Retire a larger record's unused fields in portions. */
    private const int MAX_KNOWN_RECORD_FIELDS = 8;
    /** @var array<string, mixed>|list<mixed> Fields already read at this level */
    private array $fields = [];
    private ?FreezeStringIndex $strings = null;
    private ?FreezeIssuerHistory $issuerHistory = null;
    private ?FreezeStringIndex $longKeys = null;

    /** @var list<array{string, mixed}> Extra scalar fields whose names exceed the known record keys */
    private array $ignoredFields = [];

    /** @var array<string, bool> Nonblank checks established while scanning the descriptor strings */
    private array $descriptorText = [];

    private bool $canEnd = true;
    private bool $acceptingKey;
    private bool $acceptingValue;
    private ?string $key = null;

    /**
     * @param FreezeWireShape $shape The kind of value this container will produce
     * @param bool $object Whether the wire carries keys
     * @param Closure(Generator<int, ?int>): void $retire Retirement owner of unfinished data
     */
    public function __construct(
        private readonly FreezeWireShape $shape,
        private readonly bool $object,
        private readonly Closure $retire,
    ) {
        $this->acceptingKey = $object;
        $this->acceptingValue = !$object;
        FreezePayloadRetirement::bind($this, $retire);
    }

    /** Releases an unfinished container in its owner's later portions. */
    public function __destruct()
    {
        FreezePayloadRetirement::release($this, $this->fields, $this->ignoredFields, $this->key === null ? [] : [$this->key]);
    }

    /**
     * @param bool $object Whether the next value begins a JSON object
     * @return self Builder for the value, attached only when that value closes
     * @throws PeerTransportException When the container is out of place or has the wrong kind
     */
    public function openValue(bool $object): self
    {
        if (!$this->acceptingValue) {
            throw new PeerTransportException('Unexpected freeze JSON container');
        }
        $shape = $this->shape->shapeOf($this->key, $object);

        return new self($shape, $object, $this->retire);
    }

    /** @return bool Whether a quoted token must follow the issuer alphabet */
    public function isReadingIssuerKey(): bool
    {
        return $this->acceptingKey && $this->shape === FreezeWireShape::Issuers;
    }

    /** @return bool Whether the common reassessment uses the peer envelope's ordinary depth limit */
    public function readsReassessment(): bool
    {
        return $this->shape === FreezeWireShape::ReassessmentObject;
    }

    /**
     * @param string $value Decoded value held by the string reader
     * @param bool $hasText Whether the reader found a nonblank character
     * @param bool $validIssuer Whether the fragments together make a legal issuer key
     * @return Generator<int, int> Work before building the collection's exact membership key
     * @throws PeerTransportException When the string is empty or duplicates a unique entry
     */
    public function prepareString(string $value, bool $hasText, bool $validIssuer): Generator
    {
        if ($this->isReadingIssuerKey()) {
            if (!$validIssuer) {
                throw new PeerTransportException('Freeze releasedThrough requires issuers and positive ordinals');
            }
            if ($this->issuerHistory === null && strlen($value) > FreezePayloadRetirement::BYTES_PER_STEP) {
                $this->issuerHistory = new FreezeIssuerHistory($this->fields, $this->retire);
                $this->fields = [];
            }
            if ($this->issuerHistory === null) {
                yield strlen($value);
            }
            return;
        }
        if ($this->acceptingKey && $this->shape !== FreezeWireShape::ReassessmentObject
            && strlen($value) > FreezePayloadRetirement::BYTES_PER_STEP) {
            $this->longKeys ??= new FreezeStringIndex($this->retire);
            if (yield from $this->longKeys->include($value)) {
                throw new PeerTransportException('Freeze JSON requires distinct string keys');
            }
            return;
        }
        if (!$this->shape->indexesStrings()) {
            return;
        }
        if ($this->shape === FreezeWireShape::ReportNodes ? $value === '' : !$hasText) {
            throw new PeerTransportException('Invalid entry in freeze string list');
        }
        $this->strings ??= new FreezeStringIndex($this->retire);
        $duplicate = yield from $this->strings->include($value);
        if ($duplicate && $this->shape !== FreezeWireShape::ReleaseIds) {
            throw new PeerTransportException('Invalid entry in freeze string list');
        }
    }

    /**
     * @param mixed $value Complete child already retained by its parent
     * @return Generator<int, int> Work before indexing the components of a pair
     * @throws PeerTransportException When a position or an admission repeats a prior pair
     */
    public function prepareChild(mixed $value): Generator
    {
        if ($value instanceof FreezeProgressSeen && $this->shape === FreezeWireShape::ProgressPositions) {
            $this->strings ??= new FreezeStringIndex($this->retire);
            if (yield from $this->strings->includePair($value->nodeId, $value->start)) {
                throw new PeerTransportException('Accepted freeze progress requires distinct source runs');
            }
        } elseif ($value instanceof FreezeWindowAdmission && $this->shape === FreezeWireShape::Admissions) {
            $this->strings ??= new FreezeStringIndex($this->retire);
            if (yield from $this->strings->includePair($value->passHash, $value->sessionTokenHash)) {
                throw new PeerTransportException('Freeze window input requires distinct pass and session pairs');
            }
        }
    }

    /**
     * @param mixed $value Completed scalar or child container
     * @param ?bool $hasText Whether a scanned string has nonblank content
     * @return Generator<int, int> Paid indexing for an extended issuer history
     * @throws PeerTransportException When the value is out of place or has the wrong type
     */
    public function readValue(mixed $value, ?bool $hasText = null): Generator
    {
        if ($this->acceptingKey) {
            if (!is_string($value) || ($this->shape !== FreezeWireShape::ReassessmentObject && $this->issuerHistory === null
                && strlen($value) <= FreezePayloadRetirement::BYTES_PER_STEP && array_key_exists($value, $this->fields))) {
                throw new PeerTransportException('Freeze JSON requires distinct string keys');
            }
            $this->key = $value;
            $this->acceptingKey = false;
            $this->canEnd = false;

            return;
        }
        if (!$this->acceptingValue) {
            throw new PeerTransportException('Unexpected freeze JSON scalar');
        }
        if ($this->shape === FreezeWireShape::Descriptor && $hasText !== null
            && in_array($this->key, FreezePreparedDescriptor::REQUIRED_TEXT, true)) {
            $this->descriptorText[$this->key] = $hasText;
        }
        if ($hasText !== null && $this->shape->requiresScannedText($this->key)) {
            $value = new FreezeScannedText($value, $hasText);
        }
        if ($this->issuerHistory !== null) {
            if (!is_int($value) || $value < 1 || (yield from $this->issuerHistory->include($this->key, $value)) !== null) {
                throw new PeerTransportException('Freeze releasedThrough requires distinct issuers and positive ordinals');
            }
        } elseif ($this->shape !== FreezeWireShape::ReassessmentObject
            && $this->key !== null && strlen($this->key) > FreezePayloadRetirement::BYTES_PER_STEP) {
            $this->ignoredFields[] = [$this->key, $value];
        } else {
            $this->shape->accept($this->fields, $this->key, $value, $hasText);
        }
        $this->key = null;
        $this->acceptingValue = false;
        $this->canEnd = true;
    }

    /**
     * @param string $key Field received in this record
     * @return mixed Already decoded value, if this record has read it
     */
    public function field(string $key): mixed
    {
        return $this->fields[$key] ?? null;
    }

    /** @throws PeerTransportException When a colon does not follow a complete key */
    public function readColon(): void
    {
        if (!$this->object || $this->key === null || $this->acceptingValue) {
            throw new PeerTransportException('Unexpected colon in freeze JSON');
        }
        $this->acceptingValue = true;
    }

    /** @throws PeerTransportException When a comma does not separate values */
    public function readComma(): void
    {
        if (!$this->canEnd || $this->acceptingValue || $this->acceptingKey
            || ($this->fields === [] && $this->ignoredFields === [] && !$this->issuerHistory?->hasOrdinals())) {
            throw new PeerTransportException('Unexpected comma in freeze JSON');
        }
        $this->acceptingKey = $this->object;
        $this->acceptingValue = !$this->object;
        $this->canEnd = false;
    }

    /**
     * @param bool $object Whether the wire used a closing object delimiter
     * @return mixed Validated record or owned list
     * @throws PeerTransportException When the delimiter is out of place or the value is incomplete
     */
    public function close(bool $object): mixed
    {
        if ($object !== $this->object || !$this->canEnd) {
            throw new PeerTransportException('Unexpected closing delimiter in freeze JSON');
        }
        $value = $this->issuerHistory === null
            ? $this->shape->assemble($this->fields, $this->strings?->takePrepared() ?? [], $this->retire, $this->descriptorText)
            : new FreezeWireStorage($this->shape, $this->issuerHistory, [], $this->retire);
        if ($this->object && count($this->fields) > self::MAX_KNOWN_RECORD_FIELDS
            && !$value instanceof FreezeWireStorage && $this->shape !== FreezeWireShape::ReassessmentObject) {
            FreezePayloadRetirement::release($this, $this->fields);
        }
        FreezePayloadRetirement::release($this, $this->ignoredFields);
        $this->fields = [];
        $this->ignoredFields = [];
        $this->strings = null;
        $this->issuerHistory = null;

        return $value;
    }
}

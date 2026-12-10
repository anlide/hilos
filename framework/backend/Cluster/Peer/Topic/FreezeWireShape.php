<?php

declare(strict_types=1);

namespace Hilos\Cluster\Peer\Topic;

use Closure;
use Generator;
use Hilos\Cluster\Exception\PeerTransportException;
use Hilos\Cluster\Peer\DTO\PeerProtectedModeNodeReportDTO;
use Hilos\Cluster\Peer\Request\PeerRequestWire;
use Hilos\Cluster\Peer\Session\PeerSessionWire;
use Hilos\Cluster\Peer\Session\PeerUploadStream;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\ProtectedMode\DTO\ProtectedModeCircleSignalData;
use Hilos\ProtectedMode\WorkerCirclePhoto;

/** Selects the owning freeze value as each JSON record or collection closes. */
enum FreezeWireShape
{
    case Picture;
    case Change;
    case ChangeValue;
    case Intent;
    case Applied;
    case Input;
    case Target;
    case Descriptor;
    case Initiator;
    case Progress;
    case ProgressPosition;
    case Admission;
    case Window;
    case Circle;
    case WorkerCircle;
    case Issuers;
    case ReleaseIds;
    case Roster;
    case NodeReport;
    case ReportNodes;
    case ProgressPositions;
    case Admissions;
    case Hashes;
    case ReassessmentObject;
    case ReassessmentArray;

    /**
     * @param ?string $key Current record field, or null in a list
     * @param bool $object Whether the wire opened an object
     * @return self Type of the nested container
     * @throws PeerTransportException When the field cannot carry the given container
     */
    public function shapeOf(?string $key, bool $object): self
    {
        $shape = match ($this) {
            self::ReassessmentObject, self::ReassessmentArray => $object ? self::ReassessmentObject : self::ReassessmentArray,
            self::Picture => match ($key) {
                FreezePicture::FIELD_INTENT => self::Intent,
                FreezePicture::FIELD_APPLIED => self::Applied,
                FreezePicture::FIELD_WINDOW_INPUT => self::Input,
                default => null,
            },
            self::Change => $key === FreezeChange::FIELD_VALUE ? self::ChangeValue : null,
            self::Intent => self::intentField($key),
            self::Input => self::inputField($key),
            self::ChangeValue => self::intentField($key) ?? self::inputField($key),
            self::Target => match ($key) {
                FreezeTarget::FIELD_BARRIER_NODE_IDS => self::Roster,
                FreezeTarget::FIELD_DESCRIPTOR => self::Descriptor,
                FreezeTarget::FIELD_WINDOW => self::Window,
                FreezeTarget::FIELD_PROGRESS_SEEN => self::ProgressPositions,
                default => null,
            },
            self::Initiator => match ($key) {
                FreezeWindowInitiator::FIELD_PASS_HASHES => self::Hashes,
                FreezeWindowInitiator::FIELD_CIRCLE => self::Circle,
                FreezeWindowInitiator::FIELD_PROGRESS => self::Progress,
                default => null,
            },
            self::Window => match ($key) {
                FreezeWindow::FIELD_PASS_HASHES, FreezeWindow::FIELD_ADMITTED_SESSION_TOKEN_HASHES => self::Hashes,
                FreezeWindow::FIELD_CIRCLE => self::Circle,
                default => null,
            },
            self::Circle, self::WorkerCircle => $key === FreezeCircle::FIELD_SESSION_TOKEN_HASHES ? self::Hashes : null,
            self::NodeReport => match ($key) {
                PeerProtectedModeNodeReportDTO::quiesceNodeIds, PeerProtectedModeNodeReportDTO::pendingNodeIds => self::ReportNodes,
                default => null,
            },
            self::ProgressPositions => self::ProgressPosition,
            self::Admissions => self::Admission,
            default => null,
        };
        if ($shape === null || $object === $shape->isList()) {
            throw new PeerTransportException('Unexpected container in freeze JSON');
        }

        return $shape;
    }

    /**
     * @param array<array-key, mixed> $fields Contents read so far
     * @param ?string $key Record key or null for a list element
     * @param mixed $value Complete value just read
     * @param ?bool $hasText Whether the reader found a nonblank character in the string
     * @throws PeerTransportException When a collection entry has the wrong type or repeats an earlier entry
     */
    public function accept(array &$fields, ?string $key, mixed $value, ?bool $hasText): void
    {
        switch ($this) {
            case self::ReassessmentArray:
                $fields[] = $value;
                return;
            case self::Issuers:
                if ($key === null || !is_int($value) || $value < 1) {
                    throw new PeerTransportException('Freeze releasedThrough requires issuers and positive ordinals');
                }
                $fields[$key] = $value;
                return;
            case self::ReleaseIds:
            case self::Roster:
            case self::Hashes:
                if (!is_string($value) || $hasText !== true) {
                    throw new PeerTransportException('Invalid entry in freeze string list');
                }
                $fields[] = $value;
                return;
            case self::ProgressPositions:
                if (!$value instanceof FreezeProgressSeen) {
                    throw new PeerTransportException('Accepted freeze progress requires distinct source runs');
                }
                $fields[] = $value;
                return;
            case self::ReportNodes:
                if (!is_string($value) || $value === '') {
                    throw new PeerTransportException('Peer protected-mode report carries a malformed node id');
                }
                $fields[] = $value;
                return;
            case self::Admissions:
                if (!$value instanceof FreezeWindowAdmission) {
                    throw new PeerTransportException('Freeze window input requires distinct pass and session pairs');
                }
                $fields[] = $value;
                return;
            default:
                if ($key === null) {
                    throw new PeerTransportException('Freeze JSON record requires a field name');
                }
                $fields[$key] = $value;
        }
    }

    /**
     * @param array<array-key, mixed> $fields Finished record or collection
     * @param array<array-key, mixed>|FreezeStringIndex $seen Finished list index
     * @param Closure(Generator<int, ?int>): void $retire Owner of prepared records and collections
     * @param array<string, bool> $descriptorText Nonblank verdicts from the descriptor's string scans
     * @return mixed The value ready to attach to its parent, with no second pass over collections
     * @throws PeerTransportException When a required field is missing or inconsistent with the record
     */
    public function assemble(array $fields, array|FreezeStringIndex $seen, Closure $retire, array $descriptorText): mixed
    {
        try {
            $value = match ($this) {
                self::Picture => new FreezePicture(
                    self::field($fields, FreezePicture::FIELD_INTENT, FreezeIntent::class, nullable: true),
                    self::field($fields, FreezePicture::FIELD_APPLIED, FreezeApplied::class, nullable: true),
                    self::field($fields, FreezePicture::FIELD_WINDOW_INPUT, FreezeWindowInput::class, nullable: true),
                ),
                self::Change => self::change($fields),
                self::ChangeValue => $fields,
                self::Intent => self::intent($fields),
                self::Input => self::input($fields),
                self::Applied => self::applied($fields),
                self::Admission => new FreezeWindowAdmission(
                    self::field($fields, FreezeWindowAdmission::FIELD_PASS_HASH, FreezeScannedText::class),
                    self::field($fields, FreezeWindowAdmission::FIELD_SESSION_TOKEN_HASH, FreezeScannedText::class),
                ),
                self::Descriptor => FreezePreparedDescriptor::fromWire($fields, $descriptorText, $retire),
                self::Progress => FreezeProgress::fromArray($fields),
                self::ProgressPosition => new FreezeProgressSeen(
                    self::field($fields, FreezeProgressSeen::FIELD_NODE_ID, FreezeScannedText::class),
                    self::field($fields, FreezeProgressSeen::FIELD_START, FreezeScannedText::class),
                    self::field($fields, FreezeProgressSeen::FIELD_SEQ, 'int'),
                ),
                self::Target => new FreezeTarget(
                    self::field($fields, FreezeTarget::FIELD_PHASE, 'string'),
                    self::field($fields, FreezeTarget::FIELD_ENTRY_MODE, 'string'),
                    self::field($fields, FreezeTarget::FIELD_BARRIER_CLOSED, 'bool'),
                    FreezeBarrierRoster::fromWire(self::collection($fields, FreezeTarget::FIELD_BARRIER_NODE_IDS)),
                    self::field($fields, FreezeTarget::FIELD_DESCRIPTOR, FreezePreparedDescriptor::class),
                    self::field($fields, FreezeTarget::FIELD_WINDOW, FreezeWindow::class, nullable: true),
                    self::field($fields, FreezeTarget::FIELD_PROGRESS_EPOCH, 'string', nullable: true),
                    self::collection($fields, FreezeTarget::FIELD_PROGRESS_SEEN),
                ),
                self::Initiator => new FreezeWindowInitiator(
                    self::field($fields, FreezeWindowInitiator::FIELD_AGENT_TYPE, FreezeScannedText::class),
                    self::field($fields, FreezeWindowInitiator::FIELD_AGENT_INDEX, 'int', nullable: true),
                    self::field($fields, FreezeWindowInitiator::FIELD_VERIFY, 'bool'),
                    self::field($fields, FreezeWindowInitiator::FIELD_REFREEZE, 'bool'),
                    self::collection($fields, FreezeWindowInitiator::FIELD_PASS_HASHES),
                    self::field($fields, FreezeWindowInitiator::FIELD_CIRCLE, FreezeCircle::class, nullable: true),
                    self::field($fields, FreezeWindowInitiator::FIELD_PROGRESS, FreezeProgress::class, nullable: true),
                ),
                self::Window => new FreezeWindow(
                    self::collection($fields, FreezeWindow::FIELD_PASS_HASHES),
                    self::collection($fields, FreezeWindow::FIELD_ADMITTED_SESSION_TOKEN_HASHES),
                    self::field($fields, FreezeWindow::FIELD_CIRCLE, FreezeCircle::class, nullable: true),
                ),
                self::Circle => new FreezeCircle(
                    self::field($fields, FreezeCircle::FIELD_NAMED_COUNT, 'int'),
                    self::collection($fields, FreezeCircle::FIELD_SESSION_TOKEN_HASHES),
                ),
                self::WorkerCircle => self::workerCircle($fields, $retire),
                self::NodeReport => self::nodeReport($fields, $retire),
                self::ReassessmentObject, self::ReassessmentArray => $fields,
                default => new FreezeWireStorage($this, $fields, $seen, $retire),
            };
        } catch (InvalidFormatException $failure) {
            throw new PeerTransportException('Invalid field in freeze JSON', previous: $failure);
        }
        $fact = $value instanceof FreezeChange ? $value->value : $value;
        if ($fact instanceof FreezeIntent) {
            FreezePayloadRetirement::bind($fact->releases, $retire);
        } elseif ($fact instanceof FreezeTarget) {
            $fact->roster->deferRelease($retire);
            $fact->deferWindowRelease($retire);
        } elseif ($fact instanceof FreezeWindowInput) {
            $fact->deferRelease($retire);
        } elseif ($fact instanceof FreezePayload) {
            FreezePayloadRetirement::bind($fact, $retire);
        }

        return $value;
    }

    /** @return bool Whether this list indexes the original strings as they close */
    public function indexesStrings(): bool
    {
        return match ($this) {
            self::ReleaseIds, self::Roster, self::Hashes, self::ReportNodes => true,
            default => false,
        };
    }

    /**
     * @param ?string $key Record field just read
     * @return bool Whether a constructor consumes the decoder's nonblank verdict for this field
     */
    public function requiresScannedText(?string $key): bool
    {
        return match ($this) {
            self::Applied, self::ChangeValue, self::Input => $key === FreezeWindowInput::FIELD_FREEZE_ID,
            self::Initiator => $key === FreezeWindowInitiator::FIELD_AGENT_TYPE,
            self::Admission => $key === FreezeWindowAdmission::FIELD_PASS_HASH || $key === FreezeWindowAdmission::FIELD_SESSION_TOKEN_HASH,
            self::ProgressPosition => $key === FreezeProgressSeen::FIELD_NODE_ID || $key === FreezeProgressSeen::FIELD_START,
            default => false,
        };
    }

    /**
     * @param array<array-key, mixed> $fields Original IPC body
     * @param Closure(Generator<int, ?int>): void $retire Receiver of storage owned by the photo
     * @return WorkerCirclePhoto Photograph and the identity that took it
     * @throws PeerTransportException When the photograph cannot describe a verifier circle
     */
    private static function workerCircle(array $fields, Closure $retire): WorkerCirclePhoto
    {
        $initiator = self::field($fields, ProtectedModeCircleSignalData::initiatorAgentType, 'string');
        $generation = self::field($fields, ProtectedModeCircleSignalData::freezeId, 'string', nullable: true);
        $circle = new FreezeCircle(
            self::field($fields, FreezeCircle::FIELD_NAMED_COUNT, 'int'),
            self::collection($fields, FreezeCircle::FIELD_SESSION_TOKEN_HASHES),
        );
        FreezePayloadRetirement::bind($circle, $retire);
        if ($initiator === '' || $generation === '' || ($circle->namedCount === 0 && $circle->sessionTokenHashes !== [])) {
            throw new PeerTransportException('Invalid verifier circle identity or count');
        }

        return new WorkerCirclePhoto(
            $initiator, self::field($fields, ProtectedModeCircleSignalData::initiatorAgentIndex, 'int', nullable: true), $generation, $circle,
        );
    }

    /** @return bool Whether this shape reads ordered, unkeyed entries */
    private function isList(): bool
    {
        return match ($this) {
            self::ReleaseIds, self::Roster, self::ProgressPositions, self::Admissions, self::Hashes, self::ReportNodes,
                self::ReassessmentArray => true,
            default => false,
        };
    }

    /**
     * @param ?string $key Field that may be nested in an intent
     * @return ?self Shape of the nested field
     */
    private static function intentField(?string $key): ?self
    {
        return match ($key) {
            FreezeIntent::FIELD_TARGET => self::Target,
            FreezeIntent::FIELD_RELEASED_THROUGH => self::Issuers,
            FreezeIntent::FIELD_RELEASED_LEGACY_IDS => self::ReleaseIds,
            default => null,
        };
    }

    /**
     * @param ?string $key Field that may be nested in window input
     * @return ?self Shape of the nested field
     */
    private static function inputField(?string $key): ?self
    {
        return match ($key) {
            FreezeWindowInput::FIELD_INITIATOR => self::Initiator,
            FreezeWindowInput::FIELD_ADMISSIONS => self::Admissions,
            default => null,
        };
    }

    /**
     * @param array<array-key, mixed> $fields Completed change
     * @return FreezeChange Replacement of exactly the named fact
     * @throws PeerTransportException When the tag or corresponding value is invalid
     */
    private static function change(array $fields): FreezeChange
    {
        $kind = self::field($fields, FreezeChange::FIELD_KIND, 'string');
        $value = self::field($fields, FreezeChange::FIELD_VALUE, 'array', nullable: true);
        return new FreezeChange($kind, $value === null ? null : match ($kind) {
            FreezeChange::KIND_INTENT => self::intent($value),
            FreezeChange::KIND_APPLIED => self::applied($value),
            FreezeChange::KIND_WINDOW_INPUT => self::input($value),
            default => throw new PeerTransportException('Unknown freeze change kind'),
        });
    }

    /**
     * @param array<array-key, mixed> $fields Completed intent
     * @return FreezeIntent Term, target and explicit release evidence
     * @throws PeerTransportException When required facts or release evidence are invalid
     */
    private static function intent(array $fields): FreezeIntent
    {
        return new FreezeIntent(
            self::field($fields, FreezeIntent::FIELD_TERM, 'int'),
            self::field($fields, FreezeIntent::FIELD_TARGET, FreezeTarget::class, nullable: true),
            new FreezeReleaseEvidence(
                self::collection($fields, FreezeIntent::FIELD_RELEASED_THROUGH),
                self::collection($fields, FreezeIntent::FIELD_RELEASED_LEGACY_IDS),
            ),
        );
    }

    /**
     * @param array<array-key, mixed> $fields Completed node contribution
     * @return FreezeWindowInput Initiator and admissions in one generation
     * @throws PeerTransportException When the generation or either contribution is malformed
     */
    private static function input(array $fields): FreezeWindowInput
    {
        return new FreezeWindowInput(
            self::field($fields, FreezeWindowInput::FIELD_FREEZE_ID, FreezeScannedText::class),
            self::field($fields, FreezeWindowInput::FIELD_INITIATOR, FreezeWindowInitiator::class, nullable: true),
            self::collection($fields, FreezeWindowInput::FIELD_ADMISSIONS),
        );
    }

    /**
     * @param array<array-key, mixed> $fields Completed applied fact
     * @return FreezeApplied Validated applied fact
     * @throws PeerTransportException When the generation, phase or readiness is malformed
     */
    private static function applied(array $fields): FreezeApplied
    {
        return new FreezeApplied(
            self::field($fields, FreezeApplied::FIELD_FREEZE_ID, FreezeScannedText::class),
            self::field($fields, FreezeApplied::FIELD_PHASE, 'string'),
            self::field($fields, FreezeApplied::FIELD_BARRIER_READY, 'bool'),
        );
    }

    /**
     * @param array<array-key, mixed> $fields Finished record
     * @param string $key Required collection field
     * @return FreezeWireStorage Owned and validated collection
     * @throws PeerTransportException When the required collection is missing or malformed
     */
    private static function collection(array $fields, string $key): FreezeWireStorage
    {
        return self::field($fields, $key, FreezeWireStorage::class);
    }

    /**
     * @param array<string, mixed> $fields Incrementally read diagnostic fields
     * @param Closure(Generator<int, ?int>): void $retire Their transport storage owner
     * @return PeerProtectedModeNodeReportDTO Report awaiting its last membership check
     * @throws PeerTransportException When fields or the unnumbered envelope are invalid
     */
    private static function nodeReport(array $fields, Closure $retire): PeerProtectedModeNodeReportDTO
    {
        foreach ([PeerSessionWire::FIELD_SEQUENCE, PeerSessionWire::FIELD_ACKNOWLEDGED, PeerSessionWire::FIELD_AFTER,
            PeerUploadStream::FIELD_SEQUENCE, PeerUploadStream::FIELD_ACKNOWLEDGED,
            PeerRequestWire::FIELD_REQUEST_ID, PeerRequestWire::FIELD_DEADLINE_AT_MS] as $reserved) {
            if (array_key_exists($reserved, $fields)) {
                throw new PeerTransportException('Peer protected-mode node report must be unnumbered');
            }
        }
        if (self::field($fields, PeerProtectedModeNodeReportDTO::TYPE, 'string') !== PeerProtectedModeNodeReportDTO::MESSAGE_TYPE) {
            throw new PeerTransportException('Unexpected protected-mode node report type');
        }
        $roster = self::reportNodes($fields, PeerProtectedModeNodeReportDTO::quiesceNodeIds, $retire);
        $pending = self::reportNodes($fields, PeerProtectedModeNodeReportDTO::pendingNodeIds, $retire);
        $report = new PeerProtectedModeNodeReportDTO(
            self::field($fields, PeerProtectedModeNodeReportDTO::phase, 'string', nullable: true),
            self::field($fields, PeerProtectedModeNodeReportDTO::term, 'int', nullable: true),
            $roster,
            $pending,
            self::field($fields, PeerProtectedModeNodeReportDTO::initiatorNodeId, 'string', nullable: true),
        );
        $report->deferRelease($retire);
        return $report;
    }

    /**
     * @param array<string, mixed> $fields Incrementally read diagnostic fields
     * @param string $key Required nullable list field
     * @param Closure(Generator<int, ?int>): void $retire Its transport storage owner
     * @return ?FreezeBarrierRoster Checked ordered list with membership lookup
     * @throws PeerTransportException When the field is absent or has another type
     */
    private static function reportNodes(array $fields, string $key, Closure $retire): ?FreezeBarrierRoster
    {
        $nodes = self::field($fields, $key, FreezeWireStorage::class, nullable: true);
        if ($nodes === null) {
            return null;
        }
        $roster = FreezeBarrierRoster::fromReportWire($nodes);
        $roster->deferRelease($retire);
        return $roster;
    }

    /**
     * @param array<array-key, mixed> $fields Finished record
     * @param string $key Required field
     * @param string $type Scalar name or class
     * @param bool $nullable Whether explicit null is legal
     * @return mixed The checked value
     * @throws PeerTransportException When the field is absent or has another type
     */
    private static function field(array $fields, string $key, string $type, bool $nullable = false): mixed
    {
        if (!array_key_exists($key, $fields)) {
            throw new PeerTransportException("Missing freeze JSON field {$key}");
        }
        $value = $fields[$key];
        if (($value === null && $nullable) || get_debug_type($value) === $type) {
            return $value;
        }
        throw new PeerTransportException("Invalid freeze JSON field {$key}");
    }
}

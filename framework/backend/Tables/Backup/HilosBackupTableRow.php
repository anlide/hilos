<?php

declare(strict_types=1);

namespace Hilos\Tables\Backup;

use Hilos\Backup\BackupChecksumState;
use Hilos\Backup\BackupJournalArchiveMonthOmission;
use Hilos\Backup\BackupShipState;
use Hilos\Backup\RestoreMigrationDecision;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Table\Row\AbstractTableRow;
use Hilos\Runtime\View\Item\BackupHistory;

/**
 * Backend row payload for the framework backup list table.
 *
 * Every row is a stored backup, projected from a {@see BackupHistory} index row, and its key is
 * that backup's own id: the set holds nothing that is not an archive on disk. A run in flight is
 * not one - it has no archive and no id - and it shows as a bar above the table rather than as a
 * row with an invented key (HIL-820). {@see finished} therefore has two live values: true for a
 * completed backup and null for a recorded failure.
 */
final class HilosBackupTableRow extends AbstractTableRow
{
    /**
     * Payload key of the row identity.
     *
     * It rides the row fragment's `rowKey`, never a field inside the slot: a slot payload
     * carrying `id` is ingested by the frontend normalizer as an entity fragment and replaced
     * with a reference, which would strip every other field off this row
     * ({@see AbstractTableRow}).
     */
    public const string rowKey = 'rowKey';

    public const string createdAt = 'createdAt';
    public const string env = 'env';
    public const string scope = 'scope';
    public const string sizeBytes = 'sizeBytes';
    public const string durationSeconds = 'durationSeconds';
    public const string keep = 'keep';
    public const string status = 'status';
    public const string finished = 'finished';
    public const string failureReason = 'failureReason';
    public const string checksumState = 'checksumState';
    public const string verifiedAt = 'verifiedAt';
    public const string shipState = 'shipState';
    public const string shippedAt = 'shippedAt';
    public const string shipError = 'shipError';
    public const string restorePhase = 'restorePhase';
    public const string restoreOutcome = 'restoreOutcome';
    public const string restoreFinishedAt = 'restoreFinishedAt';
    public const string restoreFailureReason = 'restoreFailureReason';
    public const string restoreDatabaseTouched = 'restoreDatabaseTouched';
    public const string restoreMigrationDecision = 'restoreMigrationDecision';
    public const string restoreMigrationBehind = 'restoreMigrationBehind';
    public const string restoreMigrationNotice = 'restoreMigrationNotice';
    public const string holderNode = 'holderNode';
    public const string holderNodeName = 'holderNodeName';
    public const string journalArchiveOmissions = 'journalArchiveOmissions';

    /**
     * @param string $rowKey Stable table row key: the stored backup's id
     * @param string $createdAt ISO-8601 UTC (Z) creation timestamp
     * @param ?string $env Application environment the backup was taken in; null when the record names none
     * @param ?string $scope Backup scope value; null when the record names none
     * @param int $sizeBytes Archive size in bytes
     * @param int $durationSeconds Capture duration in seconds
     * @param bool $keep Whether the backup is pinned out of rotation
     * @param string $status Status value
     * @param ?bool $finished true completed, null failed/incomplete
     * @param ?string $failureReason Why the run failed (error rows only); null otherwise
     * @param BackupChecksumState $checksumState Whether the backup carries a digest and how it last verified;
     *     the digest itself never reaches the browser
     * @param ?string $verifiedAt ISO-8601 UTC (Z) instant of the last verification; null means never verified
     * @param BackupShipState $shipState Whether a copy of this backup exists off the machine, and how the
     *     last attempt at one went; `none` when this installation ships nowhere
     * @param ?string $shippedAt ISO-8601 UTC (Z) instant of the last successful copy; null means never copied
     * @param ?string $shipError Why the last copy attempt failed; null when none has
     * @param ?string $restorePhase Phase value of the restore of THIS archive; null when it was never restored
     * @param ?string $restoreOutcome Terminal status value of that restore; null while it runs or was never run
     * @param ?string $restoreFinishedAt ISO-8601 UTC (Z) instant that restore ended; null while it runs or was never run
     * @param ?string $restoreFailureReason Why that restore failed; null when it succeeded or was never run
     * @param bool $restoreDatabaseTouched Whether the failed restore of this archive had begun replacing the
     *     database; false for a run that never started one
     * @param ?string $restoreMigrationDecision What the migration gate allows for this archive
     *     ({@see RestoreMigrationDecision} value); null on a row with no verdict to carry
     * @param ?int $restoreMigrationBehind Migrations the furthest lagging connection will apply after the
     *     import; null when nothing lags or nothing can be compared
     * @param ?string $restoreMigrationNotice Operator-facing text about this archive's levels: on an
     *     allowed archive one line per connection joined by newlines, on a refused one the gate's single
     *     refusal sentence, which names the connections that are ahead itself; null when there is
     *     nothing to say
     * @param ?string $holderNode Node holding this archive, named only when it cannot be reached from
     *     here; null otherwise
     * @param ?string $holderNodeName Current or last known holder name, null when no holder is shown or known
     * @param list<BackupJournalArchiveMonthOmission> $journalArchiveOmissions Journal archive months this full
     *     copy was published without, each with its reason, in month order; empty for every other copy
     */
    public function __construct(
        public string $rowKey,
        public string $createdAt,
        public ?string $env,
        public ?string $scope,
        public int $sizeBytes,
        public int $durationSeconds,
        public bool $keep,
        public string $status,
        public ?bool $finished,
        public ?string $failureReason,
        public BackupChecksumState $checksumState,
        public ?string $verifiedAt,
        public BackupShipState $shipState,
        public ?string $shippedAt,
        public ?string $shipError,
        // The restore of an archive is a property of the run, not of the archive, and only one
        // archive is ever the restored one - so every other row says "no restore" by omission
        // rather than by five nulls written out at each of its construction sites.
        public ?string $restorePhase = null,
        public ?string $restoreOutcome = null,
        public ?string $restoreFinishedAt = null,
        public ?string $restoreFailureReason = null,
        public bool $restoreDatabaseTouched = false,
        // The migration verdict is a property of the archive, so it rides every stored row - but
        // it is words and a number rather than the gaps themselves: a list would need a reader of
        // its own on the frontend, and every row payload in the framework is flat.
        public ?string $restoreMigrationDecision = null,
        public ?int $restoreMigrationBehind = null,
        public ?string $restoreMigrationNotice = null,
        // One key and not two: out of reach IS a named holder, and a separate flag beside it would
        // let a row claim one thing and carry the other.
        public ?string $holderNode = null,
        public ?string $holderNodeName = null,
        // A list and not words: each month travels with its reason, and only a copy that left a
        // month out names one - every other row says so by omission.
        public array $journalArchiveOmissions = [],
    ) {
    }

    /**
     * Returns the stable table row key.
     *
     * @return string Row key
     */
    public function getRowKey(): string
    {
        return $this->rowKey;
    }

    /**
     * @return string Payload key the row key travels under
     */
    public static function keyField(): string
    {
        return self::rowKey;
    }

    /**
     * Serializes the row to the backup table payload shape.
     *
     * @return array<string, mixed> Row payload
     */
    public function toArray(): array
    {
        return [
            // The key rides the payload under a name the normalizer ignores; `id` would make
            // the whole slot look like an entity fragment on the frontend.
            self::rowKey => $this->rowKey,
            self::createdAt => $this->createdAt,
            self::env => $this->env,
            self::scope => $this->scope,
            self::sizeBytes => $this->sizeBytes,
            self::durationSeconds => $this->durationSeconds,
            self::keep => $this->keep,
            self::status => $this->status,
            self::finished => $this->finished,
            self::failureReason => $this->failureReason,
            self::checksumState => $this->checksumState->value,
            self::verifiedAt => $this->verifiedAt,
            self::shipState => $this->shipState->value,
            self::shippedAt => $this->shippedAt,
            self::shipError => $this->shipError,
            self::restorePhase => $this->restorePhase,
            self::restoreOutcome => $this->restoreOutcome,
            self::restoreFinishedAt => $this->restoreFinishedAt,
            self::restoreFailureReason => $this->restoreFailureReason,
            self::restoreDatabaseTouched => $this->restoreDatabaseTouched,
            self::restoreMigrationDecision => $this->restoreMigrationDecision,
            self::restoreMigrationBehind => $this->restoreMigrationBehind,
            self::restoreMigrationNotice => $this->restoreMigrationNotice,
            self::holderNode => $this->holderNode,
            self::holderNodeName => $this->holderNodeName,
            self::journalArchiveOmissions => array_map(
                static fn(BackupJournalArchiveMonthOmission $omission): array => $omission->toArray(),
                $this->journalArchiveOmissions,
            ),
        ];
    }

    /**
     * Builds a backup row from raw table payload.
     *
     * @param array<string, mixed> $data Raw row payload
     * @return static Reconstructed backup table row
     * @throws InvalidFormatException When the payload is missing a field the row is built from, or carries a
     *     journal archive omission that is not an object naming a YYYY-MM month and a known reason
     */
    public static function fromArray(array $data): static
    {
        return new static(
            rowKey: self::requireString($data, self::rowKey),
            createdAt: self::requireString($data, self::createdAt),
            env: self::optionalString($data, self::env),
            scope: self::optionalString($data, self::scope),
            sizeBytes: self::requireInt($data, self::sizeBytes),
            durationSeconds: self::requireInt($data, self::durationSeconds),
            keep: self::requireBool($data, self::keep),
            status: self::requireString($data, self::status),
            finished: array_key_exists(self::finished, $data) ? self::toTriState($data[self::finished]) : null,
            failureReason: self::optionalString($data, self::failureReason),
            // An unknown or absent state reads back as "no digest": a row that cannot say it was
            // checked must not claim it was.
            checksumState: BackupChecksumState::fromString(
                isset($data[self::checksumState]) ? (string) $data[self::checksumState] : null,
            ) ?? BackupChecksumState::NONE,
            verifiedAt: self::optionalString($data, self::verifiedAt),
            // An unknown or absent state reads back as "ships nowhere", for the reason the
            // checksum one reads back as "no digest": a row that cannot say a copy is owed must
            // not show the operator a copy that is pending forever.
            shipState: BackupShipState::fromString(
                isset($data[self::shipState]) ? (string) $data[self::shipState] : null,
            ) ?? BackupShipState::NONE,
            shippedAt: self::optionalString($data, self::shippedAt),
            shipError: self::optionalString($data, self::shipError),
            restorePhase: self::optionalString($data, self::restorePhase),
            restoreOutcome: self::optionalString($data, self::restoreOutcome),
            restoreFinishedAt: self::optionalString($data, self::restoreFinishedAt),
            restoreFailureReason: self::optionalString($data, self::restoreFailureReason),
            // A row that says nothing about a restore says nothing about its damage either, and
            // "not touched" is the only reading that does not invent reassurance.
            restoreDatabaseTouched: (bool)($data[self::restoreDatabaseTouched] ?? false),
            restoreMigrationDecision: self::optionalString($data, self::restoreMigrationDecision),
            restoreMigrationBehind: self::optionalInt($data, self::restoreMigrationBehind),
            restoreMigrationNotice: self::optionalString($data, self::restoreMigrationNotice),
            holderNode: self::optionalString($data, self::holderNode),
            holderNodeName: self::optionalString($data, self::holderNodeName),
            journalArchiveOmissions: self::readJournalArchiveOmissions($data),
        );
    }

    /**
     * Reads the journal archive months the copy was published without.
     *
     * @param array<string, mixed> $data Raw row payload
     * @return list<BackupJournalArchiveMonthOmission> Omitted months in their order; empty when the payload names none
     * @throws InvalidFormatException When the field is not a list of objects naming a YYYY-MM month and a known reason
     */
    private static function readJournalArchiveOmissions(array $data): array
    {
        $omissions = [];
        foreach (self::optionalArray($data, self::journalArchiveOmissions) ?? [] as $omission) {
            if (!is_array($omission)) {
                throw new InvalidFormatException('Backup row carries a journal archive omission that is not an object');
            }
            $omissions[] = BackupJournalArchiveMonthOmission::fromArray($omission);
        }

        return $omissions;
    }

    /**
     * Normalizes a raw finished value to the tri-state used by the frontend.
     *
     * @param mixed $value Raw finished value
     * @return ?bool true, false, or null
     */
    private static function toTriState(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }
}

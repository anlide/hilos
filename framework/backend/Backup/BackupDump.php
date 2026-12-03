<?php

declare(strict_types=1);

namespace Hilos\Backup;

use Hilos\Backup\Exception\BackupMetadataIncompleteException;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;

/**
 * What the dump step of one backup run produced, and what placing the journal's archive files added, before the run packs it.
 *
 * A run by hand keeps it in memory from the dump to the pack. A full copy the backup agent drives
 * in stages (HIL-2393) hands it over in the attempt's dump file: the dump child writes it, the
 * agent adds the outcome of placing the archived files, and the pack child reads it. The file is
 * internal to one attempt and never published, but its reader refuses a malformed one all the same.
 */
final class BackupDump extends BaseDTO
{
    public const string connections = 'connections';
    public const string journalArchive = 'journalArchive';
    public const string journalArchiveMeta = 'journalArchiveMeta';

    /**
     * @param list<BackupConnectionMeta> $connections Connections dumped, in the order they were taken
     * @param ?BackupJournalArchive $journalArchive Archive batch list fixed with the journal's SQL, or null when the
     *     run took the journal without the window: a schema copy, or an installation without the journal
     * @param ?BackupJournalArchiveMeta $journalArchiveMeta The copy's batch list once the archived files are placed,
     *     or null while they are not, and always for a run without the window
     */
    public function __construct(
        public readonly array $connections,
        public readonly ?BackupJournalArchive $journalArchive,
        public readonly ?BackupJournalArchiveMeta $journalArchiveMeta = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data Dump file payload
     * @return static Restored dump
     * @throws InvalidFormatException When a field is absent or of the wrong type, or a list is malformed
     * @throws BackupMetadataIncompleteException When the placed batch list contradicts itself
     */
    public static function fromArray(array $data): static
    {
        $rows = self::requireArray($data, self::connections);
        if (!array_is_list($rows)) {
            throw new InvalidFormatException('Backup dump carries its connections as a map');
        }

        $connections = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidFormatException('Backup dump carries a connection that is not an object');
            }
            $connections[] = BackupConnectionMeta::fromArray($row);
        }

        $window = self::requireNullableArray($data, self::journalArchive);
        $meta = self::requireNullableArray($data, self::journalArchiveMeta);

        return new static(
            $connections,
            $window === null ? null : BackupJournalArchive::fromArray($window),
            $meta === null ? null : BackupJournalArchiveMeta::fromArray($meta),
        );
    }

    /**
     * @return array<string, mixed> Dump file payload
     */
    public function toArray(): array
    {
        return [
            self::connections => array_map(
                static fn(BackupConnectionMeta $connection): array => $connection->toArray(),
                $this->connections,
            ),
            self::journalArchive => $this->journalArchive?->toArray(),
            self::journalArchiveMeta => $this->journalArchiveMeta?->toArray(),
        ];
    }

    /**
     * @param BackupJournalArchiveMeta $meta The copy's batch list, built once the archived files are placed
     * @return static The same dump carrying the list
     */
    public function withJournalArchiveMeta(BackupJournalArchiveMeta $meta): static
    {
        return new static($this->connections, $this->journalArchive, $meta);
    }
}

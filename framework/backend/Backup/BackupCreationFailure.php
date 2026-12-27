<?php

declare(strict_types=1);

namespace Hilos\Backup;

/**
 * The reasons a failed create attempt may put in a notice or a history row.
 *
 * The writer reports a known cause or points to the server log, naming the last
 * phase when available. The history reader recognizes the same set of messages.
 */
final class BackupCreationFailure
{
    public const string SEE_LOG = 'See the server log for this backup ID.';
    public const string START_PROCESS = 'Could not start the backup process.';
    public const string READ_DUMP = 'Could not read the backup dump.';
    public const string PREPARE_ARCHIVE = 'Could not prepare the change log archive for the backup.';

    public const string TIMEOUT = 'timed out after %ds';
    public const string SNAPSHOT_TIMEOUT = 'timed out after %ds waiting for the change log archive to be ready';
    public const string PLACEMENT_TIMEOUT = 'timed out after %ds placing the change log archive into the copy';
    public const string STUCK_MONTH = 'change log month %s is stuck moving to or from the archive';

    public const string NO_SPACE = 'insufficient free space';
    public const string NO_PLACEMENT_SPACE = 'insufficient free space to place the change log archive';
    public const string SPACE_ESTIMATE = 'Insufficient free space for %s backup: '
        . 'need %d bytes (estimated from %d recent runs × %.2f margin), %d bytes free';
    public const string SPACE_FLOOR = 'Insufficient free space for %s backup: '
        . 'need %d bytes (minimum free-space floor), %d bytes free';
    public const string NO_ESTIMATE = 'Refusing %s backup: no prior successful run carries a dump size to estimate from '
        . 'and BACKUP_REFUSE_WITHOUT_ESTIMATE is set (%d bytes free)';
    public const string PLACEMENT_SPACE = 'Insufficient free space to place the change log archive into the %s backup: '
        . 'need %d bytes (%d archive bytes × %d × %.2f margin), %d bytes free';

    private const array PHASE_MESSAGES = [
        BackupPhase::DUMPING->value => 'Last reported phase: dumping the databases. ' . self::SEE_LOG,
        BackupPhase::ARCHIVING->value => 'Last reported phase: packing the backup archive. ' . self::SEE_LOG,
        BackupPhase::DIGESTING->value => 'Last reported phase: calculating the backup checksum. ' . self::SEE_LOG,
        BackupPhase::PUBLISHING->value => 'Last reported phase: publishing the backup. ' . self::SEE_LOG,
    ];

    /**
     * A progress marker confirms that the child entered a phase. The server log carries the diagnosis.
     *
     * @param ?BackupPhase $phase Last phase announced by the failed child, if known
     * @return string Server-log hint with the last reported phase when available
     */
    public static function forPhase(?BackupPhase $phase): string
    {
        return $phase === null ? self::SEE_LOG : self::PHASE_MESSAGES[$phase->value];
    }

    /**
     * Projects a reason from disk, accepting only a whole sentence with constrained substitutions.
     *
     * @param ?string $reason Stored reason, or null when the sidecar has no detail
     * @return ?string Known reason, a server-log hint for free text, or null
     */
    public static function forHistory(?string $reason): ?string
    {
        if ($reason === null || in_array($reason, [
            self::SEE_LOG,
            self::START_PROCESS,
            self::READ_DUMP,
            self::PREPARE_ARCHIVE,
            self::NO_SPACE,
            self::NO_PLACEMENT_SPACE,
            ...array_values(self::PHASE_MESSAGES),
        ], true)) {
            return $reason;
        }

        $scopes = implode('|', array_column(BackupScope::cases(), 'value'));
        foreach ([
            self::TIMEOUT,
            self::SNAPSHOT_TIMEOUT,
            self::PLACEMENT_TIMEOUT,
            self::STUCK_MONTH,
            self::SPACE_ESTIMATE,
            self::SPACE_FLOOR,
            self::NO_ESTIMATE,
            self::PLACEMENT_SPACE,
        ] as $format) {
            $pattern = strtr(preg_quote($format, '~'), [
                '%s' => $format === self::STUCK_MONTH ? '[0-9]{4}-(?:0[1-9]|1[0-2])' : '(?:' . $scopes . ')',
                '%d' => '(?:0|[1-9][0-9]{0,18})',
                '%\.2f' => '[0-9]+[.,][0-9]{2}',
            ]);
            if (preg_match('~\A' . $pattern . '\z~', $reason) === 1) {
                return $reason;
            }
        }

        return self::SEE_LOG;
    }
}

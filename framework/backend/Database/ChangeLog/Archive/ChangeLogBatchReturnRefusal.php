<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

/** Persisted refusal codes and their wording for an archived month. */
enum ChangeLogBatchReturnRefusal: string
{
    case FileMissing = 'file_missing';
    case FileDamaged = 'file_damaged';
    case FileSchema = 'file_schema';
    case Database = 'database';

    /**
     * @param string $month UTC receipt month in YYYY-MM form
     * @param string $fileName Active archive file name
     * @return string The refusal shown to the person requesting the return
     */
    public function words(string $month, string $fileName): string
    {
        return match ($this) {
            self::FileMissing => "Month {$month} stays in the archive: its file {$fileName} is missing",
            self::FileDamaged => "Month {$month} stays in the archive: its file {$fileName} is damaged",
            self::FileSchema => "Month {$month} stays in the archive: its file was written for another form of the journal tables",
            self::Database => "Month {$month} stays in the archive: the journal database did not take its rows",
        };
    }
}

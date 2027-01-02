<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * One unfinished cut of a node's journal: its moment and the files that hold what the journal had accepted by then (HIL-2845).
 *
 * Taken and kept by {@see AnalyticsJournalAgent}, one at a time and in memory only. The cut is
 * settled once the journal has deleted every one of these files on a receipt of the writer.
 * Lines that reach the open file after the cut travel with it; files opened later are not waited for.
 */
final class AnalyticsJournalCheckpoint
{
    /** @var string Key of one exchange between the writer and a node: 16 random bytes in lowercase hex */
    private const string WATCH_KEY_PATTERN = '/\A[0-9a-f]{32}\z/';

    /** @var array<string, true> Names of the files still waiting for their receipt */
    private array $awaited;

    /**
     * @param string $watchKey Key of the exchange the cut was taken under
     * @param int $throughTs Moment of the cut on the node's clock, in milliseconds
     * @param list<string> $files Ready names of the files that were not confirmed at that moment
     */
    public function __construct(
        public readonly string $watchKey,
        public readonly int $throughTs,
        array $files,
    ) {
        $this->awaited = array_fill_keys($files, true);
    }

    /**
     * @param string $key Key read from the wire
     * @return bool Whether it has the shape of an exchange key
     */
    public static function isWatchKey(string $key): bool
    {
        return preg_match(self::WATCH_KEY_PATTERN, $key) === 1;
    }

    /**
     * Strikes off a file the journal deleted on a receipt; a file this cut does not wait for changes nothing.
     *
     * @param string $file Ready name of the deleted file
     */
    public function strikeOff(string $file): void
    {
        unset($this->awaited[$file]);
    }

    /**
     * @return bool Whether every file of the cut is confirmed and deleted
     */
    public function isSettled(): bool
    {
        return $this->awaited === [];
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog;

use Hilos\BaseDTO;
use Hilos\Constants\SocketConstants;
use Hilos\Database\Entity\Item\ChangeLogEntry;

/**
 * Cuts the keys one receipt's custom triggers touched in one table into bounded portions.
 *
 * Every portion travels to the table's owner as its own CHANGE_LOG_CUSTOM_TRIGGER_ROWS, so it is bounded twice:
 * by the number of keys, which bounds the owner's reread of one frame, and by the bytes of the keys,
 * which keeps every frame well below the worker line ceiling.
 */
final class CustomTriggerRowsPortions
{
    /** @var string Journal mutation of a row recorded as created */
    public const string CREATE = 'create';

    /** @var string Journal mutation of a row recorded as updated */
    public const string UPDATE = 'update';

    /** @var string Journal mutation of a row recorded as deleted */
    public const string DELETE = 'delete';

    /** @var int Most distinct keys in one portion: the owner rereads and announces each of them within one frame */
    public const int MAX_KEYS = 128;

    /**
     * Most bytes of keys in one portion, measured as on the worker line.
     *
     * A sixteenth of the line ceiling leaves the frame envelope ample room, so no portion comes near the ceiling.
     */
    public const int MAX_KEY_BYTES = SocketConstants::MAX_AGENT_SIGNAL_BYTES / 16;

    /** @var int The same JSON encoding the worker line gives a payload ({@see BaseDTO::toJson()}) */
    private const int LINE_JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** @var list<string> Mutation lists of a portion in payload order */
    private const array MUTATIONS = [self::CREATE, self::UPDATE, self::DELETE];

    /**
     * Drops exact repeats and cuts the keys into portions in order of each key's first touch.
     *
     * A key touched under several mutations stands in each of their lists, always within one portion, so a delete
     * and a recreate of one key reach the owner together. A portion closes when the next key would pass either
     * limit; it always holds at least one key. A key costs its JSON bytes plus a separator once per list it stands in.
     *
     * @param list<array{record_key: list<int|string>, mutation_type: string}> $touches Rows of one table in journal order
     * @param int $maxKeys Most distinct keys in one portion
     * @param int $maxBytes Most bytes of keys in one portion
     * @return list<array{create: list<list<int|string>>, update: list<list<int|string>>, delete: list<list<int|string>>}> Portions
     */
    public static function cut(array $touches, int $maxKeys = self::MAX_KEYS, int $maxBytes = self::MAX_KEY_BYTES): array
    {
        $keys = [];
        $mutations = [];
        foreach ($touches as $touch) {
            // The journal stores key values in the declared primary-key order.
            $values = $touch[ChangeLogEntry::record_key];
            $index = serialize($values);
            $keys[$index] = $values;
            $mutations[$index][$touch[ChangeLogEntry::mutation_type]] = true;
        }

        $empty = array_fill_keys(self::MUTATIONS, []);
        $portions = [];
        $portion = $empty;
        $portionKeys = 0;
        $portionBytes = 0;
        foreach ($keys as $index => $values) {
            $lists = array_values(array_filter(self::MUTATIONS, static fn (string $mutation): bool => isset($mutations[$index][$mutation])));
            $bytes = count($lists) * (self::lineBytes($values, $maxBytes) + 1);
            if ($portionKeys > 0 && ($portionKeys >= $maxKeys || $portionBytes + $bytes > $maxBytes)) {
                $portions[] = $portion;
                $portion = $empty;
                $portionKeys = 0;
                $portionBytes = 0;
            }

            foreach ($lists as $mutation) {
                $portion[$mutation][] = $values;
            }
            $portionKeys++;
            $portionBytes += $bytes;
        }

        if ($portionKeys > 0) {
            $portions[] = $portion;
        }

        return $portions;
    }

    /**
     * @param list<int|string> $values Primary key values
     * @param int $maxBytes Most bytes of keys in one portion
     * @return int Bytes the key takes in a worker line
     */
    private static function lineBytes(array $values, int $maxBytes): int
    {
        $json = json_encode($values, self::LINE_JSON_FLAGS);

        // A list of integers and strings with invalid UTF-8 substituted always encodes; were it not to,
        // the key would count as the whole limit and ride in a portion of its own.
        return $json === false ? $maxBytes : strlen($json);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Socket\Transport;

use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\DTO\TableViewportDeltaDTO;
use Hilos\Core\Table\DTO\TableWindowDescriptorDTO;
use Hilos\Core\Table\DTO\TableWindowSignalData;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTable;
use Hilos\Tables\Integrations\HilosIntegrationsServiceKeysTableRow;

/**
 * Recovers object/list shapes lost in associative decoding of typed browser signals.
 *
 * @internal Used by the worker and peer envelope readers before hydrating their signal.
 */
final class BrowserSignalJsonShape
{
    private const string JSON_WHITESPACE = " \t\r\n";

    private const string JSON_STRING_BOUNDARIES = '"\\';

    /**
     * Restores Service keys route parameter maps on addressed frames and optionally
     * retains the worker reader's existing nested window filter recovery.
     *
     * @param array<string, mixed> $frame Associatively decoded transport envelope
     * @param string $json Original, already validated JSON frame
     * @param string $signalField Envelope member that carries the signal
     * @param bool $restorePageFilters Whether to run the worker-only filter pass
     * @return array<string, mixed> Transport envelope with selected JSON shapes restored
     */
    public static function restore(array $frame, string $json, string $signalField, bool $restorePageFilters = false): array
    {
        $signal = $frame[$signalField] ?? null;
        if (($signal[SignalPayloadConstants::FIELD_DATA_TYPE] ?? null) !== WebSocketSignalData::class) {
            return $frame;
        }

        $envelope = $signal[SignalPayloadConstants::FIELD_DATA] ?? null;
        $payload = $envelope[SignalPayloadConstants::FIELD_DATA] ?? null;
        if (!is_array($payload)) {
            return $frame;
        }

        $payloadType = $envelope[SignalPayloadConstants::FIELD_DATA_TYPE] ?? null;
        $payloadPath = [$signalField, SignalPayloadConstants::FIELD_DATA, SignalPayloadConstants::FIELD_DATA];
        $addressed = ($signal['signalType'] ?? null) === SignalTypeConstants::WS_USER;
        $signalName = $signal['signalName'] ?? null;
        $restored = match (true) {
            $signalName === SignalTypeConstants::PAGE_RESPONSE && $payloadType === PageResponseSignalData::class
                => self::restorePageWindows($payload, $json, $payloadPath, $restorePageFilters, $addressed),
            $addressed && $signalName === SignalTypeConstants::TABLE_WINDOW && $payloadType === TableWindowSignalData::class
                && ($payload[TableWindowSignalData::tableKey] ?? null) === HilosIntegrationsServiceKeysTable::TABLE
                => self::restoreTableWindow($payload, $json, $payloadPath),
            $addressed && $signalName === SignalTypeConstants::TABLE_VIEWPORT_DELTA && $payloadType === TableViewportDeltaDTO::class
                && ($payload[TableViewportDeltaDTO::tableKey] ?? null) === HilosIntegrationsServiceKeysTable::TABLE
                => self::restoreViewportDelta($payload, $json, $payloadPath),
            default => null,
        };

        if ($restored !== null) {
            $frame[$signalField][SignalPayloadConstants::FIELD_DATA][SignalPayloadConstants::FIELD_DATA] = $restored;
        }

        return $frame;
    }

    /**
     * The filter trigger and restoration order are shared with the worker's existing
     * filter pass. Service keys rows can require recovery even with a flat filter.
     *
     * @param array<string, mixed> $payload Decoded page response
     * @param string $json Original, already validated frame
     * @param list<string> $payloadPath Path from the frame to the page response
     * @param bool $restoreFilters Whether this transport restores nested filter shapes
     * @param bool $restoreServiceKeys Whether this signal is addressed to one socket
     * @return ?array<string, mixed> Restored response, or null when no pass applies
     */
    private static function restorePageWindows(
        array $payload,
        string $json,
        array $payloadPath,
        bool $restoreFilters,
        bool $restoreServiceKeys,
    ): ?array {
        $windows = $payload[PageResponseSignalData::payload][PagePayload::windows] ?? null;
        if (!is_array($windows) || $windows === []) {
            return null;
        }

        // A flat filter survives associative decoding. PagePayload::toArray() restores its root.
        $restoreFilters = $restoreFilters && array_any($windows, static fn (mixed $window): bool => is_array($window)
            && is_array($window[TableWindowDescriptorDTO::FILTER] ?? null)
            && array_any($window[TableWindowDescriptorDTO::FILTER], static fn (mixed $value): bool => is_array($value)));
        $serviceRows = $windows[HilosIntegrationsServiceKeysTable::TABLE][PagePayload::rows] ?? null;
        $restoreServiceKeys = $restoreServiceKeys && is_array($serviceRows) && array_any($serviceRows, self::hasAmbiguousSectionParams(...));
        if (!$restoreFilters && !$restoreServiceKeys) {
            return null;
        }

        $windowsRange = self::jsonObjectMemberRange(
            $json, [0, strlen($json)], [...$payloadPath, PageResponseSignalData::payload, PagePayload::windows],
        );
        if ($windowsRange === null || $json[$windowsRange[0]] !== '{') {
            return null;
        }

        foreach (self::jsonMemberRanges($json, ...$windowsRange) as $tableKey => $windowRange) {
            $restoreRows = $restoreServiceKeys && $tableKey === HilosIntegrationsServiceKeysTable::TABLE;
            if (!$restoreFilters && !$restoreRows) {
                continue;
            }

            $members = self::jsonMemberRanges($json, ...$windowRange);
            $filterRange = $members[TableWindowDescriptorDTO::FILTER] ?? null;
            if ($restoreFilters && $filterRange !== null && $json[$filterRange[0]] === '{' && is_array($windows[$tableKey] ?? null)) {
                $offset = $filterRange[0];
                $windows[$tableKey][TableWindowDescriptorDTO::FILTER] = (array) self::pageResponseFilterValue($json, $offset, $filterRange[1]);
            }

            if ($restoreRows && isset($members[PagePayload::rows])) {
                $windows[$tableKey][PagePayload::rows] = self::restoreServiceKeyRows($serviceRows, $json, $members[PagePayload::rows]);
            }
        }
        $payload[PageResponseSignalData::payload][PagePayload::windows] = $windows;

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload Decoded Service keys window
     * @param string $json Original, already validated frame
     * @param list<string> $payloadPath Path from the frame to the window
     * @return ?array<string, mixed> Restored window, or null when no pass applies
     */
    private static function restoreTableWindow(array $payload, string $json, array $payloadPath): ?array
    {
        $rows = $payload[TableWindowSignalData::rows] ?? null;
        if (!is_array($rows) || !array_any($rows, self::hasAmbiguousSectionParams(...))) {
            return null;
        }

        $rowsRange = self::jsonObjectMemberRange($json, [0, strlen($json)], [...$payloadPath, TableWindowSignalData::rows]);
        if ($rowsRange === null) {
            return null;
        }

        $payload[TableWindowSignalData::rows] = self::restoreServiceKeyRows($rows, $json, $rowsRange);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload Decoded Service keys viewport delta
     * @param string $json Original, already validated frame
     * @param list<string> $payloadPath Path from the frame to the delta
     * @return ?array<string, mixed> Restored delta, or null when no pass applies
     */
    private static function restoreViewportDelta(array $payload, string $json, array $payloadPath): ?array
    {
        $row = $payload[TableViewportDeltaDTO::row] ?? null;
        if (!self::hasAmbiguousSectionParams($row)) {
            return null;
        }

        $rowRange = self::jsonObjectMemberRange($json, [0, strlen($json)], [...$payloadPath, TableViewportDeltaDTO::row]);
        if ($rowRange === null) {
            return null;
        }

        $payload[TableViewportDeltaDTO::row] = self::restoreServiceKeyRow($row, $json, $rowRange);

        return $payload;
    }

    /**
     * Empty maps and maps with sequential numeric keys decode to PHP lists.
     *
     * @param mixed $row Decoded candidate row
     * @return bool Whether the route parameter container could have either JSON shape
     */
    private static function hasAmbiguousSectionParams(mixed $row): bool
    {
        $params = $row[PagePayload::slots][HilosIntegrationsServiceKeysTable::ROW_SLOT][HilosIntegrationsServiceKeysTableRow::sectionParams]
            ?? null;

        return is_array($params) && array_is_list($params);
    }

    /**
     * @param array<int|string, mixed> $rows Decoded window rows
     * @param string $json Original, already validated frame
     * @param array{int, int} $rowsRange Half-open byte range of the window rows
     * @return array<int|string, mixed> Rows with their route parameter maps restored
     */
    private static function restoreServiceKeyRows(array $rows, string $json, array $rowsRange): array
    {
        foreach (self::jsonMemberRanges($json, ...$rowsRange) as $index => $rowRange) {
            if (self::hasAmbiguousSectionParams($rows[$index] ?? null)) {
                $rows[$index] = self::restoreServiceKeyRow($rows[$index], $json, $rowRange);
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row Decoded row with ambiguous route parameters
     * @param string $json Original, already validated frame
     * @param array{int, int} $rowRange Half-open byte range of the row
     * @return array<string, mixed> Row preserving the original route parameter shape
     */
    private static function restoreServiceKeyRow(array $row, string $json, array $rowRange): array
    {
        $paramsPath = [PagePayload::slots, HilosIntegrationsServiceKeysTable::ROW_SLOT, HilosIntegrationsServiceKeysTableRow::sectionParams];
        $paramsRange = self::jsonObjectMemberRange($json, $rowRange, $paramsPath);
        if ($paramsRange !== null && $json[$paramsRange[0]] === '{') {
            [$slots, $slot, $params] = $paramsPath;
            $row[$slots][$slot][$params] = (object) $row[$slots][$slot][$params];
        }

        return $row;
    }

    /**
     * @param string $json Original, already validated frame
     * @param array{int, int} $range Half-open range from which to start
     * @param list<string> $path Successive JSON object keys
     * @return ?array{int, int} Half-open range of the selected value if present
     */
    private static function jsonObjectMemberRange(string $json, array $range, array $path): ?array
    {
        foreach ($path as $key) {
            [$start, $end] = $range;
            $start += strspn($json, self::JSON_WHITESPACE, $start, $end - $start);
            if ($json[$start] !== '{') {
                return null;
            }
            $range = self::jsonMemberRanges($json, $start, $end)[$key] ?? null;
            if ($range === null) {
                return null;
            }
        }

        return $range;
    }

    /**
     * Consumes one filter value in a single forward traversal of the immutable frame.
     * Only decoded children and O(depth) cursors survive recursion, never raw container copies.
     * Only list-shaped object maps need a cast; associative maps retain NUL-prefixed keys.
     *
     * @param string $json Original worker frame, already validated by the native decoder
     * @param int $offset Value start, advanced just past the consumed value
     * @param int $end Exclusive upper bound of the selected filter in the frame
     * @return mixed Filter value with its original JSON container shapes
     */
    private static function pageResponseFilterValue(string $json, int &$offset, int $end): mixed
    {
        $offset += strspn($json, self::JSON_WHITESPACE, $offset, $end - $offset);
        if ($json[$offset] !== '{' && $json[$offset] !== '[') {
            return self::jsonScalarValue($json, $offset, $end);
        }

        $isObject = $json[$offset] === '{';
        $offset++;
        $filter = [];
        while ($offset < $end) {
            $offset += strspn($json, self::JSON_WHITESPACE, $offset, $end - $offset);
            if ($json[$offset] === '}' || $json[$offset] === ']') {
                $offset++;
                break;
            }
            if ($isObject) {
                $key = self::jsonScalarValue($json, $offset, $end);
                $offset += strspn($json, self::JSON_WHITESPACE, $offset, $end - $offset);
                $offset++;
                $filter[$key] = self::pageResponseFilterValue($json, $offset, $end);
            } else {
                $filter[] = self::pageResponseFilterValue($json, $offset, $end);
            }
            $offset += strspn($json, self::JSON_WHITESPACE, $offset, $end - $offset);
            if ($json[$offset] === ',') {
                $offset++;
            }
        }

        return $isObject && array_is_list($filter) ? (object) $filter : $filter;
    }

    /**
     * Reads one validated scalar or object key with native JSON scalar semantics.
     * The only raw slice lives for this decode; no container is materialized as a string.
     *
     * @param string $json Original, already validated frame
     * @param int $offset First non-whitespace byte, advanced just past the scalar
     * @param int $end Exclusive upper bound of the selected filter in the frame
     * @return mixed Decoded scalar or string key
     */
    private static function jsonScalarValue(string $json, int &$offset, int $end): mixed
    {
        $start = $offset;
        if ($json[$offset] === '"') {
            $offset++;
            while ($offset < $end) {
                $offset += strcspn($json, self::JSON_STRING_BOUNDARIES, $offset, $end - $offset);
                if ($json[$offset] === '"') {
                    $offset++;
                    break;
                }
                $offset += 2;
            }
        } else {
            $offset += strcspn($json, ',]}' . self::JSON_WHITESPACE, $offset, $end - $offset);
        }

        return json_decode(substr($json, $start, $offset - $start), true);
    }

    /**
     * Selects the immediate child byte ranges of one JSON container.
     * The native decoder has already checked syntax and nesting. This boundary scan skips
     * quoted/escaped bytes without copying containers; filter recursion uses its own cursor.
     *
     * @param string $json Original, already validated frame
     * @param int $start Inclusive start of the selected value, possibly preceded by whitespace
     * @param int $end Exclusive end of the selected value in the frame
     * @return array<string|int, array{int, int}> Half-open child ranges; empty for a scalar or empty container
     */
    private static function jsonMemberRanges(string $json, int $start, int $end): array
    {
        $start += strspn($json, self::JSON_WHITESPACE, $start, $end - $start);
        if ($json[$start] !== '{' && $json[$start] !== '[') {
            return [];
        }

        $members = [];
        $start++;
        $colon = null;
        $depth = 0;
        for ($offset = $start; $offset < $end; $offset++) {
            $offset += strcspn($json, '"{}[],:', $offset, $end - $offset);
            $byte = $json[$offset];
            if ($byte === '"') {
                $offset++;
                while ($offset < $end) {
                    $offset += strcspn($json, self::JSON_STRING_BOUNDARIES, $offset, $end - $offset);
                    if ($json[$offset] === '"') {
                        break;
                    }
                    $offset += 2;
                }
                continue;
            }
            if ($byte === '{' || $byte === '[') {
                $depth++;
            } elseif (($byte === '}' || $byte === ']') && $depth > 0) {
                $depth--;
            } elseif ($depth === 0 && $byte === ':') {
                $colon = $offset;
            } elseif ($depth === 0 && ($byte === ',' || $byte === '}' || $byte === ']')) {
                $valueStart = $colon === null ? $start : $colon + 1;
                $valueStart += strspn($json, self::JSON_WHITESPACE, $valueStart, $offset - $valueStart);
                if ($valueStart < $offset) {
                    $key = $colon === null ? count($members) : json_decode(substr($json, $start, $colon - $start), true);
                    $members[$key] = [$valueStart, $offset];
                }
                if ($byte !== ',') {
                    break;
                }
                $start = $offset + 1;
                $colon = null;
            }
        }

        return $members;
    }
}

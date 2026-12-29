<?php

declare(strict_types=1);

namespace Hilos\Database\Object;

use Hilos\Core\Analytics\AnalyticsWindowAnchor;
use Hilos\Core\Analytics\AnalyticsWindowOrder;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Table\TableAnchorDirection;
use Hilos\Database\SqlSortDirection;

/** SQL fragments for a strict analytics window over caller-owned columns. */
final class AnalyticsWindowSql
{
    /**
     * @param string $momentColumn Fixed moment column from the query
     * @param string $numberColumn Fixed row-number column from the query
     * @param AnalyticsWindowOrder $order Canonical order
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @return string Order in which to fetch the nearest rows
     */
    public static function orderBy(
        string $momentColumn,
        string $numberColumn,
        AnalyticsWindowOrder $order,
        TableAnchorDirection $direction,
    ): string {
        $sqlDirection = self::descending($order, $direction) ? SqlSortDirection::DESC : SqlSortDirection::ASC;
        return $order === AnalyticsWindowOrder::NUMBER
            ? "{$numberColumn} {$sqlDirection}" : "{$momentColumn} {$sqlDirection}, {$numberColumn} {$sqlDirection}";
    }

    /**
     * @param string $momentColumn Fixed moment column from the query
     * @param string $numberColumn Fixed row-number column from the query
     * @param AnalyticsWindowOrder $order Canonical order
     * @param ?AnalyticsWindowAnchor $anchor Complete key, or null for an edge
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @param list<mixed> $params Bound parameters extended by the predicate
     * @return string Strict predicate with leading AND, empty at an edge
     * @throws InvalidArgumentException When a time anchor has no moment
     */
    public static function anchorClause(
        string $momentColumn,
        string $numberColumn,
        AnalyticsWindowOrder $order,
        ?AnalyticsWindowAnchor $anchor,
        TableAnchorDirection $direction,
        array &$params,
    ): string {
        if ($anchor === null) {
            return '';
        }
        $operator = self::descending($order, $direction) ? '<' : '>';
        if ($order === AnalyticsWindowOrder::NUMBER) {
            $params[] = $anchor->id;
            return " AND {$numberColumn} {$operator} ?";
        }
        if ($anchor->moment === null) {
            throw new InvalidArgumentException('Analytics time anchor requires a source moment');
        }
        array_push($params, $anchor->moment, $anchor->moment, $anchor->id);
        return " AND ({$momentColumn} {$operator} ? OR ({$momentColumn} = ? AND {$numberColumn} {$operator} ?))";
    }

    /**
     * @param AnalyticsWindowOrder $order Canonical order
     * @param TableAnchorDirection $direction Side of the anchor to read
     * @return bool Whether the database reads in descending order
     */
    private static function descending(AnalyticsWindowOrder $order, TableAnchorDirection $direction): bool
    {
        return ($order === AnalyticsWindowOrder::TIME_DESC) === ($direction === TableAnchorDirection::After);
    }
}

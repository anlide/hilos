<?php

declare(strict_types=1);

namespace Hilos\Database\ResultSet;

use Hilos\Tests\Unit\Database\CatalogHistoryResult;

/** @return list<object{name: string}> */
function mysqli_fetch_fields(CatalogHistoryResult $result): array
{
    return array_map(static fn (string $column): object => (object)['name' => $column], array_keys($result->row));
}

function mysqli_data_seek(CatalogHistoryResult $result): bool
{
    $result->rewindRow();

    return true;
}

/** @return ?array<string, mixed> */
function mysqli_fetch_assoc(CatalogHistoryResult $result): ?array
{
    return $result->fetchRow();
}

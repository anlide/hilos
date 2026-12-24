<?php

declare(strict_types=1);

namespace Hilos\Core\Analytics;

/**
 * What happened to the stored row of a setting, as the analytics journal and its table name it.
 *
 * The operation is that of the row, not of the button behind it: a value put under a key for the
 * first time creates the row, and a reset to the catalog default deletes it, as the removal of an
 * orphan key does.
 */
enum AnalyticsSettingOperation: string
{
    case Create = 'create';
    case Update = 'update';
    case Delete = 'delete';
}

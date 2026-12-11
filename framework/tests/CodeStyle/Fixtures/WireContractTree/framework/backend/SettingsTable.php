<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * Look-alike: a table carries BROWSER and ACTIONS too, but reaches no page base, so it declares nothing.
 */
final class SettingsTable
{
    public const array ACTIONS = ['table_loose' => self::class];

    public const array BROWSER = [BrowserKey::SIGNAL => 'subscription_table_settings'];
}

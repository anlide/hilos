<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\scripts;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;
use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\WireNames;

/**
 * A page declared in a root the index reads but no owner holds: its actions have no home to sample in.
 */
final class ScriptPage extends PageBase
{
    public const array ACTIONS = [WireNames::COVERED => self::class];
}

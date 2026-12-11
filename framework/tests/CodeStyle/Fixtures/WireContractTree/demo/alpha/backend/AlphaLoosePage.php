<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\alpha\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;

/**
 * Keys an action by a bare string: the guard cannot read the name, so the declaration is fixed, not recorded.
 */
final class AlphaLoosePage extends PageBase
{
    public const array ACTIONS = ['alpha_loose' => self::class];
}

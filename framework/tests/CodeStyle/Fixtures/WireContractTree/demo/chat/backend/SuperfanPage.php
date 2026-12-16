<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\chat\backend;

use Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend\PageBase;

/** The Chat actions with conditional browser proof and a neighbor that always needs it. */
final class SuperfanPage extends PageBase
{
    public const string RUN_START = 'superfan_agent_run_start';

    public const string RUN_STOP = 'superfan_agent_run_stop';

    public const string RUN_RESTART = 'superfan_agent_run_restart';

    public const array ACTIONS = [
        self::RUN_START => self::class,
        self::RUN_STOP => self::class,
        self::RUN_RESTART => self::class,
    ];
}

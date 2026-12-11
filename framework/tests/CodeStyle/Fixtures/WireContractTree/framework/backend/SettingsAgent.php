<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\backend;

/**
 * A framework agent whose one action has nothing at all: no sample and no test on either side.
 */
final class SettingsAgent extends AgentBase
{
    public const array AGENT_ACTIONS = [WireNames::AGENT_RUN => self::class];
}

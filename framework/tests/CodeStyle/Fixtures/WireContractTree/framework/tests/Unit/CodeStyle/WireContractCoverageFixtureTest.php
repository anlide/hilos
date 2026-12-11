<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\tests\Unit\CodeStyle;

/**
 * Stands in for the test that pins this rule's report, which names the toy tree's addresses and covers no contract.
 */
final class WireContractCoverageFixtureTest
{
    /**
     * @return list<string> Samples this test reads
     */
    public function samples(): array
    {
        return [
            'action/agent_run.json',
        ];
    }
}

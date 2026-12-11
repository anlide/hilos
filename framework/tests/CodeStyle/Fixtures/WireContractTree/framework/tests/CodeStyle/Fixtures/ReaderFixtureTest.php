<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\tests\CodeStyle\Fixtures;

/**
 * Stands in for a guard fixture, which names whatever its case needs and covers no contract.
 */
final class ReaderFixtureTest
{
    /**
     * @return list<string> Samples this test reads
     */
    public function samples(): array
    {
        return [
            'action/reader_only.json',
            'frame/ping.json',
        ];
    }
}

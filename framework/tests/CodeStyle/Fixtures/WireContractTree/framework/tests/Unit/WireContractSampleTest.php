<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\tests\Unit;

/**
 * Stands in for the sample reader's own test, which names made-up addresses and covers no contract.
 */
final class WireContractSampleTest
{
    /**
     * @return list<string> Samples this test reads
     */
    public function samples(): array
    {
        return [
            'action/reader_only.json',
        ];
    }
}

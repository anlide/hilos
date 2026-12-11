<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\demo\alpha\tests;

/**
 * Stands in for a demo PHP test; it covers the demo's contracts and never the framework's.
 */
final class AlphaBoardPageTest
{
    /**
     * @return list<string> Samples this test reads
     */
    public function samples(): array
    {
        return [
            'action/alpha_post.json',
            'page/users.json',
        ];
    }
}

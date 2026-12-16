<?php

declare(strict_types=1);

namespace Hilos\Tests\CodeStyle\Fixtures\WireContractTree\framework\tests\Unit;

/**
 * Stands in for a framework PHP test; only the addresses it names matter.
 */
final class SettingsPageTest
{
    /**
     * @return list<string> Samples this test reads
     */
    public function samples(): array
    {
        return [
            'action/covered.json',
            'action/orphan.json',
            'action/unsampled.json',
            'action/php_only.json',
            'frame/pong.json',
            'frame/beat.json',
            'frame/frame_binary.json',
            'page/users.json',
            'page/alpha_board.json',
        ];
    }
}

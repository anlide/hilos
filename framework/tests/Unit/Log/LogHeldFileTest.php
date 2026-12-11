<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Log;

use Hilos\Log\LogHeldFile;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the rotated log file the log owner holds open until a viewer has read it (HIL-2565).
 *
 * The reads through the held handle are {@see LogLineReaderAppendedTest}'s; this locks the holder itself —
 * the handle it gives back up and closes once, and the final mark that decides what a trailing fragment is.
 */
final class LogHeldFileTest extends TestCase
{
    public function testCloseReleasesTheHandleOnceAndLeavesNoHandleBehind(): void
    {
        $openStreams = count(get_resources('stream'));
        $handle = fopen('php://memory', 'rb');
        $held = new LogHeldFile('worker-1.log', $handle);

        $this->assertSame($handle, $held->handle());
        $held->close();
        $held->close();

        $this->assertNull($held->handle());
        $this->assertSame($openStreams, count(get_resources('stream')));
        $this->assertSame('worker-1.log', $held->stream);
    }

    public function testAHeldFileIsFinalOnlyOnceMarkedSo(): void
    {
        $held = new LogHeldFile('worker-1.log', fopen('php://memory', 'rb'));

        $before = $held->isFinal();
        $held->markFinal();

        $this->assertFalse($before);
        $this->assertTrue($held->isFinal());
    }

    public function testAHeldFileGoingAwayClosesItsHandle(): void
    {
        $openStreams = count(get_resources('stream'));
        $held = new LogHeldFile('worker-1.log', fopen('php://memory', 'rb'));

        $this->assertSame($openStreams + 1, count(get_resources('stream')));
        unset($held);

        $this->assertSame($openStreams, count(get_resources('stream')));
    }
}

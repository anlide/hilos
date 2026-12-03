<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Runtime;

use Generator;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowKind;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWorkDriver;

/** Builds the row an RT stream takes and then cannot write: the one case its sending end drops an operation in. */
trait UnwritableRtRowFixture
{
    /**
     * A row no door admits - a text, then a NAN - built past the door, as only a broken writer
     * could hand one to a stream. The stream takes it and fails on the float when it cuts it: before
     * its first part with an empty text, past the parts the text fills otherwise.
     *
     * @param string $blob Text written before the float
     * @return RtRowValues Field map whose float the encoder cannot write
     */
    private function rowPastTheDoor(string $blob): RtRowValues
    {
        $arena = RtRowArena::process();

        return RtWorkDriver::runSynchronously((static function () use ($arena, $blob): Generator {
            $writer = new RtRowWriter($arena, RtRowRole::Resident);
            yield from $writer->write('blob', yield from RtRowWriter::encode($blob, $arena));
            yield from $writer->write('ratio', new RtRowValues($arena, $arena->allocate(RtRowKind::Scalar, NAN, PHP_INT_SIZE),
                RtRowRole::Transient));

            return yield from $writer->finish();
        })());
    }
}

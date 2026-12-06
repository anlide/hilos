<?php

declare(strict_types=1);

namespace Hilos\Core\Daemon;

use SplQueue;

/** @internal Active cuts of one revision and intervals owed by their last reader. */
final class RtMetadataReaders
{
    public int $count = 0;

    /** @var SplQueue<array{int, int, string, ?int}> First and past-last revision, row id and optional retired slot */
    public readonly SplQueue $retirements;

    public function __construct()
    {
        $this->retirements = new SplQueue();
    }

    /** Hands unfinished intervals to the process if their backing left first. */
    public function __destruct()
    {
        RtNativeRetirement::retireQueue($this->retirements);
    }
}

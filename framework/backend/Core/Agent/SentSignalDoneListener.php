<?php

declare(strict_types=1);

namespace Hilos\Core\Agent;

/** An agent that asks to hear when its confirmed signals finish successfully. */
interface SentSignalDoneListener
{
    /** @param SentSignalOutcome $outcome Successful delivery of one signal sent by this instance */
    public function onSentSignalDone(SentSignalOutcome $outcome): void;
}

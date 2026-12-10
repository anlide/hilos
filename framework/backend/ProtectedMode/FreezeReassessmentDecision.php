<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

/** Disposition of one reassessment still held before transport admission. */
enum FreezeReassessmentDecision
{
    case Wait;
    case Release;
    case Revoke;
}

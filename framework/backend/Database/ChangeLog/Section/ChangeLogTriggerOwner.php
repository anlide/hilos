<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Section;

/** Whether a trigger belongs to the journal or to the project. */
enum ChangeLogTriggerOwner: string
{
    case SERVICE = 'service';
    case CUSTOM = 'custom';
}

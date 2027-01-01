<?php

declare(strict_types=1);

namespace Hilos\I18n\Update;

use Hilos\Constants\ExitCode;

/** How a catalog update ended. */
enum CatalogUpdateOutcome: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Stopped = 'stopped';
    case Interrupted = 'interrupted';

    /** @return int Exit code for an external attempt with this outcome */
    public function exitCode(): int
    {
        return match ($this) {
            self::Succeeded => ExitCode::SUCCESS,
            self::Failed => ExitCode::ERROR,
            self::Stopped => ExitCode::SIGNAL_RECEIVED,
            self::Interrupted => ExitCode::TERMINATED,
        };
    }
}

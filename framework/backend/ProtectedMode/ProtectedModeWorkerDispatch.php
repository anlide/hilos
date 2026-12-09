<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeDisableSignalData;
use Hilos\ProtectedMode\DTO\ProtectedModeEnableSignalData;

/** Orders a protected-mode IPC publication behind the RT already in the master's signal queue. */
final class ProtectedModeWorkerDispatch extends SignalDTO
{
    /**
     * @param ProtectedModeEnableSignalData|ProtectedModeDisableSignalData|RtSyncUpdatedSignalData $fact Request or row being confirmed
     * @param Closure(): void $write Sends the outcome or the thaw in the recipient streams' turns
     * @throws InvalidArgumentException When the dispatch name is empty
     */
    public function __construct(
        ProtectedModeEnableSignalData|ProtectedModeDisableSignalData|RtSyncUpdatedSignalData $fact,
        private readonly Closure $write,
    ) {
        $type = match (true) {
            $fact instanceof ProtectedModeEnableSignalData => SignalTypeConstants::PROTECTED_MODE_ENABLE,
            $fact instanceof ProtectedModeDisableSignalData => SignalTypeConstants::PROTECTED_MODE_DISABLE,
            default => SignalTypeConstants::RT_SYNC_UPDATED,
        };
        parent::__construct(new SignalSource(SignalSource::DAEMON), new SignalType($type), new SignalName($type), $fact);
    }

    /** Stages the publication behind RT in the worker stream. */
    public function send(): void
    {
        ($this->write)();
    }
}

<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode;

use Closure;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\Runtime\ProtectedModeAdmission;

/** Delivers a protected-mode notice from its immutable local presentation. */
interface PreparedProtectedModeClientNotifier extends ProtectedModeClientNotifier
{
    /**
     * @param ProtectedModeStateSignalData|ProtectedModeBrowserState $state Original state or retained presentation
     * @param ?string $excludeAcceptKey Initiating connection to spare
     * @param ?string $excludeSessionTokenHash Initiating browser session to spare
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function notifyProtectedModeState(
        ProtectedModeStateSignalData|ProtectedModeBrowserState $state, ?string $excludeAcceptKey, ?string $excludeSessionTokenHash,
    ): void;

    /**
     * @param Closure(): bool $isCurrent Authority through the original tab visits
     * @return Closure(): void Queues the captured lift notification on the ordinary signal FIFO
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function prepareProtectedModeLift(Closure $isCurrent): Closure;

    /**
     * @param ProtectedModeStateSignalData|ProtectedModeBrowserState $state Original state or retained presentation
     * @param string $sessionTokenHash Original browser session
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function notifyProtectedModeSessionState(ProtectedModeStateSignalData|ProtectedModeBrowserState $state, string $sessionTokenHash): void;

    /**
     * @param ProtectedModeStateSignalData|ProtectedModeBrowserState $state Original state or retained presentation
     * @param string $sessionTokenHash Original browser session
     * @param Closure(): bool $isCurrent Authority of the retained notification
     * @param ?FreezeWindowSessionNotice $notice Progress of the original cohort
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function queueProtectedModeWindowSession(
        ProtectedModeStateSignalData|ProtectedModeBrowserState $state,
        string $sessionTokenHash,
        Closure $isCurrent,
        ?FreezeWindowSessionNotice $notice = null,
    ): void;

    /**
     * @param ProtectedModeStateSignalData|ProtectedModeBrowserState $state Original state or retained presentation
     * @param ?ProtectedModeAdmission $prepared Completed standalone admission rule
     * @throws InvalidArgumentException When the protected-mode signal cannot be named
     */
    public function notifyProtectedModeLockedOutState(
        ProtectedModeStateSignalData|ProtectedModeBrowserState $state, ?ProtectedModeAdmission $prepared = null,
    ): void;
}

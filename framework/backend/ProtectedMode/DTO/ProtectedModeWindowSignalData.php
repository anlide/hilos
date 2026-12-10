<?php

declare(strict_types=1);

namespace Hilos\ProtectedMode\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Utils\Helpers\TimeHelper;

/** A window contribution captured before the worker queues its signal. */
abstract class ProtectedModeWindowSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key for the generation observed by the sender. */
    public const string freezeId = 'freezeId';

    /** Maximum time from placing the request until its handler starts. */
    private const int DEADLINE_MS = 30 * TimeConstants::MS_PER_SECOND;

    /** UTC epoch millisecond deadline; carried on the IPC envelope rather than inside the payload. */
    public readonly int $deadlineAtMs;

    /**
     * @param string $initiatorAgentType Type of the agent contributing to the window
     * @param ?int $initiatorAgentIndex Agent index, or null for a singleton
     * @param ?string $freezeId Observed generation, if present
     * @param ?int $deadlineAtMs Earlier deadline of the caller, if supplied
     */
    public function __construct(
        public readonly string $initiatorAgentType,
        public readonly ?int $initiatorAgentIndex,
        public readonly ?string $freezeId = null,
        ?int $deadlineAtMs = null,
    ) {
        $limit = TimeHelper::nowMs() + self::DEADLINE_MS;
        $this->deadlineAtMs = min($deadlineAtMs ?? $limit, $limit);
    }
}

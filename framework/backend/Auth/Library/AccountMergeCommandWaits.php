<?php

declare(strict_types=1);

namespace Hilos\Auth\Library;

use Hilos\Constants\CommandChannelWindows;
use Hilos\Core\Daemon\CommandSignalCancellation;

/**
 * Process-local waits with the lifetime of the holder's parked merge commands.
 *
 * A wait lives exactly as long as the socket parked in this process. The merge it watches
 * is already in the database, so nothing here is shared runtime state: the death of this
 * process drops the wait and does not cancel the merge.
 */
final class AccountMergeCommandWaits
{
    /** @var array<string, array{correlationId: string, operationId: int, attemptId: ?string, deadline: float}> Parked command attempts */
    private array $waits = [];

    /**
     * @param string $correlationId Command waiting for the operation's end
     * @param int $operationId Merge the command watches
     * @param float $now Current time in seconds
     * @param ?string $attemptId Original socket parking identity, absent for direct calls
     */
    public function park(string $correlationId, int $operationId, float $now, ?string $attemptId = null): void
    {
        $this->waits[CommandSignalCancellation::key($correlationId, $attemptId)] = [
            'correlationId' => $correlationId,
            'operationId' => $operationId,
            'attemptId' => $attemptId,
            'deadline' => $now + CommandChannelWindows::AGENT_WAIT_SECONDS,
        ];
    }

    /**
     * @param int $operationId Merge to check
     * @return bool Whether any parked command watches this merge, without reading the database
     */
    public function isWaitingOn(int $operationId): bool
    {
        foreach ($this->waits as $wait) {
            if ($wait['operationId'] === $operationId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param int $operationId Merge whose watchers are answered now
     * @return list<array{string, ?string}> Correlation and attempt id of each command removed from the waits
     */
    public function settle(int $operationId): array
    {
        $settled = [];
        foreach ($this->waits as $key => $wait) {
            if ($wait['operationId'] === $operationId) {
                $settled[] = [$wait['correlationId'], $wait['attemptId']];
                unset($this->waits[$key]);
            }
        }

        return $settled;
    }

    /**
     * @param float $now Current time in seconds
     * @return list<array{string, int, ?string}> Correlation, operation and attempt id of each expired command removed from the waits
     */
    public function expired(float $now): array
    {
        $expired = [];
        foreach ($this->waits as $key => $wait) {
            if ($wait['deadline'] <= $now) {
                $expired[] = [$wait['correlationId'], $wait['operationId'], $wait['attemptId']];
                unset($this->waits[$key]);
            }
        }

        return $expired;
    }
}

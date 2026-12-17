<?php

declare(strict_types=1);

namespace Hilos\Core\Group\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Group\AbstractGroup;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;

/**
 * GroupJoinSignalData - the membership a worker admitted, on its way to the master.
 *
 * Queued by {@see AbstractGroup::onSubscribe()} once admission has passed, drained by the
 * worker into a {@see WorkerGroupJoinDTO}. It carries the FULL group name, which is the
 * whole reason the frame exists: the master forwarded a client frame naming something else
 * (or nothing at all, for a group the server addresses itself), and it may not read a
 * session to work out the difference.
 */
final class GroupJoinSignalData extends BaseDTO implements SignalDataInterface
{
    public const string group = 'group';
    public const string acceptKey = 'acceptKey';
    public const string params = 'params';
    public const string membershipGeneration = 'membershipGeneration';
    public const string requestId = 'requestId';
    public const string family = 'family';

    /**
     * Creates a group join announcement.
     *
     * @param string $group Full group name the connection was let into
     * @param string $acceptKey WebSocket accept key of the joined connection
     * @param array<string, string> $params Subscription params carried by the join frame
     * @param ?int $membershipGeneration Generation captured at admission, or null before queue admission
     * @param ?string $requestId Original IPC attempt, absent for a legacy mirror write
     * @param ?string $family Family replaced by an addressed join, if it has one
     * @param ?string $groupJoinAttemptId Browser entry prepared by the socket master, absent for a server join
     */
    public function __construct(
        public readonly string $group,
        public readonly string $acceptKey,
        public readonly array $params = [],
        public readonly ?int $membershipGeneration = null,
        public readonly ?string $requestId = null,
        public readonly ?string $family = null,
        public readonly ?string $groupJoinAttemptId = null,
    ) {
    }

    /**
     * Converts the announcement to its array payload.
     *
     * @return array<string, mixed> DTO payload with the generation fixed at queue admission
     */
    public function toArray(): array
    {
        $data = [
            self::group => $this->group,
            self::acceptKey => $this->acceptKey,
            self::params => $this->params,
            self::membershipGeneration => $this->membershipGeneration,
        ];
        if ($this->requestId !== null) {
            $data[self::requestId] = $this->requestId;
        }
        if ($this->family !== null) {
            $data[self::family] = $this->family;
        }
        if ($this->groupJoinAttemptId !== null) {
            $data[SignalDTO::GROUP_JOIN_ATTEMPT_ID] = $this->groupJoinAttemptId;
        }
        return $data;
    }

    /**
     * Restores the announcement from its array payload.
     *
     * @param array<string, mixed> $data Source data
     * @return static Restored DTO instance
     * @throws InvalidFormatException When the group name or the accept key is missing
     */
    public static function fromArray(array $data): static
    {
        $generation = self::requireInt($data, self::membershipGeneration);
        if ($generation < 0) {
            throw new InvalidFormatException('Group join generation must be non-negative');
        }
        $requestId = self::optionalString($data, self::requestId);
        $family = self::optionalString($data, self::family);
        $groupJoinAttemptId = self::optionalString($data, SignalDTO::GROUP_JOIN_ATTEMPT_ID);
        if ($requestId === '' || ($family !== null && ($requestId === null || $family === ''))
            || ($groupJoinAttemptId !== null && ($requestId === null || $groupJoinAttemptId === '' || $family !== null))) {
            throw new InvalidFormatException('Invalid addressed group join');
        }

        return new static(
            group: self::requireString($data, self::group),
            acceptKey: self::requireString($data, self::acceptKey),
            params: self::optionalArray($data, self::params) ?? [],
            membershipGeneration: $generation,
            requestId: $requestId,
            family: $family,
            groupJoinAttemptId: $groupJoinAttemptId,
        );
    }
}

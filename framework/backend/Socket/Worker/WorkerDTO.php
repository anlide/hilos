<?php

declare(strict_types=1);

namespace Hilos\Socket\Worker;

use Hilos\Socket\Worker\DTO\WorkerVisitSettledDTO;
use Hilos\Socket\Worker\DTO\VisitClaimOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerVisitClaimDTO;
use Hilos\BaseDTO;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Core\Exception\MalformedInput;
use Hilos\Core\Exception\NonArrayPayloadException;
use Hilos\HilosException;
use Hilos\Constants\WorkerConstants;
use Hilos\Socket\DeliveryClass;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Hilos\Socket\Transport\BrowserSignalJsonShape;
use Hilos\Socket\Worker\Exception\UnknownWorkerMessageTypeException;
use Hilos\Socket\Worker\DTO\AgentStartDTO;
use Hilos\Socket\Worker\DTO\AgentStopDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentMessageDTO;
use Hilos\Socket\Worker\DTO\DaemonAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\DaemonWorkerSignalDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeRequestOutcomeDTO;
use Hilos\Socket\Worker\DTO\ProtectedModeWindowOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentSignalOutcomeDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStartFailedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentStoppedDTO;
use Hilos\Socket\Worker\DTO\WorkerAgentRestartRequestDTO;
use Hilos\Socket\Worker\DTO\DbReHydrateCompleteDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydratedDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReHydrateMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbReReadMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbInterestReadyMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncClearedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncCreatedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncDeletedMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerDbSyncUpdatedMessageDTO;
use Hilos\Socket\Worker\DTO\GroupOperationResultDTO;
use Hilos\Socket\Worker\DTO\DaemonGroupAdmissionCanceledDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupJoinDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupLeaveAllDTO;
use Hilos\Socket\Worker\DTO\WorkerGroupOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessConnectionsMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerPageAccessReassessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeDisableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeEnableDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeCircleDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModePassDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeProgressDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeRefreezeDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerProtectedModeVerifyDTO;
use Hilos\Socket\Worker\DTO\WorkerLogWriteLevelDTO;
use Hilos\Socket\Worker\DTO\WorkerPingDTO;
use Hilos\Socket\Worker\DTO\WorkerPongDTO;
use Hilos\Socket\Worker\DTO\WorkerLongOperationDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisterDTO;
use Hilos\Socket\Worker\DTO\WorkerRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceRegisteredDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSnapshotRequestDTO;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSourceReleasedDTO;
use Hilos\Socket\Worker\DTO\WorkerSourceInterestDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadConsumedDTO;
use Hilos\Socket\Worker\DTO\WorkerUploadSettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerDeliverySettingsDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Utils\Logger;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbeDTO;
use Hilos\Socket\Worker\DTO\WorkerTestAccountOperationProbedDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronFireDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronFiredDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleDTO;
use Hilos\Socket\Worker\DTO\WorkerTestCronScheduleResultDTO;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgetDTO;
use Hilos\Socket\Worker\DTO\WorkerTestOrmForgottenDTO;

/**
 * WorkerDTO - Abstract base class for worker DTOs.
 *
 * Each message type declares its delivery class for the master-worker channel.
 * The channel carries worker liveness, handler reports and local signal refusals.
 */
abstract class WorkerDTO extends BaseDTO
{
    // Field name constants
    public const string TYPE = 'type';

    /**
     * Get message type.
     *
     * @return string Message type
     */
    abstract public function getType(): string;

    /**
     * @return DeliveryClass Delivery class of this message type on the master-worker channel
     */
    abstract public static function delivery(): DeliveryClass;

    /**
     * Restores a concrete worker frame, preserving any POST request's header object.
     *
     * @param string $json JSON frame
     * @return static Restored worker frame
     * @throws InvalidJsonException When the frame does not decode as JSON
     * @throws NonArrayPayloadException When the frame decodes into something other than an array
     * @throws InvalidFormatException When the decoded payload is missing a required field
     * @throws HilosException When the concrete DTO refuses to be restored
     */
    public static function fromJson(string $json): static
    {
        return static::fromArray(self::restoreHttpRequestHeaders(self::decodePayload($json), $json));
    }

    /**
     * Factory method to create WorkerDTO from JSON string.
     *
     * Parses JSON, determines message type, and creates appropriate DTO instance.
     * Restores nested filter shapes in typed page responses and route parameter maps
     * in addressed Service keys rows before hydrating the signal. Agent messages also
     * preserve the header object of a POST request.
     *
     * Every way a frame can fail here is a way the input could not be parsed, so each
     * refusal is one that carries {@see MalformedInput}: the reader of the log asks the
     * failure what it is and gets the same answer whether the string never decoded, held
     * the wrong shape, named no type or named one this node does not know. The generic
     * invalid-argument exception used to answer for all four and could not be marked —
     * the same class reports a caller passing nonsense in five other places, where the
     * fault is the code's and not the wire's.
     *
     * @param string $json JSON string
     * @return WorkerDTO Worker DTO instance
     * @throws InvalidJsonException When the frame does not decode as JSON
     * @throws NonArrayPayloadException When the frame decodes into something other than an array
     * @throws InvalidFormatException When the frame names no message type
     * @throws UnknownWorkerMessageTypeException When the frame names a type the registry does not know
     * @throws HilosException When an agent frame's inner signal payload refuses to be restored
     */
    public static function factoryWorkerDTO(string $json): WorkerDTO
    {
        Logger::debug('Parsing worker DTO [bytes=' . strlen($json) . ']');
        $data = self::decodePayload($json);

        $type = $data[self::TYPE] ?? null;
        if (!is_string($type) || $type === '') {
            throw new InvalidFormatException('Message type is missing');
        }

        if ($type === WorkerAgentMessageDTO::MESSAGE_TYPE) {
            $data = BrowserSignalJsonShape::restore($data, $json, WorkerAgentMessageDTO::SIGNAL, restorePageFilters: true);
        }
        $data = self::restoreHttpRequestHeaders($data, $json);

        return match ($type) {
            WorkerRegisterDTO::MESSAGE_TYPE => WorkerRegisterDTO::fromArray($data),
            WorkerLogWriteLevelDTO::MESSAGE_TYPE => WorkerLogWriteLevelDTO::fromArray($data),
            WorkerPingDTO::MESSAGE_TYPE => WorkerPingDTO::fromArray($data),
            WorkerPongDTO::MESSAGE_TYPE => WorkerPongDTO::fromArray($data),
            WorkerLongOperationDTO::MESSAGE_TYPE => WorkerLongOperationDTO::fromArray($data),
            WorkerProtectedModeSettingsDTO::MESSAGE_TYPE => WorkerProtectedModeSettingsDTO::fromArray($data),
            WorkerUploadSettingsDTO::MESSAGE_TYPE => WorkerUploadSettingsDTO::fromArray($data),
            WorkerDeliverySettingsDTO::MESSAGE_TYPE => WorkerDeliverySettingsDTO::fromArray($data),
            WorkerUploadConsumedDTO::MESSAGE_TYPE => WorkerUploadConsumedDTO::fromArray($data),
            WorkerAgentStartedDTO::MESSAGE_TYPE => WorkerAgentStartedDTO::fromArray($data),
            WorkerAgentStartFailedDTO::MESSAGE_TYPE => WorkerAgentStartFailedDTO::fromArray($data),
            WorkerAgentStoppedDTO::MESSAGE_TYPE => WorkerAgentStoppedDTO::fromArray($data),
            WorkerAgentMessageDTO::MESSAGE_TYPE => WorkerAgentMessageDTO::fromArray($data),
            WorkerAgentSignalOutcomeDTO::MESSAGE_TYPE => WorkerAgentSignalOutcomeDTO::fromArray($data),
            WorkerConstants::MESSAGE_DAEMON_AGENT_MESSAGE => DaemonAgentMessageDTO::fromArray($data),
            WorkerConstants::MESSAGE_DAEMON_AGENT_SIGNAL_OUTCOME => DaemonAgentSignalOutcomeDTO::fromArray($data),
            DaemonWorkerSignalDTO::MESSAGE_TYPE => DaemonWorkerSignalDTO::fromArray($data),
            WorkerRegisteredDTO::MESSAGE_TYPE => WorkerRegisteredDTO::fromArray($data),
            WorkerVisitClaimDTO::MESSAGE_TYPE => WorkerVisitClaimDTO::fromArray($data),
            VisitClaimOutcomeDTO::MESSAGE_TYPE => VisitClaimOutcomeDTO::fromArray($data),
            WorkerVisitSettledDTO::MESSAGE_TYPE => WorkerVisitSettledDTO::fromArray($data),
            AgentStartDTO::MESSAGE_TYPE => AgentStartDTO::fromArray($data),
            AgentStopDTO::MESSAGE_TYPE => AgentStopDTO::fromArray($data),
            ProtectedModeRequestOutcomeDTO::MESSAGE_TYPE => ProtectedModeRequestOutcomeDTO::fromArray($data),
            WorkerConstants::MESSAGE_PROTECTED_MODE_WINDOW_OUTCOME => ProtectedModeWindowOutcomeDTO::fromArray($data),
            WorkerDbSyncCreatedMessageDTO::MESSAGE_TYPE => WorkerDbSyncCreatedMessageDTO::fromArray($data),
            WorkerDbSyncUpdatedMessageDTO::MESSAGE_TYPE => WorkerDbSyncUpdatedMessageDTO::fromArray($data),
            WorkerDbSyncDeletedMessageDTO::MESSAGE_TYPE => WorkerDbSyncDeletedMessageDTO::fromArray($data),
            WorkerDbSyncClearedMessageDTO::MESSAGE_TYPE => WorkerDbSyncClearedMessageDTO::fromArray($data),
            WorkerDbReHydrateMessageDTO::MESSAGE_TYPE => WorkerDbReHydrateMessageDTO::fromArray($data),
            WorkerDbReReadMessageDTO::MESSAGE_TYPE => WorkerDbReReadMessageDTO::fromArray($data),
            WorkerPageAccessReassessMessageDTO::MESSAGE_TYPE => WorkerPageAccessReassessMessageDTO::fromArray($data),
            WorkerPageAccessReassessConnectionsMessageDTO::MESSAGE_TYPE
                => WorkerPageAccessReassessConnectionsMessageDTO::fromArray($data),
            WorkerTestOrmForgetDTO::MESSAGE_TYPE => WorkerTestOrmForgetDTO::fromArray($data),
            WorkerTestOrmForgottenDTO::MESSAGE_TYPE => WorkerTestOrmForgottenDTO::fromArray($data),
            WorkerTestCronFireDTO::MESSAGE_TYPE => WorkerTestCronFireDTO::fromArray($data),
            WorkerTestCronFiredDTO::MESSAGE_TYPE => WorkerTestCronFiredDTO::fromArray($data),
            WorkerTestAccountOperationProbeDTO::MESSAGE_TYPE => WorkerTestAccountOperationProbeDTO::fromArray($data),
            WorkerTestAccountOperationProbedDTO::MESSAGE_TYPE => WorkerTestAccountOperationProbedDTO::fromArray($data),
            WorkerTestCronScheduleDTO::MESSAGE_TYPE => WorkerTestCronScheduleDTO::fromArray($data),
            WorkerTestCronScheduleResultDTO::MESSAGE_TYPE => WorkerTestCronScheduleResultDTO::fromArray($data),
            WorkerDbReHydratedDTO::MESSAGE_TYPE => WorkerDbReHydratedDTO::fromArray($data),
            DbReHydrateCompleteDTO::MESSAGE_TYPE => DbReHydrateCompleteDTO::fromArray($data),
            WorkerRtSyncStreamDTO::MESSAGE_TYPE => WorkerRtSyncStreamDTO::fromArray($data),
            WorkerRtSourceRegisteredDTO::MESSAGE_TYPE => WorkerRtSourceRegisteredDTO::fromArray($data),
            WorkerRtSourceReleasedDTO::MESSAGE_TYPE => WorkerRtSourceReleasedDTO::fromArray($data),
            WorkerSourceInterestDTO::MESSAGE_TYPE => WorkerSourceInterestDTO::fromArray($data),
            WorkerGroupJoinDTO::MESSAGE_TYPE => WorkerGroupJoinDTO::fromArray($data),
            WorkerGroupLeaveAllDTO::MESSAGE_TYPE => WorkerGroupLeaveAllDTO::fromArray($data),
            WorkerGroupOperationDTO::MESSAGE_TYPE => WorkerGroupOperationDTO::fromArray($data),
            GroupOperationResultDTO::MESSAGE_TYPE => GroupOperationResultDTO::fromArray($data),
            DaemonGroupAdmissionCanceledDTO::MESSAGE_TYPE => DaemonGroupAdmissionCanceledDTO::fromArray($data),
            WorkerRtSnapshotRequestDTO::MESSAGE_TYPE => WorkerRtSnapshotRequestDTO::fromArray($data),
            WorkerDbInterestReadyMessageDTO::MESSAGE_TYPE => WorkerDbInterestReadyMessageDTO::fromArray($data),
            WorkerRtStalenessMessageDTO::MESSAGE_TYPE => WorkerRtStalenessMessageDTO::fromArray($data),
            WorkerAgentRestartRequestDTO::MESSAGE_TYPE => WorkerAgentRestartRequestDTO::fromArray($data),
            WorkerProtectedModeEnableDTO::MESSAGE_TYPE => WorkerProtectedModeEnableDTO::fromArray($data),
            WorkerProtectedModeDisableDTO::MESSAGE_TYPE => WorkerProtectedModeDisableDTO::fromArray($data),
            WorkerProtectedModeVerifyDTO::MESSAGE_TYPE => WorkerProtectedModeVerifyDTO::fromArray($data),
            WorkerProtectedModeProgressDTO::MESSAGE_TYPE => WorkerProtectedModeProgressDTO::fromArray($data),
            WorkerProtectedModePassDTO::MESSAGE_TYPE => WorkerProtectedModePassDTO::fromArray($data),
            WorkerProtectedModeCircleDTO::MESSAGE_TYPE => WorkerProtectedModeCircleDTO::fromArray($data),
            WorkerProtectedModeRefreezeDTO::MESSAGE_TYPE => WorkerProtectedModeRefreezeDTO::fromArray($data),
            default => throw new UnknownWorkerMessageTypeException($type),
        };
    }

    /**
     * @param array<string, mixed> $data Associatively decoded worker frame
     * @param string $json Original, already validated JSON frame
     * @return array<string, mixed> Frame with any POST header object restored
     */
    private static function restoreHttpRequestHeaders(array $data, string $json): array
    {
        return match ($data[self::TYPE] ?? null) {
            WorkerAgentMessageDTO::MESSAGE_TYPE => HttpRequestDTO::restoreSignalJsonHeaders($data, $json, WorkerAgentMessageDTO::SIGNAL),
            WorkerConstants::MESSAGE_DAEMON_AGENT_MESSAGE => HttpRequestDTO::restoreSignalJsonHeaders($data, $json, DaemonAgentMessageDTO::SIGNAL),
            default => $data,
        };
    }
}

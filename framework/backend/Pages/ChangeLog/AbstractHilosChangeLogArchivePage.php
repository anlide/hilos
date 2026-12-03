<?php

declare(strict_types=1);

namespace Hilos\Pages\ChangeLog;

use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\Exception\AgentUnknownActionException;
use Hilos\Core\Agent\Exception\AgentUnknownSignalException;
use Hilos\Core\Agent\Exception\InvalidAgentSignalPayloadException;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\HandoverGatekeeperTrait;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\Exception\InvalidActionPayloadException;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchReturn;
use Hilos\Database\ChangeLog\Archive\ChangeLogMonth;
use Hilos\Database\ChangeLog\Archive\DTO\ChangeLogArchiverReturnMonthSignalData;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchReturnActionDTO;

/**
 * Change Log Archive tab served by the hilos_change_log agent;
 * its window is the hilosChangeLogBatches table.
 */
abstract class AbstractHilosChangeLogArchivePage extends AbstractHilosPage
{
    use HandoverGatekeeperTrait;

    public const string PAGE = HilosPageConstants::HILOS_CHANGE_LOG_ARCHIVE;

    public const PageReach REACH = PageReach::ROUTE;

    public const array ACTIONS = [
        HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN => HilosChangeLogBatchReturnActionDTO::class,
    ];

    public const array SIGNALS = [
        SignalTypeConstants::AGENT_SIGNAL => [
            HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE => HandoverAnswerSignalData::class,
        ],
    ];

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_CHANGE_LOG_ARCHIVE,
    ];

    /**
     * @param string $acceptKey Initiating administrator's connection
     * @param string $action Routed browser action
     * @param ActionPayloadDTO $dto Parsed action payload
     * @return ?ActionReplyDTO Always null: the archive owner decides whether to accept the request
     * @throws AgentUnknownActionException When this page does not declare the action
     * @throws InvalidActionPayloadException When the DTO does not match the action
     * @throws ValidationException When the request cannot be accepted
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws InvalidArgumentException When the request cannot be sent to the owner
     * @throws HilosException When the required batch facts cannot be read
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        switch ($action) {
            case HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN:
                if (!$dto instanceof HilosChangeLogBatchReturnActionDTO) {
                    throw new InvalidActionPayloadException($action, HilosChangeLogBatchReturnActionDTO::class, $dto);
                }

                $this->requestReturn($acceptKey, $dto->month);

                return null;

            default:
                throw new AgentUnknownActionException("Unknown action: {$action}");
        }
    }

    /**
     * Relays the archive owner's decision to the connection that requested the return.
     *
     * @param AgentSignalData $data Wrapped owner's answer
     * @param string $sender Full signal sender, unused
     * @param string $name Routed agent-signal name
     * @throws AgentUnknownSignalException When this page does not declare the signal
     * @throws InvalidAgentSignalPayloadException When the payload does not match the signal
     * @throws InvalidArgumentException When the action answer cannot be named
     */
    public function onSignalAgent(AgentSignalData $data, string $sender, string $name): void
    {
        switch ($name) {
            case HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE:
                $answer = $data->data;
                if (!$answer instanceof HandoverAnswerSignalData) {
                    throw new InvalidAgentSignalPayloadException($name, HandoverAnswerSignalData::class, $answer);
                }

                $this->answerHandover($answer);

                return;

            default:
                throw new AgentUnknownSignalException($name);
        }
    }

    /**
     * Checks the persisted batch facts before asking the writer to accept the return.
     *
     * @param string $acceptKey Initiating administrator's connection
     * @param string $month UTC receipt month in YYYY-MM form
     * @throws ValidationException When the request cannot be accepted
     * @throws InvalidFormatException When the month key cannot be parsed
     * @throws InvalidArgumentException When the request cannot be sent to the owner
     * @throws HilosException When the required batch facts cannot be read
     */
    private function requestReturn(string $acceptKey, string $month): void
    {
        $batches = Hilos::$db->changeLogBatches;
        $refusal = ChangeLogBatchReturn::requestRefusal(
            $month,
            $batches->readForTransfer($month),
            $batches->interruptedMonths(),
            $batches->interruptedReturnMonths(),
        );
        if ($refusal !== null) {
            throw new ValidationException($refusal);
        }

        $this->forward(
            HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH,
            new ChangeLogArchiverReturnMonthSignalData(
                month: ChangeLogMonth::fromString($month),
                replySignal: HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE,
                acceptKey: $acceptKey,
                requestId: $this->currentActionRequestId(),
                action: HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN,
                successMessage: "Month {$month} is returning to the database",
            ),
        );
    }
}

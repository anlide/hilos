<?php

declare(strict_types=1);

namespace Hilos\Log\DTO;

use Hilos\BaseDTO;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Agent\Config\AgentSignalConfigKey;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;
use Hilos\Log\LogStoreAgent;
use Hilos\Pages\Logs\AbstractHilosLogsViewPage;
use Hilos\Pages\Logs\DTO\LogsReadLinesActionDTO;

/**
 * Viewer page → {@see LogStoreAgent} payload for the logs_agent_read_lines signal.
 *
 * The read request as it travels to the node that owns the file: the nine fields the browser
 * asked with, plus the three that let the answer find its way back. The page does not answer
 * this action itself ({@see AbstractHilosLogsViewPage::onAction()} defers it), so the owner is
 * the last step and needs the accept key, the action name and the request id the browser minted.
 *
 * {@see $nodeId} is also the address: the owner declares it under
 * {@see AgentSignalConfigKey::NODE_FIELD}, and the router turns a foreign id into a delivery over
 * the peer channel. An empty id is this node, which is what a single-node install always sends.
 */
final class LogsReadLinesSignalData extends BaseDTO implements SignalDataInterface
{
    /** Payload key: accept key of the connection waiting for the page of lines. */
    public const string acceptKey = 'acceptKey';

    /** Payload key: name of the action the reply acknowledges. */
    public const string action = 'action';

    /** Payload key: request id the browser minted, quoted back on the ack, absent when untracked. */
    public const string requestId = 'requestId';

    /** Payload key: whether the owner's reply must hide line text. */
    public const string hideText = 'hideText';

    /**
     * @param string $nodeId Id of the node owning the file, empty for this node
     * @param string $source Which half of the store to read
     * @param ?int $batchTimestamp Internal epoch seconds of the rotated batch, or null for the live source
     * @param string $stream File name of the stream inside the source
     * @param ?string $level Level filter, or null for any level
     * @param ?string $substring Substring filter, or null for no substring filter
     * @param ?int $cursor Byte offset to continue from, or null for the first page
     * @param ?int $anchorAtMs Unix milliseconds of the entry to open the file on, or null for a read from the tail
     * @param string $acceptKey Accept key of the connection waiting for the answer
     * @param string $action Action name the reply acknowledges
     * @param ?string $requestId Request id the browser minted, or null when the read was not tracked
     * @param bool $hideText Whether the owner must hide line text
     * @param ?string $fileId Label of the live file the cursor was measured in, or null without a cursor or for a batch
     */
    public function __construct(
        public readonly string $nodeId,
        public readonly string $source,
        public readonly ?int $batchTimestamp,
        public readonly string $stream,
        public readonly ?string $level,
        public readonly ?string $substring,
        public readonly ?int $cursor,
        public readonly ?int $anchorAtMs,
        public readonly string $acceptKey,
        public readonly string $action,
        public readonly ?string $requestId,
        public readonly bool $hideText,
        public readonly ?string $fileId = null,
    ) {
    }

    /**
     * Builds the frame from the validated action payload and the dispatch that carried it.
     *
     * @param LogsReadLinesActionDTO $dto Validated read request
     * @param string $acceptKey Accept key of the connection waiting for the answer
     * @param string $action Action name the reply acknowledges
     * @param ?string $requestId Request id the browser minted, or null when the read was not tracked
     * @param bool $hideText Whether the owner must hide line text
     * @return self Frame addressed to the node named in the request
     */
    public static function fromAction(
        LogsReadLinesActionDTO $dto,
        string $acceptKey,
        string $action,
        ?string $requestId,
        bool $hideText,
    ): self {
        return new self(
            nodeId: $dto->nodeId,
            source: $dto->source,
            batchTimestamp: $dto->batchTimestamp,
            stream: $dto->stream,
            level: $dto->level,
            substring: $hideText ? null : $dto->substring,
            cursor: $dto->cursor,
            anchorAtMs: $dto->anchorAtMs,
            acceptKey: $acceptKey,
            action: $action,
            requestId: $requestId,
            hideText: $hideText,
            fileId: $dto->fileId,
        );
    }

    /**
     * @return array<string, mixed> Transport data with batchTimestamp in UTC epoch milliseconds
     */
    public function toArray(): array
    {
        return [
            LogsReadLinesActionDTO::nodeId => $this->nodeId,
            LogsReadLinesActionDTO::source => $this->source,
            LogsReadLinesActionDTO::batchTimestamp => $this->batchTimestamp === null
                ? null
                : $this->batchTimestamp * TimeConstants::MS_PER_SECOND,
            LogsReadLinesActionDTO::stream => $this->stream,
            LogsReadLinesActionDTO::level => $this->level,
            LogsReadLinesActionDTO::substring => $this->substring,
            LogsReadLinesActionDTO::cursor => $this->cursor,
            LogsReadLinesActionDTO::anchorAtMs => $this->anchorAtMs,
            self::acceptKey => $this->acceptKey,
            self::action => $this->action,
            self::requestId => $this->requestId,
            self::hideText => $this->hideText,
            LogsReadLinesActionDTO::fileId => $this->fileId,
        ];
    }

    /**
     * @param array<string, mixed> $data Source data
     * @return static DTO instance
     * @throws InvalidFormatException When a field the owner cannot read without is absent or
     *     holds a value of the wrong type
     */
    public static function fromArray(array $data): static
    {
        $batchTimestamp = self::optionalInt($data, LogsReadLinesActionDTO::batchTimestamp);
        if ($batchTimestamp !== null && $batchTimestamp % TimeConstants::MS_PER_SECOND !== 0) {
            throw new InvalidFormatException('Batch timestamp must name a whole second in epoch milliseconds');
        }

        return new static(
            nodeId: self::requireString($data, LogsReadLinesActionDTO::nodeId),
            source: self::requireString($data, LogsReadLinesActionDTO::source),
            batchTimestamp: $batchTimestamp === null ? null : intdiv($batchTimestamp, TimeConstants::MS_PER_SECOND),
            stream: self::requireString($data, LogsReadLinesActionDTO::stream),
            level: self::optionalString($data, LogsReadLinesActionDTO::level),
            substring: self::optionalString($data, LogsReadLinesActionDTO::substring),
            cursor: self::optionalInt($data, LogsReadLinesActionDTO::cursor),
            anchorAtMs: self::optionalInt($data, LogsReadLinesActionDTO::anchorAtMs),
            acceptKey: self::requireString($data, self::acceptKey),
            action: self::requireString($data, self::action),
            requestId: self::optionalString($data, self::requestId),
            hideText: self::requireBool($data, self::hideText),
            fileId: self::optionalString($data, LogsReadLinesActionDTO::fileId),
        );
    }
}

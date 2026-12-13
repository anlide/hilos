<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;

/** Remove the captured contact block and its contacts only while title and contact count still match. */
final class ContactsBlockDeleteSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string id = 'id';
    public const string expectedTitle = 'expectedTitle';
    public const string expectedContactCount = 'expectedContactCount';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /** Longest client correlation, in characters. */
    public const int MAX_REQUEST_ID_LENGTH = 128;

    /**
     * @param int $id Captured contact block primary ID
     * @param string $expectedTitle Exact confirmed block title
     * @param int $expectedContactCount Confirmed count of all contacts in the block
     * @param string $replySignal Gatekeeper reply signal
     * @param string $acceptKey Initiating connection
     * @param ?string $requestId Client correlation, null when untracked
     * @param string $action Initiating action name
     * @param ?string $successMessage Gatekeeper success sentence, or null
     * @throws InvalidFormatException When the target snapshot or handover fields are invalid
     */
    public function __construct(
        public readonly int $id,
        public readonly string $expectedTitle,
        public readonly int $expectedContactCount,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
        if ($id <= 0) {
            throw new InvalidFormatException('Invalid contact block id: ' . $id);
        }
        if (!mb_check_encoding($expectedTitle, 'UTF-8') || trim($expectedTitle) === '') {
            throw new InvalidFormatException('Expected contact block title must be a non-empty UTF-8 string.');
        }
        if ($expectedContactCount < 0) {
            throw new InvalidFormatException('Expected contact count must be non-negative: ' . $expectedContactCount);
        }
        if (trim($replySignal) === '' || trim($acceptKey) === '' || trim($action) === '') {
            throw new InvalidFormatException('Provide the handover reply, connection and action.');
        }
        if (
            $requestId !== null
            && (!mb_check_encoding($requestId, 'UTF-8') || mb_strlen($requestId, 'UTF-8') > self::MAX_REQUEST_ID_LENGTH)
        ) {
            throw new InvalidFormatException('The contacts request id must contain at most 128 characters.');
        }
    }

    /** @return array<string, mixed> Complete transport payload, including explicit nulls */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::expectedTitle => $this->expectedTitle,
            self::expectedContactCount => $this->expectedContactCount,
            self::replySignal => $this->replySignal,
            self::acceptKey => $this->acceptKey,
            self::requestId => $this->requestId,
            self::action => $this->action,
            self::successMessage => $this->successMessage,
        ];
    }

    /**
     * @param array<string, mixed> $data Complete transport payload
     * @return static Validated internal ask
     * @throws InvalidFormatException When a required key is missing, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        return new static(
            id: self::requireInt($data, self::id),
            expectedTitle: self::requireString($data, self::expectedTitle),
            expectedContactCount: self::requireInt($data, self::expectedContactCount),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::requireNullableString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::requireNullableString($data, self::successMessage),
        );
    }
}

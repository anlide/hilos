<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;

/** Contacts gatekeeper → contacts library: step one contact by one place up or down within its block. */
final class ContactsContactMoveSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string id = 'id';
    public const string direction = 'direction';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /** Longest client correlation, in characters. */
    public const int MAX_REQUEST_ID_LENGTH = 128;

    /**
     * @param int $id Target contact primary id (>= 1)
     * @param ContactsMoveDirection $direction Way of the step
     * @param string $replySignal Gatekeeper reply signal
     * @param string $acceptKey Initiating connection
     * @param ?string $requestId Client correlation, null when untracked
     * @param string $action Initiating action name
     * @param ?string $successMessage Gatekeeper success sentence, or null
     * @throws InvalidFormatException When the contact id or handover fields are invalid
     */
    public function __construct(
        public readonly int $id,
        public readonly ContactsMoveDirection $direction,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
        if ($id < 1) {
            throw new InvalidFormatException('Contact id must be a positive integer.');
        }
        if (trim($replySignal) === '' || trim($acceptKey) === '' || trim($action) === '') {
            throw new InvalidFormatException('Provide the handover reply, connection and action.');
        }
        if (
            $requestId !== null
            && (!mb_check_encoding($requestId, 'UTF-8')
                || mb_strlen($requestId, 'UTF-8') > self::MAX_REQUEST_ID_LENGTH)
        ) {
            throw new InvalidFormatException('The contacts request id must contain at most 128 characters.');
        }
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
            direction: ContactsMoveDirection::fromWire(self::requireString($data, self::direction)),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::requireNullableString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::requireNullableString($data, self::successMessage),
        );
    }

    /** @return array<string, mixed> Complete transport payload, including explicit nulls */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::direction => $this->direction->value,
            self::replySignal => $this->replySignal,
            self::acceptKey => $this->acceptKey,
            self::requestId => $this->requestId,
            self::action => $this->action,
            self::successMessage => $this->successMessage,
        ];
    }
}

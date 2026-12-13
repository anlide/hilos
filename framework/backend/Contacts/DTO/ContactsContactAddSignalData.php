<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;

/** Add a contact to an existing contact block through the single contacts writer. */
final class ContactsContactAddSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string blockId = 'blockId';
    public const string type = 'type';
    public const string label = 'label';
    public const string value = 'value';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /** Longest client correlation, in characters. */
    public const int MAX_REQUEST_ID_LENGTH = 128;

    /**
     * @param int $blockId Owning contact block primary id
     * @param string $type Contact type key validated by the ORM
     * @param ?string $label Optional single-line label validated by the ORM
     * @param string $value Raw contact value validated by the ORM
     * @param string $replySignal Gatekeeper reply signal
     * @param string $acceptKey Initiating connection
     * @param ?string $requestId Client correlation, null when untracked
     * @param string $action Initiating action name
     * @param ?string $successMessage Gatekeeper success sentence, or null
     * @throws InvalidFormatException When the handover fields are invalid
     */
    public function __construct(
        public readonly int $blockId,
        public readonly string $type,
        public readonly ?string $label,
        public readonly string $value,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
        if (trim($replySignal) === '' || trim($acceptKey) === '' || trim($action) === '') {
            throw new InvalidFormatException('Provide the handover reply, connection and action.');
        }
        if ($requestId !== null && (!mb_check_encoding($requestId, 'UTF-8') ||
            mb_strlen($requestId, 'UTF-8') > self::MAX_REQUEST_ID_LENGTH)) {
            throw new InvalidFormatException('The contact request id must contain at most 128 characters.');
        }
    }

    /** @return array<string, mixed> Complete transport payload, including explicit nulls */
    public function toArray(): array
    {
        return [
            self::blockId => $this->blockId,
            self::type => $this->type,
            self::label => $this->label,
            self::value => $this->value,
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
            blockId: self::requireInt($data, self::blockId),
            type: self::requireString($data, self::type),
            label: self::requireNullableString($data, self::label),
            value: self::requireString($data, self::value),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::requireNullableString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::requireNullableString($data, self::successMessage),
        );
    }
}

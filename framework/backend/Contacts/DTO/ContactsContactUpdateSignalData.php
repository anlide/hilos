<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;

/** Update one contact only while its stored editable fields still match. */
final class ContactsContactUpdateSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string id = 'id';
    public const string blockId = 'blockId';
    public const string type = 'type';
    public const string value = 'value';
    public const string label = 'label';
    public const string expectedBlockId = 'expectedBlockId';
    public const string expectedType = 'expectedType';
    public const string expectedValue = 'expectedValue';
    public const string expectedLabel = 'expectedLabel';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /** Longest client correlation, in characters. */
    public const int MAX_REQUEST_ID_LENGTH = 128;

    /**
     * @param int $id Contact primary ID
     * @param int $blockId Target contact block primary ID
     * @param string $type Raw replacement contact type
     * @param string $value Raw replacement value
     * @param ?string $label Raw replacement label, or null to clear it
     * @param int $expectedBlockId Block the editor last saw
     * @param string $expectedType Type the editor last saw, compared as stored
     * @param string $expectedValue Value the editor last saw, compared as stored
     * @param ?string $expectedLabel Label the editor last saw, or null when none was stored
     * @param string $replySignal Gatekeeper reply signal
     * @param string $acceptKey Initiating connection
     * @param ?string $requestId Client correlation, null when untracked
     * @param string $action Initiating action name
     * @param ?string $successMessage Gatekeeper success sentence, or null
     * @throws InvalidFormatException When the target or handover fields are invalid
     */
    public function __construct(
        public readonly int $id,
        public readonly int $blockId,
        public readonly string $type,
        public readonly string $value,
        public readonly ?string $label,
        public readonly int $expectedBlockId,
        public readonly string $expectedType,
        public readonly string $expectedValue,
        public readonly ?string $expectedLabel,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
        if ($id <= 0) {
            throw new InvalidFormatException('Invalid contact id: ' . $id);
        }
        if ($blockId <= 0) {
            throw new InvalidFormatException('Invalid contact block id: ' . $blockId);
        }
        if ($expectedBlockId <= 0) {
            throw new InvalidFormatException('Invalid expected contact block id: ' . $expectedBlockId);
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
            self::blockId => $this->blockId,
            self::type => $this->type,
            self::value => $this->value,
            self::label => $this->label,
            self::expectedBlockId => $this->expectedBlockId,
            self::expectedType => $this->expectedType,
            self::expectedValue => $this->expectedValue,
            self::expectedLabel => $this->expectedLabel,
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
            blockId: self::requireInt($data, self::blockId),
            type: self::requireString($data, self::type),
            value: self::requireString($data, self::value),
            label: self::requireNullableString($data, self::label),
            expectedBlockId: self::requireInt($data, self::expectedBlockId),
            expectedType: self::requireString($data, self::expectedType),
            expectedValue: self::requireString($data, self::expectedValue),
            expectedLabel: self::requireNullableString($data, self::expectedLabel),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::requireNullableString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::requireNullableString($data, self::successMessage),
        );
    }
}

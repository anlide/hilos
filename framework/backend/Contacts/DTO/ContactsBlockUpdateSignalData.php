<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Exception\InvalidFormatException;

/** Update one contact block only while its stored title and description still match. */
final class ContactsBlockUpdateSignalData extends BaseDTO implements HandoverAskInterface
{
    public const string id = 'id';
    public const string title = 'title';
    public const string description = 'description';
    public const string expectedTitle = 'expectedTitle';
    public const string expectedDescription = 'expectedDescription';
    public const string replySignal = 'replySignal';
    public const string acceptKey = 'acceptKey';
    public const string requestId = 'requestId';
    public const string action = 'action';
    public const string successMessage = 'successMessage';

    /** Longest client correlation, in characters. */
    public const int MAX_REQUEST_ID_LENGTH = 128;

    /**
     * @param int $id Contact block primary ID
     * @param string $title Raw replacement heading
     * @param ?string $description Raw replacement description, or null to clear it
     * @param string $expectedTitle Title the editor last saw, compared as stored
     * @param ?string $expectedDescription Description the editor last saw, or null when none was stored
     * @param string $replySignal Gatekeeper reply signal
     * @param string $acceptKey Initiating connection
     * @param ?string $requestId Client correlation, null when untracked
     * @param string $action Initiating action name
     * @param ?string $successMessage Gatekeeper success sentence, or null
     * @throws InvalidFormatException When the target or handover fields are invalid
     */
    public function __construct(
        public readonly int $id,
        public readonly string $title,
        public readonly ?string $description,
        public readonly string $expectedTitle,
        public readonly ?string $expectedDescription,
        public readonly string $replySignal,
        public readonly string $acceptKey,
        public readonly ?string $requestId,
        public readonly string $action,
        public readonly ?string $successMessage,
    ) {
        if ($id <= 0) {
            throw new InvalidFormatException('Invalid contact block id: ' . $id);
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
            self::title => $this->title,
            self::description => $this->description,
            self::expectedTitle => $this->expectedTitle,
            self::expectedDescription => $this->expectedDescription,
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
            title: self::requireString($data, self::title),
            description: self::requireNullableString($data, self::description),
            expectedTitle: self::requireString($data, self::expectedTitle),
            expectedDescription: self::requireNullableString($data, self::expectedDescription),
            replySignal: self::requireString($data, self::replySignal),
            acceptKey: self::requireString($data, self::acceptKey),
            requestId: self::requireNullableString($data, self::requestId),
            action: self::requireString($data, self::action),
            successMessage: self::requireNullableString($data, self::successMessage),
        );
    }
}

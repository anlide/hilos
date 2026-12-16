<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Contacts\ContactsMoveDirection;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** One-place step of a contact up or down within its block from the ADMIN Contacts page. */
final class HilosContactsContactMoveActionDTO extends ActionPayloadDTO
{
    public const string id = 'id';
    public const string direction = 'direction';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $id Target contact primary id (>= 1)
     * @param ContactsMoveDirection $direction Way of the step
     * @throws InvalidFormatException When the contact id is not a positive integer
     */
    public function __construct(
        public readonly int $id,
        public readonly ContactsMoveDirection $direction,
    ) {
        if ($id < 1) {
            throw new InvalidFormatException('Contact id must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed contact step
     * @throws InvalidFormatException When a required field or wrapper is absent, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(
            id: self::requireInt($inner, self::id),
            direction: ContactsMoveDirection::fromWire(self::requireString($inner, self::direction)),
        );
    }

    /** @return string Browser contact move action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_CONTACT_MOVE;
    }

    /** @return array{id: int, direction: string} Step payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::direction => $this->direction->value,
        ];
    }
}

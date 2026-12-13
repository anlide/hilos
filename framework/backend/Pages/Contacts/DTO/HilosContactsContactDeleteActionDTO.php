<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Removal of one contact by primary id from the ADMIN Contacts page. */
final class HilosContactsContactDeleteActionDTO extends ActionPayloadDTO
{
    public const string id = 'id';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $id Target contact primary id (>= 1)
     * @throws InvalidFormatException When the contact id is not a positive integer
     */
    public function __construct(public readonly int $id)
    {
        if ($id < 1) {
            throw new InvalidFormatException('Contact id must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed contact delete target
     * @throws InvalidFormatException When a required field or wrapper is absent, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(self::requireInt($inner, self::id));
    }

    /** @return string Browser delete action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_CONTACT_DELETE;
    }

    /** @return array{id: int} Delete payload without envelope metadata */
    public function toArray(): array
    {
        return [self::id => $this->id];
    }
}

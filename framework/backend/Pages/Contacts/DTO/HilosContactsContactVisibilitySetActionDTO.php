<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts\DTO;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\DTO\ActionPayloadDTO;

/** Public visibility of one contact identified by primary id on the ADMIN Contacts page. */
final class HilosContactsContactVisibilitySetActionDTO extends ActionPayloadDTO
{
    public const string id = 'id';
    public const string visible = 'visible';

    public const array SECRET_FIELDS = [];

    /**
     * @param int $id Target contact primary id (>= 1)
     * @param bool $visible Requested public visibility
     * @throws InvalidFormatException When the contact id is not a positive integer
     */
    public function __construct(public readonly int $id, public readonly bool $visible)
    {
        if ($id < 1) {
            throw new InvalidFormatException('Contact id must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $data Raw action payload, optionally wrapped
     * @return static Typed visibility request
     * @throws InvalidFormatException When a required field or wrapper is absent, mistyped or invalid
     */
    public static function fromArray(array $data): static
    {
        $inner = array_key_exists(SignalPayloadConstants::FIELD_DATA, $data)
            ? self::requireArray($data, SignalPayloadConstants::FIELD_DATA)
            : $data;

        return new static(
            id: self::requireInt($inner, self::id),
            visible: self::requireBool($inner, self::visible),
        );
    }

    /** @return string Browser visibility action name */
    public function getAction(): string
    {
        return HilosSignalConstants::HILOS_CONTACTS_CONTACT_VISIBILITY_SET;
    }

    /** @return array{id: int, visible: bool} Visibility payload without envelope metadata */
    public function toArray(): array
    {
        return [
            self::id => $this->id,
            self::visible => $this->visible,
        ];
    }
}

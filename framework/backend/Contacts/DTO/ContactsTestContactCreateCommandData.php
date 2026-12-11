<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Typed command-channel request to create a contact fixture inside an existing block. */
final class ContactsTestContactCreateCommandData extends BaseDTO implements SignalDataInterface
{
    /**
     * @param int $blockId Owning contact block primary id (>= 1)
     * @param string $type Contact type key
     * @param string $value Submitted contact value
     * @param ?string $label Optional contact label
     * @param bool $visible Whether the contact is visible on the public page
     * @param ?int $position Optional explicit display position (>= 1)
     * @throws InvalidFormatException When blockId or explicit position is less than 1
     */
    public function __construct(
        public readonly int $blockId,
        public readonly string $type,
        public readonly string $value,
        public readonly ?string $label = null,
        public readonly bool $visible = true,
        public readonly ?int $position = null,
    ) {
        if ($blockId < 1) {
            throw new InvalidFormatException('Contact block id must be a positive integer.');
        }
        if ($position !== null && $position < 1) {
            throw new InvalidFormatException('Contact position must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Typed contact-creation request
     * @throws InvalidFormatException When a required field is absent or any field has an invalid type or value
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireInt($data, ContactsTestCommandConstants::FIELD_BLOCK_ID),
            self::requireString($data, ContactsTestCommandConstants::FIELD_TYPE),
            self::requireString($data, ContactsTestCommandConstants::FIELD_VALUE),
            self::optionalString($data, ContactsTestCommandConstants::FIELD_LABEL),
            self::requireBool($data, ContactsTestCommandConstants::FIELD_VISIBLE),
            self::optionalInt($data, ContactsTestCommandConstants::FIELD_POSITION),
        );
    }

    /** @return array<string, mixed> Command payload */
    public function toArray(): array
    {
        return [
            ContactsTestCommandConstants::FIELD_BLOCK_ID => $this->blockId,
            ContactsTestCommandConstants::FIELD_TYPE => $this->type,
            ContactsTestCommandConstants::FIELD_VALUE => $this->value,
            ContactsTestCommandConstants::FIELD_LABEL => $this->label,
            ContactsTestCommandConstants::FIELD_VISIBLE => $this->visible,
            ContactsTestCommandConstants::FIELD_POSITION => $this->position,
        ];
    }
}

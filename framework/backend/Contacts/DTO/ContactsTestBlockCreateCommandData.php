<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Typed command-channel request to create a contact block fixture. */
final class ContactsTestBlockCreateCommandData extends BaseDTO implements SignalDataInterface
{
    /**
     * @param string $title Submitted block title
     * @param ?string $description Optional block description
     * @param ?int $position Optional explicit display position (>= 1)
     * @throws InvalidFormatException When an explicit position is less than 1
     */
    public function __construct(
        public readonly string $title,
        public readonly ?string $description = null,
        public readonly ?int $position = null,
    ) {
        if ($position !== null && $position < 1) {
            throw new InvalidFormatException('Block position must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Typed block-creation request
     * @throws InvalidFormatException When title is absent or any field has an invalid type or value
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::requireString($data, ContactsTestCommandConstants::FIELD_TITLE),
            self::optionalString($data, ContactsTestCommandConstants::FIELD_DESCRIPTION),
            self::optionalInt($data, ContactsTestCommandConstants::FIELD_POSITION),
        );
    }

    /** @return array<string, mixed> Command payload */
    public function toArray(): array
    {
        return [
            ContactsTestCommandConstants::FIELD_TITLE => $this->title,
            ContactsTestCommandConstants::FIELD_DESCRIPTION => $this->description,
            ContactsTestCommandConstants::FIELD_POSITION => $this->position,
        ];
    }
}

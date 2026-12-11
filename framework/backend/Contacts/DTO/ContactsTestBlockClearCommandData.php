<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Typed command-channel request to clear a contact block fixture by id or exact title. */
final class ContactsTestBlockClearCommandData extends BaseDTO implements SignalDataInterface
{
    /**
     * @param ?int $id Target contact block primary id, mutually exclusive with title
     * @param ?string $title Target exact block title, mutually exclusive with id
     * @throws InvalidFormatException When id and title are not mutually exclusive, id is less than 1, or title is empty
     */
    public function __construct(
        public readonly ?int $id = null,
        public readonly ?string $title = null,
    ) {
        if (($id === null) === ($title === null)) {
            throw new InvalidFormatException('Specify either id or title to clear a contact block.');
        }
        if ($id !== null && $id < 1) {
            throw new InvalidFormatException('Contact block id must be a positive integer.');
        }
        if ($title !== null && trim($title) === '') {
            throw new InvalidFormatException('Contact block title cannot be empty.');
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Typed block-clear request
     * @throws InvalidFormatException When fields have invalid types or violate the id/title contract
     */
    public static function fromArray(array $data): static
    {
        return new static(
            self::optionalInt($data, ContactsTestCommandConstants::FIELD_ID),
            self::optionalString($data, ContactsTestCommandConstants::FIELD_TITLE),
        );
    }

    /** @return array<string, mixed> Command payload carrying only the active selector */
    public function toArray(): array
    {
        return $this->id !== null
            ? [ContactsTestCommandConstants::FIELD_ID => $this->id]
            : [ContactsTestCommandConstants::FIELD_TITLE => $this->title];
    }
}

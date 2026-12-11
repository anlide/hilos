<?php

declare(strict_types=1);

namespace Hilos\Contacts\DTO;

use Hilos\BaseDTO;
use Hilos\Contacts\ContactsTestCommandConstants;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalDataInterface;

/** Typed command-channel request to clear one contact fixture by id. */
final class ContactsTestContactClearCommandData extends BaseDTO implements SignalDataInterface
{
    /**
     * @param int $id Target contact primary id (>= 1)
     * @throws InvalidFormatException When id is less than 1
     */
    public function __construct(public readonly int $id)
    {
        if ($id < 1) {
            throw new InvalidFormatException('Contact id must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $data Command payload
     * @return static Typed contact-clear request
     * @throws InvalidFormatException When id is absent, not an integer, or less than 1
     */
    public static function fromArray(array $data): static
    {
        return new static(self::requireInt($data, ContactsTestCommandConstants::FIELD_ID));
    }

    /** @return array{id: int} Command payload */
    public function toArray(): array
    {
        return [ContactsTestCommandConstants::FIELD_ID => $this->id];
    }
}

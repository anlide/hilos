<?php

declare(strict_types=1);

namespace Hilos\Contacts;

use Hilos\Core\Exception\InvalidFormatException;

/**
 * The way an inline ↑ / ↓ button steps a contact block or a contact by one place among its siblings.
 *
 * Payload DTOs hold the case; the wire carries its string value.
 */
enum ContactsMoveDirection: string
{
    /** One place towards the first row. */
    case Up = 'up';

    /** One place towards the last row. */
    case Down = 'down';

    private const string REFUSAL_UNKNOWN_DIRECTION = 'Direction must be up or down.';

    /**
     * Resolves the direction a payload names.
     *
     * @param string $value Wire value of the direction field
     * @return self Matching direction
     * @throws InvalidFormatException When the value names neither direction
     */
    public static function fromWire(string $value): self
    {
        return self::tryFrom($value) ?? throw new InvalidFormatException(self::REFUSAL_UNKNOWN_DIRECTION);
    }
}

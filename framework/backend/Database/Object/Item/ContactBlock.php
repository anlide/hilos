<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Core\Exception\ValidationException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\ContactBlock as EntityContactBlock;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\ContactBlocks as ObjectContactBlocks;

/**
 * Scalar contact block row on the public contacts page.
 *
 * @extends Object_<EntityContactBlock>
 * @property-read ?int $id
 * @property string $title
 * @property ?string $description
 * @property int $position
 */
class ContactBlock extends Object_
{
    public const string ENTITY_CLASS = EntityContactBlock::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectContactBlocks::class;
    public const string id = 'id';
    public const string title = 'title';
    public const string description = 'description';
    public const string position = 'position';

    public const int MAX_TITLE_CHARS = 255;
    public const int MAX_DESCRIPTION_CHARS = 500;

    private const string CONTROL_CHAR_PATTERN = '/[\x00-\x1F\x7F]/';

    /**
     * Validates and trims a contact block heading.
     *
     * @param string $title Submitted block title
     * @return string Trimmed single-line title within the column limit
     * @throws ValidationException When the title is invalid UTF-8, multiline, empty after trim, or too long
     */
    public static function assertValidTitle(string $title): string
    {
        if (!mb_check_encoding($title, 'UTF-8')) {
            throw new ValidationException('Block title must be valid UTF-8 text.');
        }
        if (preg_match(self::CONTROL_CHAR_PATTERN, $title) === 1) {
            throw new ValidationException('Block title must be a single line without control characters.');
        }

        $trimmed = trim($title);
        if ($trimmed === '') {
            throw new ValidationException('Block title cannot be empty.');
        }
        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_TITLE_CHARS) {
            throw new ValidationException('Block title must be at most ' . self::MAX_TITLE_CHARS . ' characters.');
        }

        return $trimmed;
    }

    /**
     * Validates and normalizes an optional contact block description line.
     *
     * @param ?string $description Submitted block description, or null
     * @return ?string Trimmed single-line description, or null when empty
     * @throws ValidationException When the description is invalid UTF-8, multiline, or too long
     */
    public static function normalizeDescription(?string $description): ?string
    {
        if ($description === null) {
            return null;
        }
        if (!mb_check_encoding($description, 'UTF-8')) {
            throw new ValidationException('Block description must be valid UTF-8 text.');
        }
        if (preg_match(self::CONTROL_CHAR_PATTERN, $description) === 1) {
            throw new ValidationException('Block description must be a single line without control characters.');
        }

        $trimmed = trim($description);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_DESCRIPTION_CHARS) {
            throw new ValidationException(
                'Block description must be at most ' . self::MAX_DESCRIPTION_CHARS . ' characters.',
            );
        }

        return $trimmed;
    }

    /**
     * @param int $position Display position to check
     * @throws ValidationException When the position is less than 1
     */
    public static function assertValidPosition(int $position): void
    {
        if ($position < 1) {
            throw new ValidationException('Block position must be at least 1.');
        }
    }

    /**
     * @param string $property Scalar property name
     * @return mixed Stored field value
     * @throws DatabaseException When the entity is misconfigured
     * @throws PropertyNotAccessibleException When the property is unknown
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::title => $this->entity->title,
            self::description => $this->entity->description,
            self::position => $this->entity->position,
            default => parent::__get($property),
        };
    }

    /**
     * @param string $property Writable scalar property name
     * @param mixed $value Value to persist
     * @throws DatabaseException When the property cannot be written
     */
    public function __set(string $property, mixed $value): void
    {
        match ($property) {
            self::title => $this->entity->title = (string)$value,
            self::description => $this->entity->description = $value === null ? null : (string)$value,
            self::position => $this->entity->position = (int)$value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar fields of the contact block */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::title => $this->entity->title,
            self::description => $this->entity->description,
            self::position => $this->entity->position,
        ];
    }
}

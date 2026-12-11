<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Contacts\ContactType;
use Hilos\Core\Exception\ValidationException;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Contact as EntityContact;
use Hilos\Database\Exception\PropertyNotAccessibleException;
use Hilos\Database\Object\Collection\Contacts as ObjectContacts;

/**
 * Scalar contact row belonging to a contact block.
 *
 * @extends Object_<EntityContact>
 * @property-read ?int $id
 * @property int $blockId
 * @property string $type
 * @property ?string $label
 * @property string $value
 * @property int $position
 * @property bool $visible
 */
class Contact extends Object_
{
    public const string ENTITY_CLASS = EntityContact::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectContacts::class;
    public const string id = 'id';
    public const string blockId = 'blockId';
    public const string type = 'type';
    public const string label = 'label';
    public const string value = 'value';
    public const string position = 'position';
    public const string visible = 'visible';

    public const int MAX_LABEL_CHARS = 255;

    private const string CONTROL_CHAR_PATTERN = '/[\x00-\x1F\x7F]/';

    /**
     * Validates and normalizes an optional contact label.
     *
     * @param ?string $label Submitted contact label, or null
     * @return ?string Trimmed single-line label, or null when empty
     * @throws ValidationException When the label is invalid UTF-8, multiline, or too long
     */
    public static function normalizeLabel(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }
        if (!mb_check_encoding($label, 'UTF-8')) {
            throw new ValidationException('Contact label must be valid UTF-8 text.');
        }
        if (preg_match(self::CONTROL_CHAR_PATTERN, $label) === 1) {
            throw new ValidationException('Contact label must be a single line without control characters.');
        }

        $trimmed = trim($label);
        if ($trimmed === '') {
            return null;
        }
        if (mb_strlen($trimmed, 'UTF-8') > self::MAX_LABEL_CHARS) {
            throw new ValidationException('Contact label must be at most ' . self::MAX_LABEL_CHARS . ' characters.');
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
            throw new ValidationException('Contact position must be at least 1.');
        }
    }

    /**
     * @return ContactType Resolved closed contact type enum case
     * @throws ValidationException When the stored type key does not match any known contact type
     */
    public function contactType(): ContactType
    {
        return ContactType::fromKey($this->entity->type);
    }

    /**
     * @return string Bootstrap Icons class name for the decorative type icon
     * @throws ValidationException When the stored type key does not match any known contact type
     */
    public function icon(): string
    {
        return $this->contactType()->icon();
    }

    /**
     * Re-validates the stored value and builds the canonical link href on the server.
     *
     * @return string Canonical href with an allowed scheme
     * @throws ValidationException When the stored type or value violates contact type rules
     */
    public function href(): string
    {
        return $this->contactType()->buildHref($this->entity->value);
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
            self::blockId => $this->entity->block_id,
            self::type => $this->entity->type,
            self::label => $this->entity->label,
            self::value => $this->entity->value,
            self::position => $this->entity->position,
            self::visible => $this->entity->visible,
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
            self::blockId => $this->entity->block_id = (int)$value,
            self::type => $this->entity->type = (string)$value,
            self::label => $this->entity->label = $value === null ? null : (string)$value,
            self::value => $this->entity->value = (string)$value,
            self::position => $this->entity->position = (int)$value,
            self::visible => $this->entity->visible = (bool)$value,
            default => parent::__set($property, $value),
        };
    }

    /** @return array<string, mixed> Scalar fields of the contact */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::blockId => $this->entity->block_id,
            self::type => $this->entity->type,
            self::label => $this->entity->label,
            self::value => $this->entity->value,
            self::position => $this->entity->position,
            self::visible => $this->entity->visible,
        ];
    }
}

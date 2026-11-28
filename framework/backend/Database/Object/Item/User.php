<?php

declare(strict_types=1);

namespace Hilos\Database\Object\Item;

use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\User as EntityUser;
use Hilos\Database\Object\Collection\Users as ObjectUsers;

/**
 * User - Object wrapper for user entity.
 *
 * Business logic layer with change tracking.
 *
 * @extends Object_<EntityUser>
 *
 * @property-read ?int $id
 * @property string $name
 * @property bool $admin
 * @property bool $block
 * @property ?int $lastActivity Epoch milliseconds; null when never recorded
 * @property ?string $themePick
 * @property bool $themePickInitialized
 * @property ?string $timeZone Exact IANA time zone; null for Automatic
 * @property ?string $lastBrowserTimeZone Last usable IANA time zone a browser of this person named; null when none has
 * @property ?int $languageId Stored language ID; null when not chosen
 * @property ?int $localeId Stored regional dialect ID; null when not chosen
 */
class User extends Object_
{
    public const string ENTITY_CLASS = EntityUser::class;
    public const string OBJECT_COLLECTION_CLASS = ObjectUsers::class;

    public const string id = 'id';
    public const string name = 'name';
    public const string admin = 'admin';
    public const string block = 'block';
    public const string lastActivity = 'lastActivity';
    public const string themePick = 'themePick';
    public const string themePickInitialized = 'themePickInitialized';
    public const string timeZone = 'timeZone';
    public const string lastBrowserTimeZone = 'lastBrowserTimeZone';
    public const string languageId = 'languageId';
    public const string localeId = 'localeId';

    /**
     * Returns the value of a user object property by name.
     *
     * @param string $property Property name (id, name, admin, block, lastActivity)
     * @return mixed Property value or parent method result
     * @throws DatabaseException If entity access fails
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            self::id => $this->entity->id,
            self::name => $this->entity->name,
            self::admin => $this->entity->admin,
            self::block => $this->entity->block,
            self::lastActivity => $this->entity->last_activity,
            self::themePick => $this->entity->theme_pick,
            self::themePickInitialized => $this->entity->theme_pick_initialized,
            self::timeZone => $this->entity->time_zone,
            self::lastBrowserTimeZone => $this->entity->last_browser_time_zone,
            self::languageId => $this->entity->language_id,
            self::localeId => $this->entity->locale_id,
            default => parent::__get($property),
        };
    }

    /**
     * Sets the value of a user object property.
     *
     * @param string $property Property name to set
     * @param mixed $value New value (cast to appropriate type)
     * @throws DatabaseException If entity sync fails
     */
    public function __set(string $property, mixed $value): void
    {
        match ($property) {
            self::name => $this->entity->name = (string)$value,
            self::admin => $this->entity->admin = (bool)$value,
            self::block => $this->entity->block = (bool)$value,
            self::lastActivity => $this->entity->last_activity = $value === null ? null : (int)$value,
            self::themePick => $this->entity->theme_pick = $value === null ? null : (string)$value,
            self::themePickInitialized => $this->entity->theme_pick_initialized = (bool)$value,
            self::timeZone => $this->entity->time_zone = $value === null ? null : (string)$value,
            self::lastBrowserTimeZone => $this->entity->last_browser_time_zone = $value === null ? null : (string)$value,
            self::languageId => $this->entity->language_id = $value === null ? null : (int)$value,
            self::localeId => $this->entity->locale_id = $value === null ? null : (int)$value,
            default => parent::__set($property, $value),
        };
    }

    /**
     * Converts the user object to an associative array with its browser-facing fields.
     *
     * `lastBrowserTimeZone` is intentionally excluded: it is read server-side through {@see __get} for work done
     * for the person without a browser, and no browser payload carries it (HIL-1582).
     *
     * @return array<string, mixed> Key => value array
     */
    public function toArray(): array
    {
        return [
            self::id => $this->entity->id,
            self::name => $this->entity->name,
            self::admin => $this->entity->admin,
            self::block => $this->entity->block,
            self::lastActivity => $this->entity->last_activity,
            self::themePick => $this->entity->theme_pick,
            self::themePickInitialized => $this->entity->theme_pick_initialized,
            self::timeZone => $this->entity->time_zone,
        ];
    }
}

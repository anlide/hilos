<?php

declare(strict_types=1);

namespace Hilos\Copyright;

use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Hilos;

/** The project copyright holder and the date format of its mark. */
final class CopyrightSettings
{
    public const string HOLDER_KEY = 'copyright.holder';
    public const string NOTICE_KEY = 'copyright.notice';
    public const string NOTICE_NONE = 'none';
    public const string NOTICE_YEAR = 'year';
    public const string NOTICE_DATE = 'date';
    public const array NOTICES = [self::NOTICE_NONE, self::NOTICE_YEAR, self::NOTICE_DATE];
    public const array KEYS = [self::HOLDER_KEY, self::NOTICE_KEY];

    /**
     * @return string Copyright holder, empty when the setting is absent
     * @throws DatabaseException When the stored setting cannot be read
     * @throws SettingException When the setting catalog or value is invalid
     */
    public static function holder(): string
    {
        $settings = Hilos::$setting;
        if ($settings === null || !isset($settings[self::HOLDER_KEY])) {
            return '';
        }

        return $settings[self::HOLDER_KEY]->string();
    }

    /**
     * @return string Date format, defaulting to year when the setting is absent
     * @throws DatabaseException When the stored setting cannot be read
     * @throws SettingException When the setting catalog or value is invalid
     */
    public static function notice(): string
    {
        $settings = Hilos::$setting;

        return $settings === null || !isset($settings[self::NOTICE_KEY])
            ? self::NOTICE_YEAR : $settings[self::NOTICE_KEY]->string();
    }
}

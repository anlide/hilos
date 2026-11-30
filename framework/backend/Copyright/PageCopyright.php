<?php

declare(strict_types=1);

namespace Hilos\Copyright;

use Hilos\Core\Page\DTO\PageDates;
use Hilos\Database\DatabaseException;
use Hilos\Database\Settings\Exception\SettingException;

/** Builds copyright data for the page response. */
final class PageCopyright
{
    public const string WIRE_KEY = 'pageCopyright';
    public const string HOLDER = 'holder';
    public const string NOTICE = 'notice';
    public const string CREATED_ON = 'createdOn';
    public const string MODIFIED_ON = 'modifiedOn';

    /**
     * @param ?PageDates $dates Calendar days supplied by the page
     * @return ?array{holder: string, notice: string, createdOn: string, modifiedOn: string} Copyright data, when there is a holder and dates
     * @throws DatabaseException When a stored setting cannot be read
     * @throws SettingException When the setting catalog or value is invalid
     */
    public static function wire(?PageDates $dates): ?array
    {
        if ($dates === null) {
            return null;
        }
        $holder = CopyrightSettings::holder();
        if ($holder === '') {
            return null;
        }

        return [
            self::HOLDER => $holder,
            self::NOTICE => CopyrightSettings::notice(),
            self::CREATED_ON => $dates->createdOn,
            self::MODIFIED_ON => $dates->modifiedOn,
        ];
    }
}

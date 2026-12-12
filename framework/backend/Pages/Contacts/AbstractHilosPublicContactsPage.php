<?php

declare(strict_types=1);

namespace Hilos\Pages\Contacts;

use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\Mutation\TableMutationType;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\Object\Item\Setting;
use Hilos\Database\Settings\Exception\SettingAccessorUnavailableException;
use Hilos\Database\Settings\Exception\SettingException;
use Hilos\Hilos;

/**
 * Abstract base for the Hilos public `/contacts` page.
 *
 * Projects bind the owning agent type and wire {@see HilosPublicContactsBrowserList} in
 * `BROWSER_LISTS` and `PAGE_LISTS`. Each subscription answers with the current intro-line
 * page data alongside the live visible-contacts list.
 */
abstract class AbstractHilosPublicContactsPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_PUBLIC_CONTACTS;

    public const PageReach REACH = PageReach::ROUTE;

    /** Public directory page: readable without a session ({@see PageAccessLevel}). */
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::PUBLIC;

    /** Wire page-data key carrying the section-level intro line. */
    public const string DATA_INTRO_LINE = 'introLine';

    public const array BROWSER = [
        BrowserConfigKey::SIGNAL => HilosSignalConstants::SUBSCRIPTION_PAGE_HILOS_PUBLIC_CONTACTS,
    ];

    public const array REQUIRED_LISTS = [HilosPublicContactsBrowserList::class];

    public const array READS_DB = [...parent::READS_DB, HilosDbContext::settings];

    /**
     * Reads the current section-level intro line from the settings catalog.
     *
     * @return string Configured intro line, or empty string when unset
     * @throws DatabaseException When persisted setting lookup fails
     * @throws SettingException When the settings accessor or catalog entry is unavailable or invalid
     */
    public static function readIntroLine(): string
    {
        if (Hilos::$setting === null) {
            throw new SettingAccessorUnavailableException('Settings accessor is not initialized');
        }

        return Hilos::$setting[ContactsSettingsCatalog::INTRO_LINE_KEY]->string();
    }

    /**
     * Reports whether a source fact can alter the public contacts intro line.
     *
     * @param SourceChange $change Committed DB or RT source fact
     * @return bool True when the fact targets the intro-line setting, clears settings, or omits the setting key
     */
    public static function observesIntroLineChange(SourceChange $change): bool
    {
        if (!$change->isDb() || $change->sourceKey !== HilosDbContext::settings) {
            return false;
        }
        if ($change->mutationType === TableMutationType::Clear) {
            return true;
        }

        $key = $change->row[Setting::key] ?? null;
        $previousKey = $change->previous[Setting::key] ?? null;

        return $key === ContactsSettingsCatalog::INTRO_LINE_KEY
            || $previousKey === ContactsSettingsCatalog::INTRO_LINE_KEY
            || ($key === null && $previousKey === null);
    }

    /**
     * @param string $acceptKey Subscribing connection, unused
     * @param PageRouteParams $params Route parameters, unused
     * @return ?PagePayload Page data carrying the current intro line
     * @throws DatabaseException When persisted setting lookup fails
     * @throws SettingException When the settings accessor or catalog entry is unavailable or invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        return new PagePayload(data: [self::DATA_INTRO_LINE => self::readIntroLine()]);
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Pages;

use Hilos\Constants\HilosPageConstants;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Page\AbstractHilosPage;
use Hilos\Core\Page\DTO\PageDates;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageReach;
use Hilos\Core\Page\PageRouteParams;

/**
 * AbstractHilosAboutPage - Abstract base for the Hilos public About page.
 *
 * Projects bind the owning agent type and can declare both calendar dates
 * of the About text for the copyright mark. The page has no browser data source.
 */
abstract class AbstractHilosAboutPage extends AbstractHilosPage
{
    public const string PAGE = HilosPageConstants::HILOS_ABOUT;

    public const PageReach REACH = PageReach::ROUTE;

    /** Public footer page: readable without a session ({@see PageAccessLevel}). */
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::PUBLIC;

    public const bool SUPPLIES_DATES = true;

    protected const ?string CREATED_ON = null;
    protected const ?string MODIFIED_ON = null;

    /**
     * @param string $acceptKey Subscribing connection, unused
     * @param PageRouteParams $params Route parameters, unused
     * @return ?PagePayload The declared dates, or null when the project has declared neither date
     * @throws InvalidArgumentException When the project declares only one date or the dates are invalid
     */
    protected function buildPagePayload(string $acceptKey, PageRouteParams $params): ?PagePayload
    {
        if (static::CREATED_ON === null && static::MODIFIED_ON === null) {
            return null;
        }
        if (static::CREATED_ON === null || static::MODIFIED_ON === null) {
            throw new InvalidArgumentException('The About page must declare both copyright dates');
        }

        return new PagePayload(dates: new PageDates(static::CREATED_ON, static::MODIFIED_ON));
    }
}

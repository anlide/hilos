<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Constants;

use Hilos\Constants\HilosPageConstants;

/**
 * PageConstants - Page constants for the hilos-website demo.
 *
 * Defines page identifiers used for user subscriptions.
 */
final class PageConstants
{
    /** @var string Hilos public Terms history page */
    public const string HILOS_TERMS_HISTORY = HilosPageConstants::HILOS_TERMS_HISTORY;

    /** @var string Hilos public Privacy history page */
    public const string HILOS_PRIVACY_HISTORY = HilosPageConstants::HILOS_PRIVACY_HISTORY;

    /** @var string HilosWebsite main page */
    public const string MAIN = 'main';

    /** @var string HilosWebsite history page */
    public const string HISTORY = 'history';

    /** @var string HilosWebsite factory section page */
    public const string FACTORY = 'factory';

    /** @var string HilosWebsite factory pipeline page */
    public const string FACTORY_PIPELINE = 'factory_pipeline';

    /** @var string HilosWebsite factory checks page */
    public const string FACTORY_CHECKS = 'factory_checks';

    /** @var string HilosWebsite dark factory page */
    public const string FACTORY_DARK = 'factory_dark';

    /** @var string HilosWebsite demos catalog page */
    public const string DEMOS = 'demos';

    /** @var string HilosWebsite video page */
    public const string VIDEO = 'video';
}

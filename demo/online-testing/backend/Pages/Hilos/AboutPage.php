<?php

declare(strict_types=1);

namespace Demo\OnlineTesting\Pages\Hilos;

use Demo\OnlineTesting\Constants\AgentType;
use Hilos\Pages\AbstractHilosAboutPage;

/**
 * AboutPage - About page implementation for the online-testing demo.
 */
final class AboutPage extends AbstractHilosAboutPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_INDEX;

    // Maintain the About text dates by hand. Update MODIFIED_ON when the text changes.
    protected const ?string CREATED_ON = '2026-06-14';
    protected const ?string MODIFIED_ON = '2026-10-20';
}

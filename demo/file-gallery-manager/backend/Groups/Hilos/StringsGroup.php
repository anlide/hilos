<?php

declare(strict_types=1);

namespace Demo\FileGalleryManager\Groups\Hilos;

use Hilos\Constants\HilosAgentType;
use Hilos\Groups\AbstractHilosStringsGroup;

/** Binds public string group subscriptions to the i18n library. */
final class StringsGroup extends AbstractHilosStringsGroup
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_I18N_LIBRARY;
}

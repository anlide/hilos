<?php

declare(strict_types=1);

namespace Hilos\Database\ChangeLog\Archive;

/** Settings vocabulary for the change log retention window. */
final class ChangeLogRetention
{
    /** Settings key holding the retention window in months. */
    public const string SETTING_KEY = 'change_log.retention_months';

    /** Keep the journal forever by default. */
    public const int FOREVER = 0;

    /** Retention windows accepted by the settings rule, in months. */
    public const array MONTHS = [self::FOREVER, 3, 6, 12, 24, 60];
}

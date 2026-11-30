<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Pages\Hilos\ChangeLog;

use Demo\BinanceBtcTracker\Constants\AgentType;
use Hilos\Pages\ChangeLog\AbstractHilosChangeLogArchivePage;

/**
 * ChangeLogArchivePage - Hilos change log archive for the binance-btc-tracker demo.
 */
final class ChangeLogArchivePage extends AbstractHilosChangeLogArchivePage
{
    public const string SUBSCRIPTION_AGENT_TYPE = AgentType::HILOS_CHANGE_LOG;
}

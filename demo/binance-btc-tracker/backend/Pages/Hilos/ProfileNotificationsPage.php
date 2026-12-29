<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Pages\Hilos;

use Demo\BinanceBtcTracker\Agents\Hilos\UserAgent;
use Demo\BinanceBtcTracker\Agents\Hilos\UsersLibraryAgent;
use Hilos\Pages\AbstractHilosProfileNotificationsPage;

/**
 * Binance BTC Tracker binding of the framework current-user notification channels page.
 *
 * Served by the person's own agent, which takes the channel preferences and addresses from its
 * memory; a guest is refused at the users library.
 *
 * @property UserAgent|UsersLibraryAgent $agent
 */
final class ProfileNotificationsPage extends AbstractHilosProfileNotificationsPage
{
}

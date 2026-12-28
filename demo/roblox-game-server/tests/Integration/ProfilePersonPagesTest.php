<?php

declare(strict_types=1);

namespace Demo\RobloxGameServer\Tests\Integration;

use Demo\RobloxGameServer\Core\Daemon\RobloxGameServerWorkerManager;
use Demo\RobloxGameServer\Database\Database;
use Demo\RobloxGameServer\Pages\Hilos\ProfileDataPage;
use Demo\RobloxGameServer\Pages\Hilos\ProfileNotificationsPage;
use Demo\RobloxGameServer\Pages\Hilos\ProfilePage;
use Demo\RobloxGameServer\Pages\Hilos\ProfileSessionsPage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of Roblox Game Server are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    protected const bool SELF_CONNECTION_NAMES_PERSON = true;

    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'notifications' => [ProfileNotificationsPage::class];
        yield 'sessions' => [ProfileSessionsPage::class];
        yield 'data' => [ProfileDataPage::class];
    }

    /** @param bool $initHilos Whether the project facade is still to be initialized in this process */
    protected function initializeDatabase(bool $initHilos): void
    {
        Database::initialize(initHilos: $initHilos);
    }

    /** @return WorkerManager This demo's production worker */
    protected function createWorker(): WorkerManager
    {
        return new RobloxGameServerWorkerManager(1);
    }
}

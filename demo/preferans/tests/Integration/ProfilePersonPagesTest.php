<?php

declare(strict_types=1);

namespace Demo\Preferans\Tests\Integration;

use Demo\Preferans\Core\Daemon\PreferansWorkerManager;
use Demo\Preferans\Database\Database;
use Demo\Preferans\Pages\Hilos\ProfileDataPage;
use Demo\Preferans\Pages\Hilos\ProfileNotificationsPage;
use Demo\Preferans\Pages\Hilos\ProfilePage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of Preferans are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'notifications' => [ProfileNotificationsPage::class];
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
        return new PreferansWorkerManager(1);
    }
}

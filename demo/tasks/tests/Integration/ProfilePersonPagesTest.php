<?php

declare(strict_types=1);

namespace Demo\Tasks\Tests\Integration;

use Demo\Tasks\Core\Daemon\TasksWorkerManager;
use Demo\Tasks\Database\Database;
use Demo\Tasks\Pages\Hilos\ProfileDataPage;
use Demo\Tasks\Pages\Hilos\ProfilePage;
use Demo\Tasks\Pages\Hilos\ProfileSecurityPage;
use Demo\Tasks\Pages\Hilos\ProfileSignInPage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of Tasks are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'sign in' => [ProfileSignInPage::class];
        yield 'security' => [ProfileSecurityPage::class];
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
        return new TasksWorkerManager(1);
    }
}

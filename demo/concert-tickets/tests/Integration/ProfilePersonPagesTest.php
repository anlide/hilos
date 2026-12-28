<?php

declare(strict_types=1);

namespace Demo\ConcertTickets\Tests\Integration;

use Demo\ConcertTickets\Core\Daemon\ConcertTicketsWorkerManager;
use Demo\ConcertTickets\Database\Database;
use Demo\ConcertTickets\Pages\Hilos\ProfileAgreementsPage;
use Demo\ConcertTickets\Pages\Hilos\ProfileDataPage;
use Demo\ConcertTickets\Pages\Hilos\ProfileNotificationsPage;
use Demo\ConcertTickets\Pages\Hilos\ProfilePage;
use Demo\ConcertTickets\Pages\Hilos\ProfileSecurityPage;
use Demo\ConcertTickets\Pages\Hilos\ProfileSessionsPage;
use Demo\ConcertTickets\Pages\Hilos\ProfileSignInPage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of Concert Tickets are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'sign in' => [ProfileSignInPage::class];
        yield 'notifications' => [ProfileNotificationsPage::class];
        yield 'sessions' => [ProfileSessionsPage::class];
        yield 'security' => [ProfileSecurityPage::class];
        yield 'agreements' => [ProfileAgreementsPage::class];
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
        return new ConcertTicketsWorkerManager(1);
    }
}

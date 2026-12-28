<?php

declare(strict_types=1);

namespace Demo\Pmd\Tests\Integration;

use Demo\Pmd\Browser\List\ProfileDevicesBrowserList;
use Demo\Pmd\Core\Daemon\PmdWorkerManager;
use Demo\Pmd\Database\Database;
use Demo\Pmd\Pages\Hilos\ProfileAgreementsPage;
use Demo\Pmd\Pages\Hilos\ProfileDataPage;
use Demo\Pmd\Pages\Hilos\ProfileDevicesPage;
use Demo\Pmd\Pages\Hilos\ProfileNotificationsPage;
use Demo\Pmd\Pages\Hilos\ProfilePage;
use Demo\Pmd\Pages\Hilos\ProfileSecurityPage;
use Demo\Pmd\Pages\Hilos\ProfileSessionsPage;
use Demo\Pmd\Pages\Hilos\ProfileSignInPage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of PMD are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    protected const bool SELF_CONNECTION_NAMES_PERSON = true;

    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'sign in' => [ProfileSignInPage::class];
        yield 'notifications' => [ProfileNotificationsPage::class];
        yield 'sessions' => [ProfileSessionsPage::class];
        yield 'devices' => [ProfileDevicesPage::class];
        yield 'security' => [ProfileSecurityPage::class];
        yield 'agreements' => [ProfileAgreementsPage::class];
        yield 'data' => [ProfileDataPage::class];
    }

    /** A device another worker stored brings the open tab of its person the device list alone, and another person's tab nothing. */
    public function testAStoredDeviceBringsTheOpenTabItsDeviceList(): void
    {
        $this->open(self::OWN_TAB, $this->ownId, ProfileDevicesPage::class);
        $opened = self::goneAtByDevice(self::fullAnswer($this->takeFrames()[self::OWN_TAB], ProfileDevicesPage::class));
        $this->open(self::FOREIGN_TAB, $this->foreignId, ProfileDevicesPage::class);
        self::assertSame([self::FOREIGN_TAB], array_keys($this->takeFrames()));

        $device = self::device($this->ownId, 'Own tablet');
        $this->hearCreated(HilosDbContext::pushSubscriptions, $device);

        $frames = $this->takeFrames();
        self::assertSame([self::OWN_TAB], array_keys($frames));
        self::assertInstanceOf(PageResponseSignalData::class, $frames[self::OWN_TAB]);
        self::assertSame(ProfileDevicesPage::PAGE, $frames[self::OWN_TAB]->pageKey);
        $payload = PageResponseSignalData::fromArray($frames[self::OWN_TAB]->toArray())->payload;
        self::assertSame([], $payload->data, 'A device fact sends no full answer');
        self::assertSame([ProfileDevicesBrowserList::LIST], array_keys($payload->lists));
        self::assertSame($opened + [$device => null], self::goneAtByDevice($payload));
    }

    /** @param bool $initHilos Whether the project facade is still to be initialized in this process */
    protected function initializeDatabase(bool $initHilos): void
    {
        Database::initialize(initHilos: $initHilos);
    }

    /** @return WorkerManager This demo's production worker */
    protected function createWorker(): WorkerManager
    {
        return new PmdWorkerManager(1);
    }
}

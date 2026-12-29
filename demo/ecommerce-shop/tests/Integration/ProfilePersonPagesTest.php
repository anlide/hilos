<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Core\Daemon\EcommerceShopWorkerManager;
use Demo\EcommerceShop\Database\Database;
use Demo\EcommerceShop\Pages\Hilos\ProfileDataPage;
use Demo\EcommerceShop\Pages\Hilos\ProfileNotificationsPage;
use Demo\EcommerceShop\Pages\Hilos\ProfilePage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of Ecommerce Shop are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    /** 2026-12-23T10:00:00Z in epoch milliseconds. */
    private const int CONFIRMED_AT = 1798020000000;

    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'notifications' => [ProfileNotificationsPage::class];
        yield 'data' => [ProfileDataPage::class];
    }

    /**
     * An address another worker confirmed gives the person's open notifications one full answer, and another person's tab nothing.
     * The shop's browser context has a rule of its own for the cart pages, and it leaves the profile rule in force.
     */
    public function testAConfirmedAddressAnswersTheOpenNotificationsOnce(): void
    {
        $this->open(self::OWN_TAB, $this->ownId, ProfileNotificationsPage::class);
        $opened = $this->takeFrames();
        self::assertSame([self::OWN_TAB], array_keys($opened));
        self::assertSame(['own@example.test'], self::addresses(self::fullAnswer($opened[self::OWN_TAB], ProfileNotificationsPage::class)));
        $this->open(self::FOREIGN_TAB, $this->foreignId, ProfileNotificationsPage::class);
        self::assertSame([self::FOREIGN_TAB], array_keys($this->takeFrames()));

        $this->hearCreated(HilosDbContext::identities, self::confirmedAddress($this->ownId, 'own-work@example.test', self::CONFIRMED_AT));

        $frames = $this->takeFrames();
        self::assertSame([self::OWN_TAB], array_keys($frames));
        self::assertSame(
            ['own@example.test', 'own-work@example.test'],
            self::addresses(self::fullAnswer($frames[self::OWN_TAB], ProfileNotificationsPage::class)),
        );
    }

    /** @param bool $initHilos Whether the project facade is still to be initialized in this process */
    protected function initializeDatabase(bool $initHilos): void
    {
        Database::initialize(initHilos: $initHilos);
    }

    /** @return WorkerManager This demo's production worker */
    protected function createWorker(): WorkerManager
    {
        return new EcommerceShopWorkerManager(1);
    }
}

<?php

declare(strict_types=1);

namespace Demo\Polls\Tests\Integration;

use Demo\Polls\Core\Daemon\PollsWorkerManager;
use Demo\Polls\Database\Database;
use Demo\Polls\Pages\Hilos\ProfileAgreementsHistoryPage;
use Demo\Polls\Pages\Hilos\ProfileAgreementsPage;
use Demo\Polls\Pages\Hilos\ProfileDataPage;
use Demo\Polls\Pages\Hilos\ProfilePage;
use Demo\Polls\Pages\Hilos\ProfileSecurityPage;
use Demo\Polls\Pages\Hilos\ProfileSessionsPage;
use Demo\Polls\Pages\Hilos\ProfileSignInPage;
use Hilos\Core\Daemon\WorkerManager;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Legal\LegalDocument;
use Hilos\Pages\AbstractHilosProfileSectionPage;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\ProfilePersonPagesCase;

/** The own-profile pages of Polls are answered by the agent of the person behind the tab, and refused to a guest. */
#[IntegrationTest]
final class ProfilePersonPagesTest extends ProfilePersonPagesCase
{
    /** 2026-12-23T10:00:00Z in epoch milliseconds. */
    private const int ACCEPTED_AT = 1798020000000;

    /** @return iterable<string, array{class-string<AbstractHilosProfileSectionPage>}> Every profile page this demo serves */
    public static function pages(): iterable
    {
        yield 'root' => [ProfilePage::class];
        yield 'sign in' => [ProfileSignInPage::class];
        yield 'sessions' => [ProfileSessionsPage::class];
        yield 'security' => [ProfileSecurityPage::class];
        yield 'agreements' => [ProfileAgreementsPage::class];
        yield 'history' => [ProfileAgreementsHistoryPage::class];
        yield 'data' => [ProfileDataPage::class];
    }

    /** Accepting a document gives the person's open agreements and history one full answer each, and another person's tab nothing. */
    public function testAnAcceptedDocumentAnswersTheOpenAgreementsAndHistoryOnce(): void
    {
        $this->connect(self::SECOND_TAB, $this->ownId, 'Own second browser');
        $this->open(self::OWN_TAB, $this->ownId, ProfileAgreementsPage::class);
        $this->open(self::SECOND_TAB, $this->ownId, ProfileAgreementsHistoryPage::class);
        $this->open(self::FOREIGN_TAB, $this->foreignId, ProfileAgreementsPage::class);
        self::assertSame([self::FOREIGN_TAB], array_keys($this->takeFrames()));

        $this->hearCreated(HilosDbContext::legalAcceptances, self::acceptance($this->ownId, LegalDocument::PRIVACY, self::ACCEPTED_AT));

        $frames = $this->takeFrames();
        self::assertSame([self::OWN_TAB, self::SECOND_TAB], array_keys($frames));
        foreach ([self::OWN_TAB => ProfileAgreementsPage::class, self::SECOND_TAB => ProfileAgreementsHistoryPage::class] as $tab => $pageClass) {
            self::assertSame([
                LegalDocument::TERMS->value => [['revisionId' => '2026-10-07', 'acceptedAt' => self::OWN_MOMENT]],
                LegalDocument::PRIVACY->value => [['revisionId' => '2026-12-22', 'acceptedAt' => self::ACCEPTED_AT]],
            ], self::acceptanceMarks(self::fullAnswer($frames[$tab], $pageClass)));
        }
    }

    /** @param bool $initHilos Whether the project facade is still to be initialized in this process */
    protected function initializeDatabase(bool $initHilos): void
    {
        Database::initialize(initHilos: $initHilos);
    }

    /** @return WorkerManager This demo's production worker */
    protected function createWorker(): WorkerManager
    {
        return new PollsWorkerManager(1);
    }
}

<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Unit;

use Demo\Chat\Hilos;
use Demo\Chat\Legal\LegalCatalog;
use Hilos\Auth\AccessLog\AccessLogPolicy;
use Hilos\Legal\DeviationDirection;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\LegalStanding;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Legal\LegalWire;
use Hilos\Legal\StandardSetCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Snapshot of what the chat publishes as legal documents.
 *
 * A person holds a revision, so removing one from the catalog turns "show me the text I agreed
 * to" into a lie. This test makes that removal a red build, before the deploy: publishing a
 * revision appends to the snapshot, and nothing already listed may change. It reads through the
 * resolver, so the whole declaration is validated on the way.
 */
final class ChatLegalCatalogSnapshotTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Hilos::initBrowser();
    }

    protected function tearDown(): void
    {
        Hilos::resetBrowser();

        parent::tearDown();
    }

    public function testTheFacadeBindsTheChatCatalog(): void
    {
        self::assertSame(LegalCatalog::class, Hilos::legalCatalogClass());
    }

    public function testNoPublishedRevisionIsEverTakenAway(): void
    {
        $published = [];
        foreach (LegalCatalogResolver::documents() as $document) {
            foreach (LegalCatalogResolver::revisions($document) as $revision) {
                $published[$document->value][$revision->id] = $revision->setVersion;
            }
        }

        self::assertSame(
            [
                LegalDocument::TERMS->value => ['2026-09-17' => 1, '2026-09-27' => 1, '2026-10-01' => 1],
                LegalDocument::PRIVACY->value => ['2026-09-17' => 1, '2026-10-05' => 1, '2026-12-22' => 1],
            ],
            $published,
            'revision ids and the standard set version each adopts',
        );

        $privacy = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        self::assertSame('2026-12-22', $privacy->id);
        self::assertSame('2026-12-22', $privacy->publishedOn);
        self::assertSame('2027-01-31', $privacy->effectiveOn);
        self::assertSame(LegalSignificance::SUBSTANTIAL, $privacy->significance);

        foreach ([
            '2026-12-22' => LegalStanding::WINDOW,
            '2027-01-30' => LegalStanding::WINDOW,
            '2027-01-31' => LegalStanding::LAPSED,
        ] as $today => $expectedStanding) {
            $standing = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-10-05'], $today);
            self::assertSame($expectedStanding, $standing->standing, $today);
            self::assertSame('2027-01-31', $standing->deadline, $today);
        }

        $first = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-09-17'], '2026-12-22');
        self::assertSame(LegalStanding::LAPSED, $first->standing);
        self::assertSame('2026-10-05', $first->deadline);

        $current = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-12-22'], '2027-01-31');
        self::assertSame(LegalStanding::COVERED, $current->standing);
        self::assertSame('2026-12-22', $current->held?->id);
        self::assertNull($current->deadline);

        $noAcceptance = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, [], '2027-01-31');
        self::assertSame(LegalStanding::NONE, $noAcceptance->standing);
        self::assertNull($noAcceptance->held);
        self::assertNull($noAcceptance->deadline);
    }

    /**
     * The latest revisions declare four stricter terms clauses and two stricter privacy clauses.
     */
    public function testTheLatestRevisionsCarryTheChatDeviations(): void
    {
        self::assertSame(
            [
                LegalDocument::TERMS->value => [
                    StandardSetCatalog::CLAUSE_FILE_ACCESS => DeviationDirection::STRICTER,
                    StandardSetCatalog::CLAUSE_RETENTION => DeviationDirection::STRICTER,
                    StandardSetCatalog::CLAUSE_MODERATION => DeviationDirection::STRICTER,
                    StandardSetCatalog::CLAUSE_AVAILABILITY => DeviationDirection::STRICTER,
                ],
                LegalDocument::PRIVACY->value => [
                    StandardSetCatalog::CLAUSE_DELETION => DeviationDirection::STRICTER,
                    StandardSetCatalog::CLAUSE_ACCESS_LOG => DeviationDirection::STRICTER,
                ],
            ],
            [
                LegalDocument::TERMS->value => self::deviationsOf(LegalCatalogResolver::latestRevision(LegalDocument::TERMS)),
                LegalDocument::PRIVACY->value => self::deviationsOf(LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY)),
            ],
        );
        self::assertFalse(AccessLogPolicy::keepsLog());
    }

    /** The composed policy and the introduction describe current analytics and possible additions. */
    public function testPrivacyTextStatesTheAnalyticsException(): void
    {
        $revision = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        $clauses = LegalWire::clauses(LegalCatalogResolver::compose(LegalDocument::PRIVACY, $revision->id));
        $texts = array_column($clauses, 'text', 'clauseKey');
        self::assertStringContainsString('Analytics still records', $texts[StandardSetCatalog::CLAUSE_ACCESS_LOG]);

        $deletion = $texts[StandardSetCatalog::CLAUSE_DELETION];
        foreach ([
            'Each opening of a connection records the available IP address',
            'the two connections can leave two addresses',
            'Analytics also records HTTP requests handled by Hilos, including requests without a session',
            'method, path, time, duration and response status when available',
            'omits arbitrary request parameters and API request bodies',
            'may in the future also retain the available IP address and browser and language details',
            'may in the future record the source of an arrival on the site through a link',
            'external referring domain and any available utm_source, utm_medium, utm_campaign, utm_term and utm_content',
            'The full URL and other parameters are omitted',
            'Internal navigation and reconnecting do not count as another arrival',
            'may in the future record the time, key and operation of a saved setting change',
            'Old and new setting values are omitted from analytics',
            'no automatic deletion period for raw analytics',
            'The 12-month retention period applies to the separate account access log',
            'your numeric account number, events attributed to it, and recorded network addresses remain',
            'addresses may allow a person to be recognized again',
            'whose actor is confirmed to be your account, including accounts merged into it',
            "another person's events, guest events or requests without a session",
        ] as $promise) {
            self::assertStringContainsString($promise, $deletion);
        }

        $previousClauses = LegalWire::clauses(LegalCatalogResolver::compose(LegalDocument::PRIVACY, '2026-10-05'));
        $previousTexts = array_column($previousClauses, 'text', 'clauseKey');
        $previousDeletion = $previousTexts[StandardSetCatalog::CLAUSE_DELETION];
        self::assertStringContainsString('network addresses remain', $previousDeletion);
        self::assertStringNotContainsString('utm_source', $previousDeletion);
        self::assertStringNotContainsString('requests without a session', $previousDeletion);
        self::assertStringNotContainsString('saved setting change', $previousDeletion);
        self::assertSame($previousTexts[StandardSetCatalog::CLAUSE_ACCESS_LOG], $texts[StandardSetCatalog::CLAUSE_ACCESS_LOG]);

        $page = file_get_contents(dirname(__DIR__, 2) . '/frontend/src/views/Privacy/Privacy.vue');
        self::assertIsString($page);
        self::assertStringContainsString('records analytics', $page);
        self::assertStringContainsString('including requests without a session', $page);
        self::assertStringContainsString('may expand to', $page);
        self::assertStringContainsString('cover referral sources', $page);
        self::assertStringContainsString('saved setting changes', $page);
        self::assertStringContainsString('The separate account access log is disabled.', $page);
        self::assertStringContainsString('network addresses remain', $page);
        self::assertStringContainsString('no automatic deletion period', $page);
        self::assertStringNotContainsString('No analytics', $page);
    }

    /**
     * @param LegalRevision $revision Revision to compose
     * @return array<string, DeviationDirection> Direction per deviated clause key, in the standard's order
     */
    private static function deviationsOf(LegalRevision $revision): array
    {
        $deviations = [];
        foreach (LegalCatalogResolver::compose($revision->document, $revision->id)->clauses as $clause) {
            if ($clause->deviation === null) {
                continue;
            }

            self::assertNotSame('', LegalCatalogResolver::text($clause->deviation->textFile));
            $deviations[$clause->standard->key] = $clause->deviation->direction;
        }

        return $deviations;
    }
}

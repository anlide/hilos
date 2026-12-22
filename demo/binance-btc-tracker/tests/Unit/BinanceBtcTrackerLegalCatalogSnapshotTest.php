<?php

declare(strict_types=1);

namespace Demo\BinanceBtcTracker\Tests\Unit;

use Demo\BinanceBtcTracker\Hilos;
use Demo\BinanceBtcTracker\Legal\BinanceBtcTrackerLegalCatalog;
use Hilos\Auth\AccessLog\AccessLogPolicy;
use Hilos\Legal\DeviationDirection;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\LegalStanding;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Legal\LegalWire;
use Hilos\Legal\StandardSetCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Snapshot of what the binance-btc-tracker demo publishes as legal documents.
 *
 * A person holds a revision, so removing one from the catalog turns "show me the text I agreed
 * to" into a lie. This test makes that removal a red build, before the deploy: publishing a
 * revision appends to the snapshot, and nothing already listed may change. It reads through the
 * resolver, so the whole declaration is validated on the way.
 */
final class BinanceBtcTrackerLegalCatalogSnapshotTest extends TestCase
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

    public function testTheFacadeBindsTheProjectCatalog(): void
    {
        self::assertSame(BinanceBtcTrackerLegalCatalog::class, Hilos::legalCatalogClass());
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
                LegalDocument::TERMS->value => ['2026-09-29' => 1],
                LegalDocument::PRIVACY->value => [
                    '2026-09-29' => 1,
                    '2026-10-09' => 1,
                    '2026-12-22' => 1,
                ],
            ],
            $published,
            'revision ids and the standard set version each adopts',
        );

        $privacy = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        self::assertSame('2026-12-22', $privacy->id);
        self::assertSame('2026-12-22', $privacy->publishedOn);
        self::assertSame('2027-01-31', $privacy->effectiveOn);
        self::assertSame(1, $privacy->setVersion);
        self::assertSame(LegalSignificance::SUBSTANTIAL, $privacy->significance);

        foreach ([
            '2026-12-22' => LegalStanding::WINDOW,
            '2027-01-30' => LegalStanding::WINDOW,
            '2027-01-31' => LegalStanding::LAPSED,
        ] as $today => $expectedStanding) {
            $standing = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-10-09'], $today);
            self::assertSame($expectedStanding, $standing->standing, $today);
            self::assertSame('2027-01-31', $standing->deadline, $today);
        }

        $first = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-09-29'], '2026-12-22');
        self::assertSame(LegalStanding::LAPSED, $first->standing);
        self::assertSame('2026-10-09', $first->deadline);

        $current = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-12-22'], '2027-01-31');
        self::assertSame(LegalStanding::COVERED, $current->standing);
        self::assertSame('2026-12-22', $current->held?->id);
        self::assertNull($current->deadline);

        $noAcceptance = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, [], '2027-01-31');
        self::assertSame(LegalStanding::NONE, $noAcceptance->standing);
        self::assertNull($noAcceptance->held);
        self::assertNull($noAcceptance->deadline);
    }

    /** Terms stays standard; current Privacy declares one stricter deletion clause and keeps its access log. */
    public function testTheCurrentDocumentsDeclareTheAnalyticsException(): void
    {
        $terms = LegalCatalogResolver::latestRevision(LegalDocument::TERMS);
        foreach (LegalCatalogResolver::compose(LegalDocument::TERMS, $terms->id)->clauses as $clause) {
            self::assertNull($clause->deviation, $clause->standard->key);
        }

        $privacy = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        $deviations = [];
        foreach (LegalCatalogResolver::compose(LegalDocument::PRIVACY, $privacy->id)->clauses as $clause) {
            if ($clause->deviation !== null) {
                $deviations[$clause->standard->key] = $clause->deviation->direction;
            }
        }
        self::assertSame([StandardSetCatalog::CLAUSE_DELETION => DeviationDirection::STRICTER], $deviations);
        self::assertTrue(AccessLogPolicy::keepsLog());
    }

    /** The composed policy and introduction disclose current analytics and possible additions. */
    public function testPrivacyTextStatesTheAnalyticsException(): void
    {
        $privacy = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        self::assertCount(1, $privacy->deviations);
        $clauses = LegalWire::clauses(LegalCatalogResolver::compose(LegalDocument::PRIVACY, $privacy->id));
        $texts = array_column($clauses, 'text', 'clauseKey');
        $deletion = $texts[StandardSetCatalog::CLAUSE_DELETION];

        foreach ([
            'Analytics records event times, browser sessions',
            'Each opening of a connection records the available IP address',
            'the two connections can leave two addresses',
            'HTTP requests handled by Hilos, including requests without a session',
            'method, path, time, duration and response status when available',
            'omits arbitrary request parameters and API request bodies',
            'Recording a request does not create a session or an account',
            'may in the future also retain the available IP address and browser and language details',
            'Arriving on the site is separate from signing in to an account',
            'may in the future record the source of an arrival on the site through a link',
            'external referring domain and any available utm_source, utm_medium, utm_campaign, utm_term and utm_content',
            'The full URL and other parameters are omitted',
            'Internal navigation and reconnecting do not count as another arrival',
            'may in the future record the time, key and operation of a saved setting change',
            'Old and new setting values are omitted from analytics',
            'The change log is a separate record',
            'no automatic deletion period for raw analytics',
            'The 12-month retention period applies to the separate account access log',
            'your numeric account number, events attributed to it, and recorded network addresses remain',
            'addresses may allow a person to be recognized again',
            'whose actor is confirmed to be your account, including accounts merged into it',
            "Using the same browser does not entitle you to another person's events, guest events or requests without a session",
        ] as $promise) {
            self::assertStringContainsString($promise, $deletion);
        }

        foreach (['2026-09-29', '2026-10-09'] as $id) {
            $olderClauses = LegalWire::clauses(LegalCatalogResolver::compose(LegalDocument::PRIVACY, $id));
            $olderTexts = array_column($olderClauses, 'text', 'clauseKey');
            self::assertNotSame('', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertStringNotContainsString('utm_source', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertStringNotContainsString('requests without a session', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertStringNotContainsString('saved setting change', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertSame($olderTexts[StandardSetCatalog::CLAUSE_ACCESS_LOG], $texts[StandardSetCatalog::CLAUSE_ACCESS_LOG]);
        }

        $page = file_get_contents(dirname(__DIR__, 2) . '/frontend/src/views/Privacy/Privacy.vue');
        self::assertIsString($page);
        $page = preg_replace('/\s+/', ' ', $page);
        self::assertIsString($page);
        self::assertStringContainsString('records analytics about event times', $page);
        self::assertStringContainsString('including requests without a session', $page);
        self::assertStringContainsString('Analytics may later retain IP, browser and language details for requests without a session', $page);
        self::assertStringContainsString('record referral sources', $page);
        self::assertStringContainsString('record saved setting changes without their values', $page);
        self::assertStringContainsString('your numeric account number, analytics events and recorded network addresses remain', $page);
        self::assertStringContainsString('no automatic deletion period', $page);
        self::assertStringContainsString('12 months under its own rules', $page);
        self::assertStringNotContainsString('stores only', $page);
        self::assertStringNotContainsString('No analytics', $page);
    }
}

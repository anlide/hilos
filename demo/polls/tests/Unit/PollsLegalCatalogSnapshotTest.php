<?php

declare(strict_types=1);

namespace Demo\Polls\Tests\Unit;

use Demo\Polls\Hilos;
use Demo\Polls\Legal\PollsLegalCatalog;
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
 * Snapshot of what the polls demo publishes as legal documents.
 *
 * A person holds a revision, so removing one from the catalog turns "show me the text I agreed
 * to" into a lie. This test makes that removal a red build, before the deploy: publishing a
 * revision appends to the snapshot, and nothing already listed may change. It reads through the
 * resolver, so the whole declaration is validated on the way.
 */
final class PollsLegalCatalogSnapshotTest extends TestCase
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
        self::assertSame(PollsLegalCatalog::class, Hilos::legalCatalogClass());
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
                LegalDocument::TERMS->value => ['2026-09-17' => 1, '2026-10-01' => 1, '2026-10-07' => 1],
                LegalDocument::PRIVACY->value => ['2026-09-17' => 1, '2026-10-09' => 1, '2026-12-22' => 1],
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
            $standing = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-10-09'], $today);
            self::assertSame($expectedStanding, $standing->standing, $today);
            self::assertSame('2027-01-31', $standing->deadline, $today);
        }

        $first = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-09-17'], '2026-12-22');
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

    /** First Terms has no deviations; latest Terms has availability; current Privacy declares deletion. */
    public function testTheCurrentDocumentsDeclareTheAnalyticsException(): void
    {
        $firstTerms = LegalCatalogResolver::compose(LegalDocument::TERMS, '2026-09-17');
        foreach ($firstTerms->clauses as $clause) {
            self::assertNull($clause->deviation, $clause->standard->key);
        }

        $latestTerms = LegalCatalogResolver::latestRevision(LegalDocument::TERMS);
        $termsDeviations = [];
        foreach (LegalCatalogResolver::compose(LegalDocument::TERMS, $latestTerms->id)->clauses as $clause) {
            if ($clause->deviation !== null) {
                $termsDeviations[$clause->standard->key] = $clause->deviation->direction;
            }
        }
        self::assertSame([StandardSetCatalog::CLAUSE_AVAILABILITY => DeviationDirection::STRICTER], $termsDeviations);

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
            'may in the future also retain the available IP address and browser and language details',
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
            "another person's events, guest events or requests without a session",
        ] as $promise) {
            self::assertStringContainsString($promise, $deletion);
        }

        foreach (['2026-09-17', '2026-10-09'] as $id) {
            $olderClauses = LegalWire::clauses(LegalCatalogResolver::compose(LegalDocument::PRIVACY, $id));
            $olderTexts = array_column($olderClauses, 'text', 'clauseKey');
            self::assertNotSame('', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertStringNotContainsString('utm_source', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertStringNotContainsString('requests without a session', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertStringNotContainsString('saved setting change', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
            self::assertSame($olderTexts[StandardSetCatalog::CLAUSE_ACCESS_LOG], $texts[StandardSetCatalog::CLAUSE_ACCESS_LOG]);
        }

        $page = file_get_contents(dirname(__DIR__, 2) . '/frontend/src/app/views/privacy/privacy.ts');
        self::assertIsString($page);
        $page = preg_replace('/\s+/', ' ', $page);
        self::assertIsString($page);
        self::assertStringContainsString('records analytics', $page);
        self::assertStringContainsString('including requests without a session', $page);
        self::assertStringContainsString('Analytics may expand to cover referral sources', $page);
        self::assertStringContainsString('saved setting changes', $page);
        self::assertStringContainsString('your chosen display name and the votes you cast', $page);
        self::assertStringContainsString('network addresses remain', $page);
        self::assertStringContainsString('no automatic deletion period', $page);
        self::assertStringContainsString('uses no third-party trackers', $page);
        self::assertStringContainsString('demo data may be reset at any time', $page);
        self::assertStringNotContainsString('stores only', $page);
        self::assertStringNotContainsString('No analytics', $page);
    }
}

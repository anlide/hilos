<?php

declare(strict_types=1);

namespace Demo\HilosWebsite\Tests\Unit;

use Demo\HilosWebsite\Hilos;
use Demo\HilosWebsite\Legal\HilosWebsiteLegalCatalog;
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
 * Snapshot of what the hilos-website demo publishes as legal documents.
 *
 * A person holds a revision, so removing one from the catalog turns "show me the text I agreed
 * to" into a lie. This test makes that removal a red build, before the deploy: publishing a
 * revision appends to the snapshot, and nothing already listed may change. It reads through the
 * resolver, so the whole declaration is validated on the way.
 */
final class HilosWebsiteLegalCatalogSnapshotTest extends TestCase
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
        self::assertSame(HilosWebsiteLegalCatalog::class, Hilos::legalCatalogClass());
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
                LegalDocument::TERMS->value => ['2026-11-19' => 1],
                LegalDocument::PRIVACY->value => ['2026-11-19' => 1, '2026-12-22' => 1],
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
            $standing = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-11-19'], $today);
            self::assertSame($expectedStanding, $standing->standing, $today);
            self::assertSame('2027-01-31', $standing->deadline, $today);
        }

        $current = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, ['2026-12-22'], '2027-01-31');
        self::assertSame(LegalStanding::COVERED, $current->standing);
        self::assertSame('2026-12-22', $current->held?->id);
        self::assertNull($current->deadline);

        $noAcceptance = LegalStandingResolver::standingOf(LegalDocument::PRIVACY, [], '2027-01-31');
        self::assertSame(LegalStanding::NONE, $noAcceptance->standing);
        self::assertNull($noAcceptance->held);
        self::assertNull($noAcceptance->deadline);
    }

    /** Terms stays standard; the current Privacy revision declares one stricter deletion clause. */
    public function testTheCurrentDocumentsDeclareTheAnalyticsException(): void
    {
        $terms = LegalCatalogResolver::latestRevision(LegalDocument::TERMS);
        foreach (LegalCatalogResolver::compose(LegalDocument::TERMS, $terms->id)->clauses as $clause) {
            self::assertNull($clause->deviation, $clause->standard->key);
        }

        $privacy = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        self::assertCount(1, $privacy->deviations);
        $deviations = [];
        foreach (LegalCatalogResolver::compose(LegalDocument::PRIVACY, $privacy->id)->clauses as $clause) {
            if ($clause->deviation !== null) {
                $deviations[$clause->standard->key] = $clause->deviation->direction;
            }
        }
        self::assertSame([StandardSetCatalog::CLAUSE_DELETION => DeviationDirection::STRICTER], $deviations);
        self::assertTrue(AccessLogPolicy::keepsLog());
    }

    /** The legal deviation discloses what the site records and the analytics that remains. */
    public function testPrivacyTextStatesTheAnalyticsException(): void
    {
        $privacy = LegalCatalogResolver::latestRevision(LegalDocument::PRIVACY);
        self::assertCount(1, $privacy->deviations);
        $catalog = LegalCatalogResolver::compose(LegalDocument::PRIVACY, $privacy->id);
        $clauses = LegalWire::clauses($catalog);
        $declarations = array_column($clauses, null, 'clauseKey');
        $texts = array_column($clauses, 'text', 'clauseKey');
        foreach ([
            'The site collects analytics about every visitor, including guests.',
            'Analytics records event times, browser sessions',
            'Each opening of a connection records the available IP address',
            'the two connections can leave two addresses',
            'HTTP requests handled by Hilos, including requests without a session',
            'method, path, time, duration and response status when available',
            'omits arbitrary request parameters and API request bodies',
            'Recording a request does not create a session or an account',
            'may in the future also retain the available IP address and browser and language details',
            'Analytics may in the future record the source of an arrival on the site through a link',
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
            self::assertStringContainsString($promise, $texts[StandardSetCatalog::CLAUSE_DELETION]);
        }
        self::assertSame(
            'Analytics may record referral sources, requests without a session and setting changes. '
                . 'Account deletion leaves numbered analytics events and network addresses',
            $declarations[StandardSetCatalog::CLAUSE_DELETION]['statement'],
        );

        $olderClauses = LegalWire::clauses(LegalCatalogResolver::compose(LegalDocument::PRIVACY, '2026-11-19'));
        $olderTexts = array_column($olderClauses, 'text', 'clauseKey');
        self::assertNotSame('', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
        self::assertStringNotContainsString('utm_source', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
        self::assertStringNotContainsString('requests without a session', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
        self::assertStringNotContainsString('saved setting change', $olderTexts[StandardSetCatalog::CLAUSE_DELETION]);
        self::assertSame(
            $olderTexts[StandardSetCatalog::CLAUSE_ACCESS_LOG],
            $texts[StandardSetCatalog::CLAUSE_ACCESS_LOG],
        );
    }
}

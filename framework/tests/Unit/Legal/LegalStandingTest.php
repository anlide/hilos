<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Legal;

use Hilos\Database\Entity\Item\LegalAcceptance as EntityLegalAcceptance;
use Hilos\Database\Object\Item\LegalAcceptance as ObjectLegalAcceptance;
use Hilos\Database\View\Item\LegalAcceptance;
use Hilos\Hilos;
use Hilos\Legal\Deviation;
use Hilos\Legal\DeviationDirection;
use Hilos\Legal\LegalAgreementsProjector;
use Hilos\Legal\LegalCatalogProviderInterface;
use Hilos\Legal\LegalCatalogResolver;
use Hilos\Legal\LegalDocument;
use Hilos\Legal\LegalRevision;
use Hilos\Legal\LegalRevisionOrigin;
use Hilos\Legal\LegalSignificance;
use Hilos\Legal\LegalStanding;
use Hilos\Legal\LegalStandingResolver;
use Hilos\Legal\StandardSetCatalog;
use Hilos\Legal\Exception\UnknownRevisionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Acceptance coverage follows declaration order, not acceptance timestamps or publication deadlines. */
final class LegalStandingTest extends TestCase
{
    protected function setUp(): void
    {
        StandingHilos::initBrowser();
    }

    protected function tearDown(): void
    {
        Hilos::initBrowser();
        Hilos::resetBrowser();
        parent::tearDown();
    }

    /** @return iterable<string, array{list<string>, string, LegalStanding, ?string, ?string}> Coverage cases */
    public static function standings(): iterable
    {
        yield 'none' => [[], '2026-09-01', LegalStanding::NONE, null, null];
        yield 'unknown' => [['absent'], '2026-09-01', LegalStanding::NONE, null, null];
        yield 'covered' => [['substantial-two'], '2026-09-01', LegalStanding::COVERED, 'substantial-two', null];
        yield 'editorial keeps coverage' => [['substantial-two'], '2027-01-01', LegalStanding::COVERED, 'substantial-two', null];
        yield 'window' => [['first'], '2026-03-19', LegalStanding::WINDOW, 'first', '2026-03-20'];
        yield 'deadline day' => [['first'], '2026-03-20', LegalStanding::LAPSED, 'first', '2026-03-20'];
        yield 'later publication does not extend deadline' => [['first'], '2026-04-01', LegalStanding::LAPSED, 'first', '2026-03-20'];
        yield 'latest declaration wins over input order' => [
            ['wording', 'first', 'substantial-one', 'absent'], '2027-01-01', LegalStanding::COVERED, 'wording', null,
        ];
        yield 'next substantial deadline' => [['substantial-one'], '2026-03-01', LegalStanding::WINDOW, 'substantial-one', '2026-05-01'];
    }

    /**
     * @param list<string> $accepted Accepted revision keys
     * @param string $today Calendar date
     * @param LegalStanding $expected Expected state
     * @param ?string $held Expected held revision
     * @param ?string $deadline Expected outstanding deadline
     */
    #[DataProvider('standings')]
    public function testStanding(array $accepted, string $today, LegalStanding $expected, ?string $held, ?string $deadline): void
    {
        $state = LegalStandingResolver::standingOf(LegalDocument::TERMS, $accepted, $today);
        self::assertSame(LegalDocument::TERMS, $state->document);
        self::assertSame($expected, $state->standing);
        self::assertSame($held, $state->held?->id);
        self::assertSame($deadline, $state->deadline);
    }

    public function testCurrentPredecessorAndProvenanceFollowDeclarationOrder(): void
    {
        self::assertSame('wording', LegalCatalogResolver::latestRevision(LegalDocument::TERMS)->id);
        self::assertNull(LegalCatalogResolver::predecessor(LegalDocument::TERMS, 'first'));
        self::assertSame('substantial-two', LegalCatalogResolver::predecessor(LegalDocument::TERMS, 'wording')?->id);
        self::assertSame(LegalRevisionOrigin::FIRST, LegalStandingResolver::origin(LegalDocument::TERMS, 'first'));
        self::assertSame(LegalRevisionOrigin::PROJECT, LegalStandingResolver::origin(LegalDocument::TERMS, 'wording'));
        $this->expectException(UnknownRevisionException::class);
        LegalCatalogResolver::predecessor(LegalDocument::TERMS, 'unknown');
    }

    public function testALaterSubstantialRevisionCanCarryTheNearestDeadline(): void
    {
        EarlierDeadlineHilos::initBrowser();
        $state = LegalStandingResolver::standingOf(LegalDocument::TERMS, ['first'], '2026-03-20');
        self::assertSame('2026-03-20', $state->deadline);
        self::assertSame(LegalStanding::LAPSED, $state->standing);
    }

    public function testAnInstallationWithoutDocumentsNeedsNoDatabase(): void
    {
        Hilos::initBrowser();
        self::assertSame(['documents' => []], LegalAgreementsProjector::stateFor(1, '2026-09-27')->toArray());
        self::assertSame(['documents' => []], LegalAgreementsProjector::textsFor(1, '2026-09-27'));
        self::assertSame(['documents' => []], LegalAgreementsProjector::stateFromAcceptances([], '2026-09-27')->toArray());
        self::assertSame(['documents' => []], LegalAgreementsProjector::textsFromAcceptances([], '2026-09-27'));
        self::assertSame(['documents' => []], LegalAgreementsProjector::revisions());
    }

    /** The same acceptance records project against the active catalog and given date for both state and texts. */
    public function testProjectionsFromAcceptancesFollowCurrentCatalogAndDate(): void
    {
        $acceptances = [
            self::acceptance(1, LegalDocument::TERMS, 'gone', 1_767_139_200_000),
            self::acceptance(2, LegalDocument::TERMS, 'first', 1_767_225_600_000),
        ];

        InitialProjectionHilos::initBrowser();
        $initialState = LegalAgreementsProjector::stateFromAcceptances($acceptances, '2026-03-19')->toArray()['documents'];
        $initialTexts = LegalAgreementsProjector::textsFromAcceptances($acceptances, '2026-03-19')['documents'];

        self::assertCount(1, $initialState);
        self::assertSame(LegalDocument::TERMS->value, $initialState[0]['document']);
        self::assertSame('first', $initialState[0]['current']['revisionId']);
        self::assertSame('first', $initialState[0]['held']['revisionId']);
        self::assertSame(1_767_225_600_000, $initialState[0]['acceptedAt']);
        self::assertSame([['revisionId' => 'first', 'acceptedAt' => 1_767_225_600_000]], $initialState[0]['accepted']);
        self::assertSame(LegalStanding::COVERED->value, $initialState[0]['standing']);
        self::assertNull($initialState[0]['deadline']);

        self::assertCount(1, $initialTexts);
        self::assertSame(LegalDocument::TERMS->value, $initialTexts[0]['document']);
        self::assertSame('standard', self::clauseByKey($initialTexts[0]['current'], StandardSetCatalog::CLAUSE_RETENTION)['source']);
        self::assertNull($initialTexts[0]['held']);
        self::assertSame([], $initialTexts[0]['changes']);

        NextRevisionProjectionHilos::initBrowser();
        $stream = static function () use ($acceptances): iterable {
            yield from $acceptances;
        };
        $windowState = LegalAgreementsProjector::stateFromAcceptances($stream(), '2026-03-19')->toArray()['documents'];
        $windowTexts = LegalAgreementsProjector::textsFromAcceptances($stream(), '2026-03-19')['documents'];
        $lapsedState = LegalAgreementsProjector::stateFromAcceptances($acceptances, '2026-03-20')->toArray()['documents'];

        self::assertSame('second', $windowState[0]['current']['revisionId']);
        self::assertSame('first', $windowState[0]['held']['revisionId']);
        self::assertSame(1_767_225_600_000, $windowState[0]['acceptedAt']);
        self::assertSame([['revisionId' => 'first', 'acceptedAt' => 1_767_225_600_000]], $windowState[0]['accepted']);
        self::assertSame(LegalStanding::WINDOW->value, $windowState[0]['standing']);
        self::assertSame('2026-03-20', $windowState[0]['deadline']);

        self::assertSame('deviation', self::clauseByKey($windowTexts[0]['current'], StandardSetCatalog::CLAUSE_RETENTION)['source']);
        self::assertIsArray($windowTexts[0]['held']);
        self::assertSame('standard', self::clauseByKey($windowTexts[0]['held'], StandardSetCatalog::CLAUSE_RETENTION)['source']);
        self::assertSame([StandardSetCatalog::CLAUSE_RETENTION], array_column($windowTexts[0]['changes'], 'clauseKey'));
        self::assertSame('changed', $windowTexts[0]['changes'][0]['kind']);
        self::assertSame('standard', $windowTexts[0]['changes'][0]['before']['source']);
        self::assertSame('deviation', $windowTexts[0]['changes'][0]['after']['source']);

        self::assertSame(LegalStanding::LAPSED->value, $lapsedState[0]['standing']);
        self::assertSame('2026-03-20', $lapsedState[0]['deadline']);
    }

    /**
     * @param int $id Primary key of the acceptance row
     * @param LegalDocument $document Document accepted
     * @param string $revisionId Accepted revision key
     * @param int $acceptedAt Acceptance timestamp in epoch milliseconds
     * @return LegalAcceptance Real View item without a database read
     */
    private static function acceptance(int $id, LegalDocument $document, string $revisionId, int $acceptedAt): LegalAcceptance
    {
        $entity = new EntityLegalAcceptance();
        $entity->id = $id;
        $entity->user_id = 41;
        $entity->document = $document->value;
        $entity->revision_id = $revisionId;
        $entity->accepted_at = $acceptedAt;

        return new LegalAcceptance(ObjectLegalAcceptance::fromEntity($entity));
    }

    /**
     * @param list<array<string, mixed>> $clauses Projected wire clauses
     * @param string $clauseKey Clause key to locate
     * @return array<string, mixed> Matching clause entry
     */
    private static function clauseByKey(array $clauses, string $clauseKey): array
    {
        foreach ($clauses as $clause) {
            if ($clause['clauseKey'] === $clauseKey) {
                return $clause;
            }
        }

        self::fail("Clause {$clauseKey} is absent from the projected text");
    }
}

/** Two substantial deadlines followed by wording only. */
final class StandingCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture revision declarations */
    public static function revisions(): array
    {
        return [LegalDocument::TERMS->value => [
            new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            new LegalRevision(LegalDocument::TERMS, 'substantial-one', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2026-03-20', []),
            new LegalRevision(LegalDocument::TERMS, 'substantial-two', '2026-03-01', 1, LegalSignificance::SUBSTANTIAL, '2026-05-01', []),
            new LegalRevision(LegalDocument::TERMS, 'wording', '2026-04-01', 1, LegalSignificance::EDITORIAL, '2026-04-01', []),
        ]];
    }
}

/** Binds the coverage fixture. */
abstract class StandingHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = StandingCatalog::class;
}

/** Later publication, earlier outstanding deadline. */
final class EarlierDeadlineCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Fixture declarations */
    public static function revisions(): array
    {
        return ['terms' => [
            new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            new LegalRevision(LegalDocument::TERMS, 'second', '2026-02-01', 1, LegalSignificance::SUBSTANTIAL, '2026-05-01', []),
            new LegalRevision(LegalDocument::TERMS, 'third', '2026-03-01', 1, LegalSignificance::SUBSTANTIAL, '2026-03-20', []),
        ]];
    }
}

/** Binds the deadline-order fixture. */
abstract class EarlierDeadlineHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = EarlierDeadlineCatalog::class;
}

/** Single published Terms revision before the next revision is declared. */
final class InitialProjectionCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Initial fixture declarations */
    public static function revisions(): array
    {
        return [LegalDocument::TERMS->value => [
            new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
        ]];
    }
}

/** Binds the initial catalog fixture. */
abstract class InitialProjectionHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = InitialProjectionCatalog::class;
}

/** Adds a subsequent substantial Terms revision with a retention deviation and a deadline. */
final class NextRevisionProjectionCatalog implements LegalCatalogProviderInterface
{
    /** @return array<string, list<LegalRevision>> Next-revision fixture declarations */
    public static function revisions(): array
    {
        return [LegalDocument::TERMS->value => [
            new LegalRevision(LegalDocument::TERMS, 'first', '2026-01-01', 1, LegalSignificance::SUBSTANTIAL, '2026-01-01', []),
            new LegalRevision(LegalDocument::TERMS, 'second', '2026-02-20', 1, LegalSignificance::SUBSTANTIAL, '2026-03-20', [
                new Deviation(
                    StandardSetCatalog::CLAUSE_RETENTION,
                    DeviationDirection::STRICTER,
                    'Project keeps chat records for 30 days',
                    __DIR__ . '/Fixtures/terms/standard.retention.2026-02-20.txt',
                ),
            ]),
        ]];
    }
}

/** Binds the next-revision catalog fixture. */
abstract class NextRevisionProjectionHilos extends Hilos
{
    protected const ?string LEGAL_CATALOG = NextRevisionProjectionCatalog::class;
}

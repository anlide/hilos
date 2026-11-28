<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\I18n;

use Generator;
use Hilos\Constants\EnvConstants;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Source\SourceChangeProvenance;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\DatabaseException;
use Hilos\Database\View\Collection\Languages;
use Hilos\Hilos;
use Hilos\I18n\Library\I18nLibraryAgent;
use Hilos\I18n\TabLanguageReassessment;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosSessionConnections;
use Hilos\Runtime\State\Item\HilosSessionConnection;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Exercises which committed writes start the pass over open tabs, without a database.
 *
 * One guest tab is open. Whether a tick ran the pass is read from the reference: the pass decides that
 * tab's ladder, whose first read of the reference is made to fail with a known exception.
 */
final class TabLanguageReassessmentTest extends TestCase
{
    private ?HilosDbContext $previousDb;
    private ?SignalRouter $previousRouter;
    private ?RtContext $previousRt;
    private string|false $previousDefaultLanguage;
    private I18nLibraryAgent $agent;
    private DatabaseException $failure;

    protected function setUp(): void
    {
        $this->previousDb = Hilos::$db;
        $this->previousRouter = Hilos::$sr;
        $this->previousRt = Hilos::$rt;
        $this->previousDefaultLanguage = getenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=en');
        TabLanguageReassessment::reset();
        $this->agent = new I18nLibraryAgent();
        $this->failure = new DatabaseException('Reference read failed');

        $languages = $this->createStub(Languages::class);
        $languages->method('offsetExists')->willThrowException($this->failure);
        Hilos::$db = $this->createStub(HilosDbContext::class);
        Hilos::$db->method('__get')->willReturnMap([[HilosDbContext::languages, $languages]]);
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = new TabLanguageReassessmentTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$rt->configure();
        Hilos::$rt->bindStateCollectionNames();
    }

    protected function tearDown(): void
    {
        TabLanguageReassessment::reset();
        Hilos::$rt = $this->previousRt;
        Hilos::$sr = $this->previousRouter;
        Hilos::$db = $this->previousDb;
        if ($this->previousDefaultLanguage === false) {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name);
        } else {
            putenv(EnvConstants::HILOS_DEFAULT_LANGUAGE->name . '=' . $this->previousDefaultLanguage);
        }
    }

    /** @return Generator<string, array{SourceChange, SourceChangeProvenance, bool}> Changes and whether they start the pass */
    public static function sourceChanges(): Generator
    {
        foreach ([HilosDbContext::languages, HilosDbContext::locales, HilosDbContext::countries] as $source) {
            yield "local $source" => [SourceChange::dbUpdated($source, '1', []), SourceChangeProvenance::LocalWrite, true];
            yield "remote $source" => [SourceChange::dbUpdated($source, '1', []), SourceChangeProvenance::AppliedRemote, false];
        }

        yield 'language name' => [SourceChange::dbUpdated(HilosDbContext::languageNames, '1', []), SourceChangeProvenance::LocalWrite, false];
        yield 'country name' => [SourceChange::dbUpdated(HilosDbContext::countryNames, '1', []), SourceChangeProvenance::LocalWrite, false];
        yield 'setting' => [SourceChange::dbUpdated(HilosDbContext::settings, '1', []), SourceChangeProvenance::LocalWrite, false];
        yield 'reflow' => [SourceChange::dbUpdated(HilosDbContext::i18nReflows, '1', []), SourceChangeProvenance::LocalWrite, false];
        yield 'runtime' => [SourceChange::rtUpdated(HilosDbContext::languages, '1', []), SourceChangeProvenance::LocalWrite, false];
    }

    /**
     * Two writes before a tick run one pass, and a pass that fails is not repeated on the next tick.
     *
     * @param SourceChange $change Committed source fact
     * @param SourceChangeProvenance $provenance Its origin
     * @param bool $startsPass Whether the next tick decides the open tabs again
     */
    #[DataProvider('sourceChanges')]
    public function testOnlyLocalWritesOfTheThreeTablesStartOnePass(
        SourceChange $change,
        SourceChangeProvenance $provenance,
        bool $startsPass,
    ): void {
        $reassessment = new TabLanguageReassessment();
        $reassessment->onSourceChange($change, $provenance);
        $reassessment->onSourceChange($change, $provenance);

        if ($startsPass) {
            try {
                TabLanguageReassessment::onAgentTick($this->agent);
                self::fail('The pass must read the reference and meet its failure');
            } catch (DatabaseException $caught) {
                self::assertSame($this->failure, $caught);
            }
        } else {
            TabLanguageReassessment::onAgentTick($this->agent);
        }

        TabLanguageReassessment::onAgentTick($this->agent);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testATickWithoutAPendingPassReadsNothingAndSendsNothing(): void
    {
        TabLanguageReassessment::onAgentTick($this->agent);

        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    public function testResetDiscardsAPendingPass(): void
    {
        new TabLanguageReassessment()->onSourceChange(
            SourceChange::dbUpdated(HilosDbContext::languages, '1', []),
            SourceChangeProvenance::LocalWrite,
        );
        TabLanguageReassessment::reset();
        TabLanguageReassessment::onAgentTick($this->agent);

        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }

    /** A pass that moves nobody sends nothing: the default language has no row, and the tab's row keeps none. */
    public function testAPassThatMovesNoTabSendsNothing(): void
    {
        $languages = $this->createStub(Languages::class);
        $languages->method('offsetExists')->willReturn(false);
        Hilos::$db = $this->createStub(HilosDbContext::class);
        Hilos::$db->method('__get')->willReturnMap([[HilosDbContext::languages, $languages]]);
        new TabLanguageReassessment()->onSourceChange(
            SourceChange::dbUpdated(HilosDbContext::countries, '1', []),
            SourceChangeProvenance::LocalWrite,
        );

        TabLanguageReassessment::onAgentTick($this->agent);

        self::assertNull(Hilos::$sr->getNextQueuedSignal());
    }
}

/** Runtime with one open guest tab, whose row keeps no language. */
final class TabLanguageReassessmentTestRtContext extends RtContext
{
    public function configure(): void
    {
        $connections = TabLanguageReassessmentTestConnections::init();
        $connections->add(TabLanguageReassessmentTestConnection::create('accept-tab-language', null, 'aaaabbbbccccddddeeeeffff00002315'));
        $this->_stateCollections[TabLanguageReassessmentTestConnections::RT_COLLECTION] = $connections;
    }
}

/** Session-stage connection collection of the fixture project. */
final class TabLanguageReassessmentTestConnections extends HilosSessionConnections
{
    /** @var string Runtime collection name this fixture mounts under */
    public const string RT_COLLECTION = 'tabLanguageReassessmentTestConnections';

    public const string STATE_CLASS = TabLanguageReassessmentTestConnection::class;
}

/** Session-stage connection row of the fixture project, adding nothing of its own. */
final class TabLanguageReassessmentTestConnection extends HilosSessionConnection
{
    /** @return Generator<int, RtWork, int, void> No project fields */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $row Serialized runtime row
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowWriter $out Segmented destination after both base stages
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /**
     * @param RtRowReader $diff Incoming field changes
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

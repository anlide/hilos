<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Analytics\AnalyticsActionContext;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use PHPUnit\Framework\TestCase;

/** The master's memory and journal records, with no database behind its connection path. */
final class AnalyticsCollectorMasterTest extends TestCase
{
    private const string ACCEPT_KEY = 'master-accept-key';

    /** Installs an empty router and unheld runtime for the collector. */
    protected function setUp(): void
    {
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
    }

    /** Clears the facades written by this case. */
    protected function tearDown(): void
    {
        Hilos::$sr = null;
        Hilos::$rt = null;
        parent::tearDown();
    }

    /** A connection's page and action keys remain coherent through navigation and shutdown. */
    public function testPageChangesActionAndShutdownClosuresTravelAsOneBatch(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, '127.0.0.1');
        $collector->openPageSession(self::ACCEPT_KEY, 'first', ['room' => 1]);
        $collector->openPageSession(self::ACCEPT_KEY, 'second', ['room' => 2]);
        $collector->updatePageSession(self::ACCEPT_KEY, 'second', ['room' => 3]);
        $actionKey = $collector->logUserAction(self::ACCEPT_KEY, 'send', ['body' => 'hi']);
        $this->assertNotNull($actionKey);
        $collector->closeOpenConnections();

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_UPDATE,
            AnalyticsJournalRecord::TYPE_USER_ACTION,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE,
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_CLOSE,
            AnalyticsJournalRecord::TYPE_WS_RUN_END,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame([$records[6]['ts'], $records[6]['ts']], [$records[7]['ts'], $records[8]['ts']]);
        $this->assertSame($records[0]['runKey'], $records[8]['runKey']);
        $this->assertSame($records[3]['key'], $records[5]['pageKey']);
        $this->assertSame($actionKey, $records[5]['key']);
        $this->assertSame($records[3]['key'], $records[6]['key']);
        $this->assertSame('127.0.0.1', $records[0]['ip']);
        $this->assertSame('send', $records[5]['action']);
        $this->assertNull($records[5]['payload']);
        $this->assertNull($collector->logUserAction(self::ACCEPT_KEY, 'send', null));
    }

    /** Every tab of a launch carries its key, and so does its end, sent with no tab left too; the next launch has another. */
    public function testOneLaunchKeyServesEveryTabAndANewLaunchDrawsAnother(): void
    {
        $collector = new AnalyticsCollector();
        $runKey = $collector->wsRunKey();
        $this->assertMatchesRegularExpression(AnalyticsJournalRecord::SESSION_KEY_PATTERN, $runKey);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openWsConnection('second-tab', null);
        $collector->closeWsConnection(self::ACCEPT_KEY);
        $collector->closeWsConnection('second-tab');
        $collector->flush();
        $collector->forgetReplacedDatabase();
        $collector->openWsConnection('tab-after-a-restore', null);
        $collector->closeWsConnection('tab-after-a-restore');
        $collector->flush();
        $openings = array_filter(
            $this->records(),
            static fn(array $record): bool => $record['t'] === AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
        );
        $this->assertSame([$runKey, $runKey, $runKey], array_column($openings, 'runKey'));

        $collector->closeOpenConnections();
        $end = $this->records();
        $this->assertSame([AnalyticsJournalRecord::TYPE_WS_RUN_END], array_column($end, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame($runKey, $end[0]['runKey']);

        $this->assertNotSame($runKey, new AnalyticsCollector()->wsRunKey());
    }

    /** Frames naming another page neither update nor close the connection's current page. */
    public function testOnlyMatchingPageFramesUpdateAndCloseTheSession(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openPageSession(self::ACCEPT_KEY, 'second', ['room' => 2]);
        $collector->flush();
        $opened = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
        ], array_column($opened, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame('second', $opened[1]['page']);

        $collector->updatePageSession(self::ACCEPT_KEY, 'first', ['room' => 1]);
        $collector->closePageSession(self::ACCEPT_KEY, 'first');
        $collector->flush();
        $this->assertSame([], $this->records());

        $collector->logUserAction(self::ACCEPT_KEY, 'send', null);
        $collector->updatePageSession(self::ACCEPT_KEY, 'second', ['room' => 3]);
        $collector->closePageSession(self::ACCEPT_KEY, 'second');
        $collector->logUserAction(self::ACCEPT_KEY, 'send', null);
        $collector->flush();

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_USER_ACTION,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_UPDATE,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE,
            AnalyticsJournalRecord::TYPE_USER_ACTION,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame($opened[1]['key'], $records[0]['pageKey']);
        $this->assertSame($opened[1]['key'], $records[1]['key']);
        $this->assertSame(['room' => 3], $records[1]['params']);
        $this->assertSame($opened[1]['key'], $records[2]['key']);
        $this->assertNull($records[3]['pageKey']);
    }

    /** Each update is laid over the top level of the parameters, takes the next number and says whether anything changed. */
    public function testEveryUpdateRecordsTheWholeParametersAsTheNextViewOfTheOpening(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openPageSession(self::ACCEPT_KEY, 'chat', ['room' => 'a', 'filter' => ['from' => 1, 'to' => 2], 'tags' => ['x', 'y']]);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'b']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'a']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['filter' => ['to' => 2, 'from' => 1]]);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', []);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', null);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['tags' => ['y', 'x']]);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['filter' => ['from' => '1']]);
        $collector->flush();

        $views = array_slice($this->records(), 1);
        $this->assertSame([
            [0, 'open', ['room' => 'a', 'filter' => ['from' => 1, 'to' => 2], 'tags' => ['x', 'y']]],
            [1, 'change', ['room' => 'b', 'filter' => ['from' => 1, 'to' => 2], 'tags' => ['x', 'y']]],
            [2, 'change', ['room' => 'a', 'filter' => ['from' => 1, 'to' => 2], 'tags' => ['x', 'y']]],
            [3, 'repeat', ['room' => 'a', 'filter' => ['to' => 2, 'from' => 1], 'tags' => ['x', 'y']]],
            [4, 'repeat', ['room' => 'a', 'filter' => ['to' => 2, 'from' => 1], 'tags' => ['x', 'y']]],
            [5, 'repeat', ['room' => 'a', 'filter' => ['to' => 2, 'from' => 1], 'tags' => ['x', 'y']]],
            [6, 'change', ['room' => 'a', 'filter' => ['to' => 2, 'from' => 1], 'tags' => ['y', 'x']]],
            [7, 'change', ['room' => 'a', 'filter' => ['from' => '1'], 'tags' => ['y', 'x']]],
        ], array_map(static fn(array $view): array => [$view['viewNo'], $view['pageViewKind'], $view['params']], $views));
        $this->assertSame(array_fill(0, 8, $views[0]['key']), array_column($views, 'key'));
        $this->assertSame(array_fill(0, 8, $views[0]['key']), array_column($views, 'pageOpeningKey'));
    }

    /** An update that carries nothing leaves absent parameters absent and numbered keys as they are. */
    public function testAnEmptyUpdateLeavesTheParametersExactlyAsTheyWere(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openPageSession(self::ACCEPT_KEY, 'main');
        $collector->updatePageSession(self::ACCEPT_KEY, 'main', null);
        $collector->openPageSession(self::ACCEPT_KEY, 'chat', [7 => 'a']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', []);
        $collector->flush();

        $updates = array_values(array_filter(
            $this->records(),
            static fn(array $record): bool => $record['t'] === AnalyticsJournalRecord::TYPE_PAGE_SESSION_UPDATE,
        ));
        $this->assertSame([null, [7 => 'a']], array_column($updates, 'params'));
        $this->assertSame(['repeat', 'repeat'], array_column($updates, 'pageViewKind'));
    }

    /**
     * A subscription that carries an opening on is a page session of its own: only the opening key and
     * the kind come from the browser, and its views are counted from the start.
     */
    public function testAnOpeningKeepsTheViewItWasGivenUnderAFreshPageKeyAndNumbersFromZero(): void
    {
        $openingKey = '0123456789abcdef0123456789abcdef';
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openPageSession(
            self::ACCEPT_KEY, 'chat', ['room' => 'a'], new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Open, 0),
        );
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'b']);
        $collector->openPageSession(
            self::ACCEPT_KEY, 'chat', ['room' => 'b'], new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Repeat, 0),
        );
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'b']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'c']);
        $collector->openPageSession(self::ACCEPT_KEY, 'chat', ['room' => 'c']);
        $collector->flush();

        $records = $this->records();
        [, $first, $firstChange, $close, $second, $repeat, $secondChange, $secondClose, $unnamed] = $records;
        $this->assertCount(9, $records);
        $view = static fn(array $record): array => [$record['key'], $record['pageOpeningKey'], $record['pageViewKind'], $record['viewNo']];
        $this->assertSame([$first['key'], $openingKey, 'open', 0], $view($first));
        $this->assertSame([$first['key'], $openingKey, 'change', 1], $view($firstChange));
        $this->assertSame($first['key'], $close['key']);
        $this->assertSame([$second['key'], $openingKey, 'repeat', 0], $view($second));
        $this->assertSame([$second['key'], $openingKey, 'repeat', 1], $view($repeat));
        $this->assertSame([$second['key'], $openingKey, 'change', 2], $view($secondChange));
        $this->assertSame($second['key'], $secondClose['key']);
        $this->assertSame([$unnamed['key'], $unnamed['key'], 'open', 0], $view($unnamed));
        $this->assertCount(4, array_unique([$openingKey, $first['key'], $second['key'], $unnamed['key']]));
    }

    /** An update of a page that is not open changes neither the parameters nor the count of the one that is. */
    public function testAnUpdateOfAForeignOrClosedPageTakesNoNumber(): void
    {
        $collector = new AnalyticsCollector();
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'unknown connection']);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openPageSession(self::ACCEPT_KEY, 'chat', ['room' => 'a']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'feed', ['tab' => 'foreign']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'b']);
        $collector->closePageSession(self::ACCEPT_KEY, 'chat');
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'c']);
        $collector->flush();

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_OPEN,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_UPDATE,
            AnalyticsJournalRecord::TYPE_PAGE_SESSION_CLOSE,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertSame([['room' => 'b'], 'change', 1], [$records[2]['params'], $records[2]['pageViewKind'], $records[2]['viewNo']]);
    }

    /** A parked request has no active cause until its synchronous handler is running. */
    public function testOnlySynchronousCapturesPutKeysInSignalMeta(): void
    {
        $collector = new AnalyticsCollector();
        $request = $collector->startApiRequest(null, 'GET', '/health', null, null, null, null);
        $this->assertSame([], $collector->captureSignalMeta());
        $collector->startApiRequestCapture($request);
        $this->assertSame([AnalyticsCollector::META_API_REQUEST_KEY => $request->key], $collector->captureSignalMeta());
        $collector->clearApiRequestCapture();
        $this->assertSame([], $collector->captureSignalMeta());
        $collector->finishApiRequest($request, 200, 12);
        $collector->flush();

        $records = $this->records();
        $this->assertCount(1, $records);
        $this->assertSame($request->key, $records[0]['key']);
        $this->assertSame(200, $records[0]['status']);
        $this->assertSame(12, $records[0]['durationMs']);
    }

    /** The master shares context only during its keyed capture of the inbound action. */
    public function testActionContextTravelsWithTheActiveActionKey(): void
    {
        $collector = new AnalyticsCollector();
        $key = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $context = new AnalyticsActionContext(17, 29, 1767225600123);

        $collector->startUserActionCapture($key, $context);
        $meta = $collector->captureSignalMeta();
        self::assertSame([AnalyticsCollector::META_USER_ACTION_KEY => $key] + $context->toMeta(), $meta);

        $source = new SignalSource(SignalSource::WEBSOCKET);
        $type = new SignalType(SignalTypeConstants::ACTION);
        $name = new SignalName('send');
        $data = new SignalData();
        $keyOnly = [AnalyticsCollector::META_USER_ACTION_KEY => $key];
        self::assertEquals($context, $collector->getSignalActionContext(new SignalDTO($source, $type, $name, $data, $meta)));
        self::assertNull($collector->getSignalActionContext(new SignalDTO($source, $type, $name, $data, $context->toMeta())));
        self::assertNull($collector->getSignalActionContext(new SignalDTO($source, $type, $name, $data, $keyOnly)));
        self::assertNull($collector->getSignalActionContext(new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'chat'), new SignalType(SignalTypeConstants::AGENT_SIGNAL), $name, $data, $meta,
        )));

        $collector->clearUserActionCapture();
        self::assertSame([], $collector->captureSignalMeta());
        $collector->startUserActionCapture(null, $context);
        self::assertSame([], $collector->captureSignalMeta());
        $collector->startUserActionCapture($key);
        self::assertSame($keyOnly, $collector->captureSignalMeta());
    }

    /** A number or malformed string from an older signal envelope is no cause key. */
    public function testOnlyAValidHexKeyIsReadFromSignalMeta(): void
    {
        $collector = new AnalyticsCollector();
        $valid = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $signal = new SignalDTO(
            new SignalSource(SignalSource::AGENT, 'chat'),
            new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName('message'),
            new SignalData(),
            [AnalyticsCollector::META_API_REQUEST_KEY => 42, AnalyticsCollector::META_USER_ACTION_KEY => $valid],
        );
        $this->assertNull($collector->getSignalMetaKey($signal, AnalyticsCollector::META_API_REQUEST_KEY));
        $this->assertSame($valid, $collector->getSignalMetaKey($signal, AnalyticsCollector::META_USER_ACTION_KEY));
    }

    /** The freeze discards records but preserves memory until a database replacement. */
    public function testFreezeKeepsTheConnectionMapAndRestoreForgetsIt(): void
    {
        $collector = new AnalyticsCollector();
        $entry = AnalyticsBrowserEntry::fromBrowser(null, '0123456789abcdef0123456789abcdef');
        $this->assertNotNull($entry);
        Hilos::$rt = $this->frozenContext();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $entry);
        $collector->flush();
        $this->assertSame([], $this->records());

        Hilos::$rt = null;
        $collector->logBrowserEntry(self::ACCEPT_KEY, $entry);
        $this->assertNotNull($collector->logUserAction(self::ACCEPT_KEY, 'send', null));
        $collector->flush();
        $this->assertSame([AnalyticsJournalRecord::TYPE_BROWSER_ENTRY, AnalyticsJournalRecord::TYPE_USER_ACTION],
            array_column($this->records(expectedRestoreLosses: 2), AnalyticsJournalRecord::KEY_TYPE));

        $collector->forgetReplacedDatabase();
        $collector->logBrowserEntry(self::ACCEPT_KEY, $entry);
        $this->assertNull($collector->logUserAction(self::ACCEPT_KEY, 'send', null));
        $collector->flush();
        $this->assertSame([], $this->records());
    }

    /** Updates lost to the freeze are counted as lost, and the page is remembered as they left it. */
    public function testTheFreezeLosesRecordsButThePageKeepsUpWithItsFrames(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->openPageSession(self::ACCEPT_KEY, 'chat', ['room' => 'a']);
        $collector->flush();
        $opening = $this->records()[1];

        Hilos::$rt = $this->frozenContext();
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['tab' => 'files']);
        $collector->flush();
        $this->assertSame([], $this->records());

        Hilos::$rt = null;
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['tab' => 'files']);
        $collector->updatePageSession(self::ACCEPT_KEY, 'chat', ['room' => 'b']);
        $collector->flush();

        $this->assertSame([
            [$opening['key'], ['room' => 'a', 'tab' => 'files'], 'repeat', 2],
            [$opening['key'], ['room' => 'b', 'tab' => 'files'], 'change', 3],
        ], array_map(
            static fn(array $record): array => [$record['key'], $record['params'], $record['pageViewKind'], $record['viewNo']],
            $this->records(expectedRestoreLosses: 1),
        ));
    }

    public function testBrowserEntryRequiresAnOpenConnectionButNoPage(): void
    {
        $collector = new AnalyticsCollector();
        $entry = AnalyticsBrowserEntry::fromBrowser(null, '0123456789abcdef0123456789abcdef', utmMedium: 'email');
        $this->assertNotNull($entry);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $entry);
        $collector->openWsConnection(self::ACCEPT_KEY, null);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $entry);
        $collector->closeWsConnection(self::ACCEPT_KEY);
        $collector->logBrowserEntry(self::ACCEPT_KEY, $entry);
        $collector->flush();

        $records = $this->records();
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN,
            AnalyticsJournalRecord::TYPE_BROWSER_ENTRY,
            AnalyticsJournalRecord::TYPE_WS_CONNECTION_CLOSE,
        ], array_column($records, AnalyticsJournalRecord::KEY_TYPE));
        $this->assertIsInt($records[1]['ts']);
        $this->assertSame([
            't' => 'browser_entry', 'entryKey' => $entry->entryKey, 'acceptKey' => self::ACCEPT_KEY, 'ts' => $records[1]['ts'],
            'referrerDomain' => null, 'utmSource' => null, 'utmMedium' => 'email', 'utmCampaign' => null,
            'utmTerm' => null, 'utmContent' => null,
        ], $records[1]);
    }

    /** @return RtContext Runtime of a node whose protected-mode freeze is active */
    private function frozenContext(): RtContext
    {
        $context = new AnalyticsCollectorMasterTestRtContext();
        $context->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow([
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE,
            ProtectedModeRuntime::passHashes => [],
            ProtectedModeRuntime::admittedSessionTokenHashes => [],
            ProtectedModeRuntime::circleSessionTokenHashes => [],
            ProtectedModeRuntime::circleNamedCount => 0,
            ProtectedModeRuntime::circlePhotographed => false,
            ProtectedModeRuntime::enteredFromBrowser => false,
        ]));

        return $context;
    }

    /**
     * @param int $expectedRestoreLosses Refused or discarded events reported by the batch
     * @return list<array<string, mixed>> Records sent to the node's journal agent
     */
    private function records(int $expectedRestoreLosses = 0): array
    {
        $records = [];
        $restoreLosses = 0;
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $signal->signalName->getName());
            $this->assertInstanceOf(AgentSignalData::class, $signal->data);
            $batch = $signal->data->data;
            $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
            foreach ($batch->losses as $loss) {
                $this->assertSame(AnalyticsLossReason::RESTORE, $loss->reason);
                $restoreLosses += $loss->events;
            }
            foreach ($batch->lines as $line) {
                $records[] = (array)json_decode($line, true);
            }
        }
        $this->assertSame($expectedRestoreLosses, $restoreLosses);
        return $records;
    }
}

/** A context with only the framework protected-mode row for this collector test. */
final class AnalyticsCollectorMasterTestRtContext extends RtContext
{
    /** No project state is needed by this test. */
    public function configure(): void
    {
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Analytics;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalOutbox;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsLossReason;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Exception\InvalidArgumentException;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Hilos;
use Hilos\Runtime\RtSyncApplicator;
use Hilos\Runtime\RtSnapshot;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\TableLagRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Runtime\View\Item\RtItem;
use Hilos\Runtime\View\Collection\RtCollection;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The source half of the analytics journal (HIL-1154): what a worker's collector hands the journal
 * agent of its node, and when.
 */
final class AnalyticsJournalOutboxTest extends TestCase
{
    private const int T0 = 1_800_000_000_000;

    private const string AGENT_TYPE = 'hil_1154_agent';

    private const int WORKER_INDEX = 2;

    private const string USER_ACTION_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string API_REQUEST_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private ?AnalyticsCollector $previousCollector = null;

    protected function setUp(): void
    {
        $this->previousCollector = Hilos::$ac;
        Hilos::$ac = null;
        Hilos::$sr = new SignalRouter();
        Hilos::$rt = null;
    }

    protected function tearDown(): void
    {
        Hilos::$sr = null;
        Hilos::$rt = null;
        Hilos::$ac = $this->previousCollector;
        RtTruthSourceRegistry::unregisterDaemon(ProtectedModeRuntime::RT_ITEM);

        parent::tearDown();
    }

    public function testOversizedPayloadIsRemovedAndOversizedRecordIsDropped(): void
    {
        $payload = ['body' => str_repeat('x', AnalyticsJournalRecord::MAX_LINE_BYTES)];
        $record = AnalyticsJournalRecord::agentSystemSignal('agent', 'event', $payload, self::T0);
        $line = AnalyticsJournalRecord::encode($record);
        $this->assertNotNull($line);
        $this->assertNull(json_decode($line, true)[AnalyticsJournalRecord::KEY_PAYLOAD]);

        $tooLong = AnalyticsJournalRecord::workerSystemSignal('worker', str_repeat('x', AnalyticsJournalRecord::MAX_LINE_BYTES), null, self::T0);
        $this->assertNull(AnalyticsJournalRecord::encode($tooLong));

        $outbox = new AnalyticsJournalOutbox(self::T0);
        $outbox->add($record, [], self::T0, self::T0);
        $outbox->add($tooLong, [], self::T0 + 1, self::T0 + 1);
        $outbox->flush(self::T0 + 2);
        $frame = $this->frames()[0];
        $this->assertSame(1, $frame->events);
        $this->assertCount(1, $frame->lines);
        $this->assertSame([
            ['reason' => AnalyticsLossReason::PAYLOAD_DROPPED->value, 'events' => 1, 'fromTs' => self::T0, 'toTs' => self::T0],
            ['reason' => AnalyticsLossReason::RECORD_DROPPED->value, 'events' => 1, 'fromTs' => self::T0 + 1, 'toTs' => self::T0 + 1],
        ], array_map(static fn($loss): array => $loss->toArray(), $frame->losses));
    }

    public function testLossCountsSurviveClearingLinesAndLeaveInAnEmptyBatch(): void
    {
        $outbox = new AnalyticsJournalOutbox(self::T0);
        $outbox->add(AnalyticsJournalRecord::browserSessionRename('a', 'b', self::T0), [], self::T0, self::T0);
        $outbox->countLoss(AnalyticsLossReason::RESTORE, 2, self::T0, self::T0 + 1);
        $this->assertSame(1, $outbox->clear());
        $outbox->countLoss(AnalyticsLossReason::RESTORE, 1, self::T0 + 2, self::T0 + 2);
        $outbox->flush(self::T0 + 3);

        $frame = $this->frames()[0];
        $this->assertSame([], $frame->lines);
        $this->assertSame(0, $frame->events);
        $this->assertSame(['reason' => 'restore', 'events' => 3, 'fromTs' => self::T0, 'toTs' => self::T0 + 2], $frame->losses[0]->toArray());
    }

    /**
     * Every method a worker calls builds its record by the catalog, key for key.
     */
    public function testEveryWorkerMethodBuildsItsRecordByTheCatalog(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, true);
        $collector->openAgentSession(self::AGENT_TYPE, '4');
        $collector->logAgentUserAction(self::AGENT_TYPE, '4', self::USER_ACTION_KEY, 'hil_1154_action', ['a' => 1]);
        $collector->logAgentSystemSignal(self::AGENT_TYPE, '4', 'hil_1154_system', ['b' => 2]);
        $collector->logAgentCronSignal(self::AGENT_TYPE, '4', 'hil_1154_cron', null);
        $collector->logWorkerSystemSignal('hil_1154_worker', ['c' => 3]);
        $collector->logApiAgentAction(self::API_REQUEST_KEY, self::AGENT_TYPE, '4', 'hil_1154_api', ['d' => 4]);
        $collector->attachWsConnectionToBrowserSession('ak', 'token-a', 'UA', 'en');
        $collector->identifyBrowserSessionUser('token-a', 42);
        $collector->logActionActor(new AnalyticsActionActor(self::USER_ACTION_KEY, AnalyticsActionActorKind::Takeover, 42, 7, self::T0));
        $collector->closeAgentSession(self::AGENT_TYPE, '4');
        $collector->closeWorkerSession();
        // Last, because a rename sends the batch at once.
        $collector->renameBrowserSession('token-a', 'token-b');

        $records = $this->batches()[0];
        $this->assertSame([
            [AnalyticsJournalRecord::TYPE_WORKER_SESSION, ['t', 'key', 'workerIndex', 'monopolistic', 'startedTs']],
            [AnalyticsJournalRecord::TYPE_AGENT_SESSION, ['t', 'key', 'workerKey', 'agentType', 'agentIndex', 'startedTs']],
            [AnalyticsJournalRecord::TYPE_AGENT_USER_ACTION, ['t', 'agentKey', 'userActionKey', 'signal', 'payload', 'ts']],
            [AnalyticsJournalRecord::TYPE_AGENT_SYSTEM_SIGNAL, ['t', 'agentKey', 'signal', 'payload', 'ts']],
            [AnalyticsJournalRecord::TYPE_AGENT_CRON_SIGNAL, ['t', 'agentKey', 'cron', 'payload', 'ts']],
            [AnalyticsJournalRecord::TYPE_WORKER_SYSTEM_SIGNAL, ['t', 'workerKey', 'signal', 'payload', 'ts']],
            [AnalyticsJournalRecord::TYPE_API_AGENT_ACTION, ['t', 'apiRequestKey', 'agentKey', 'signal', 'payload', 'ts']],
            [AnalyticsJournalRecord::TYPE_WS_CONNECTION_ATTACH, ['t', 'acceptKey', 'sessionToken', 'userAgent', 'acceptLanguage', 'ts']],
            [AnalyticsJournalRecord::TYPE_BROWSER_SESSION_IDENTITY, ['t', 'sessionToken', 'identityType', 'identityValue', 'ts']],
            [AnalyticsJournalRecord::TYPE_ACTION_ACTOR, ['t', 'actionKey', 'actorKind', 'userId', 'subjectUserId', 'ts']],
            [AnalyticsJournalRecord::TYPE_AGENT_SESSION_STOP, ['t', 'key', 'ts']],
            [AnalyticsJournalRecord::TYPE_WORKER_SESSION_STOP, ['t', 'key', 'ts']],
            [AnalyticsJournalRecord::TYPE_BROWSER_SESSION_RENAME, ['t', 'oldToken', 'newToken', 'ts']],
        ], array_map(static fn(array $record): array => [$record['t'], array_keys($record)], $records));

        [$worker, $agent, $userAction, $system] = $records;
        $this->assertMatchesRegularExpression(AnalyticsJournalRecord::SESSION_KEY_PATTERN, $worker['key']);
        $this->assertSame([self::WORKER_INDEX, true], [$worker['workerIndex'], $worker['monopolistic']]);
        $this->assertSame([$worker['key'], self::AGENT_TYPE, '4'], [$agent['workerKey'], $agent['agentType'], $agent['agentIndex']]);
        $this->assertSame([$agent['key'], self::USER_ACTION_KEY], [$userAction['agentKey'], $userAction['userActionKey']]);
        // The source discards bodies before they reach the journal, regardless of action name.
        $this->assertNull($userAction['payload']);
        $this->assertNull($system['payload']);
        $this->assertNull($records[4]['payload']);
        $this->assertNull($records[5]['payload']);
        $this->assertNull($records[6]['payload']);
        $this->assertSame(self::API_REQUEST_KEY, $records[6]['apiRequestKey']);
        $this->assertSame(['user_id', '42'], [$records[8]['identityType'], $records[8]['identityValue']]);
        $this->assertSame(
            [AnalyticsJournalRecord::TYPE_ACTION_ACTOR, self::USER_ACTION_KEY, AnalyticsActionActorKind::Takeover->value, 42, 7, self::T0],
            array_values($records[9]),
        );
        $this->assertSame([$agent['key'], $worker['key']], [$records[10]['key'], $records[11]['key']]);
    }

    /** Authenticated events have the exact wire keys and carry no action body. */
    public function testPersonEventIsWrittenWithoutActionBody(): void
    {
        $collector = new AnalyticsCollector();
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, '127.0.0.1', self::T0,
        ));
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, '127.0.0.1', self::T0, self::USER_ACTION_KEY,
        ));
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::SIGN_IN, null, null, null, '127.0.0.1', self::T0, self::USER_ACTION_KEY,
        ));
        $collector->flush();

        $event = [
            't' => AnalyticsJournalRecord::TYPE_PERSON_EVENT, 'sessionToken' => 'token', 'userId' => 42, 'subjectUserId' => null,
            'sessionId' => 7, 'eventKind' => AnalyticsPersonEvent::ACTION, 'action' => 'send', 'page' => null, 'params' => null,
            'ip' => '127.0.0.1', 'ts' => self::T0,
        ];
        $this->assertSame([
            $event,
            [...$event, 'actionKey' => self::USER_ACTION_KEY],
            [...$event, 'eventKind' => AnalyticsPersonEvent::SIGN_IN, 'action' => null],
        ], $this->batches()[0]);
    }

    /** Request body parameters are gone before a journal line is built. */
    public function testApiRequestOmitsBodyParameters(): void
    {
        $collector = new AnalyticsCollector();
        $request = $collector->startApiRequest(null, 'POST', '/submit', ['password' => 'secret'], null, null, null);
        $collector->finishApiRequest($request, 200, 5);
        $collector->flush();

        $record = $this->batches()[0][0];
        $this->assertSame(AnalyticsJournalRecord::TYPE_API_REQUEST, $record['t']);
        $this->assertSame('/submit', $record['path']);
        $this->assertNull($record['params']);
    }

    /** Only a request that names no session carries the client address; the browser and languages always travel. */
    public function testApiRequestCarriesTheClientAddressOnlyWithoutAToken(): void
    {
        $collector = new AnalyticsCollector();
        foreach ([null, '', 'token'] as $token) {
            $request = $collector->startApiRequest($token, 'GET', '/feed', null, 'UA/1.0', 'en', '203.0.113.7');
            $collector->finishApiRequest($request, 200, 5);
        }
        $collector->flush();

        $records = $this->batches()[0];
        $this->assertSame([
            't', 'key', 'sessionToken', 'method', 'path', 'params', 'userAgent', 'acceptLanguage', 'ip',
            'startedTs', 'status', 'durationMs', 'ts',
        ], array_keys($records[0]));
        $this->assertSame([null, null, 'token'], array_column($records, 'sessionToken'));
        $this->assertSame(['203.0.113.7', '203.0.113.7', null], array_column($records, 'ip'));
        $this->assertSame(['UA/1.0', 'UA/1.0', 'UA/1.0'], array_column($records, 'userAgent'));
        $this->assertSame(['en', 'en', 'en'], array_column($records, 'acceptLanguage'));
    }

    /**
     * A batch stands on its own: the second one names the same sessions again, ahead of its records.
     */
    public function testEveryBatchOpensWithTheDescriptionsOfTheSessionsItNames(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->openAgentSession(self::AGENT_TYPE, null);
        $collector->flush();
        $collector->logAgentSystemSignal(self::AGENT_TYPE, null, 'hil_1154_system', null);
        $collector->flush();
        $collector->renameBrowserSession('token-a', 'token-b');
        $collector->flush();

        $this->assertSame([
            [AnalyticsJournalRecord::TYPE_WORKER_SESSION, AnalyticsJournalRecord::TYPE_AGENT_SESSION],
            [
                AnalyticsJournalRecord::TYPE_WORKER_SESSION,
                AnalyticsJournalRecord::TYPE_AGENT_SESSION,
                AnalyticsJournalRecord::TYPE_AGENT_SYSTEM_SIGNAL,
            ],
            [AnalyticsJournalRecord::TYPE_BROWSER_SESSION_RENAME],
        ], array_map(
            static fn(array $batch): array => array_map(static fn(array $record): string => $record['t'], $batch),
            $this->batches(),
        ));
    }

    /**
     * A rename leaves at once: a reconnect served by another worker records the new token next,
     * and the rename must reach the journal ahead of it.
     */
    public function testARenameLeavesWithoutWaitingForTheSecond(): void
    {
        $collector = new AnalyticsCollector();
        $collector->renameBrowserSession('token-a', 'token-b');

        $this->assertSame([[AnalyticsJournalRecord::TYPE_BROWSER_SESSION_RENAME]], array_map(
            static fn(array $batch): array => array_column($batch, 't'),
            $this->batches(),
        ));
    }

    /**
     * Identity boundary events leave at once, including right after a browser-session rename resets the interval.
     *
     * @param string $eventKind Identity boundary event kind
     * @param ?int $subjectUserId Subject account under takeover, or null
     * @param bool $afterRename Whether a browser-session rename already flushed and reset the interval
     */
    #[DataProvider('identityBoundaryEvents')]
    public function testIdentityBoundaryPersonEventsFlushWithoutWaitingForTheSecond(
        string $eventKind,
        ?int $subjectUserId,
        bool $afterRename,
    ): void {
        $collector = new AnalyticsCollector();
        $token = 'token-after';
        if ($afterRename) {
            $collector->renameBrowserSession('token-before', $token);
            $this->assertSame([[AnalyticsJournalRecord::TYPE_BROWSER_SESSION_RENAME]], array_map(
                static fn(array $batch): array => array_column($batch, 't'),
                $this->batches(),
            ));
        }

        $collector->logPersonEvent(new AnalyticsPersonEvent(
            $token, 42, $subjectUserId, 7, $eventKind, null, null, null, '127.0.0.1', self::T0,
        ));

        $batches = $this->batches();
        $this->assertCount(1, $batches);
        $this->assertCount(1, $batches[0]);
        $record = $batches[0][0];
        $this->assertSame(AnalyticsJournalRecord::TYPE_PERSON_EVENT, $record['t']);
        $this->assertSame($eventKind, $record['eventKind']);
        $this->assertSame(42, $record['userId']);
        $this->assertSame($subjectUserId, $record['subjectUserId']);
        $this->assertSame($token, $record['sessionToken']);
    }

    /** @return iterable<string, array{string, ?int, bool}> Identity boundary events with optional takeover subject and prior rename */
    public static function identityBoundaryEvents(): iterable
    {
        yield 'sign_in' => [AnalyticsPersonEvent::SIGN_IN, null, false];
        yield 'sign_out' => [AnalyticsPersonEvent::SIGN_OUT, null, false];
        yield 'takeover_start' => [AnalyticsPersonEvent::TAKEOVER_START, 99, false];
        yield 'takeover_stop' => [AnalyticsPersonEvent::TAKEOVER_STOP, 99, false];
        yield 'sign_in after rename' => [AnalyticsPersonEvent::SIGN_IN, null, true];
        yield 'sign_out after rename' => [AnalyticsPersonEvent::SIGN_OUT, null, true];
        yield 'takeover_start after rename' => [AnalyticsPersonEvent::TAKEOVER_START, 99, true];
        yield 'takeover_stop after rename' => [AnalyticsPersonEvent::TAKEOVER_STOP, 99, true];
    }

    /**
     * Ordinary person events stay buffered until flush, and non-positive actors neither record nor flush.
     */
    public function testOrdinaryPersonEventsStayInTheOutboxUntilFlush(): void
    {
        $collector = new AnalyticsCollector();
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::PAGE_OPEN, null, 'home', ['tab' => 'main'], '127.0.0.1', self::T0,
        ));
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::PAGE_UPDATE, null, 'home', ['tab' => 'details'], '127.0.0.1', self::T0 + 1,
        ));
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::ACTION, 'send', null, null, '127.0.0.1', self::T0 + 2, self::USER_ACTION_KEY,
        ));
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 0, null, 7, AnalyticsPersonEvent::SIGN_OUT, null, null, null, '127.0.0.1', self::T0 + 3,
        ));
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', -1, null, 7, AnalyticsPersonEvent::SIGN_OUT, null, null, null, '127.0.0.1', self::T0 + 4,
        ));

        $this->assertSame([], $this->batches());

        $collector->flush();
        $batches = $this->batches();
        $this->assertCount(1, $batches);
        $this->assertSame([
            AnalyticsPersonEvent::PAGE_OPEN,
            AnalyticsPersonEvent::PAGE_UPDATE,
            AnalyticsPersonEvent::ACTION,
        ], array_column($batches[0], 'eventKind'));
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_PERSON_EVENT,
            AnalyticsJournalRecord::TYPE_PERSON_EVENT,
            AnalyticsJournalRecord::TYPE_PERSON_EVENT,
        ], array_column($batches[0], 't'));
    }

    /**
     * Under the freeze an identity boundary event queues no frame and counts one restore loss.
     */
    public function testIdentityBoundaryPersonEventUnderFreezeCountsSingleRestoreLossWithoutFlushing(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVE);
        $collector = new AnalyticsCollector();
        $collector->logPersonEvent(new AnalyticsPersonEvent(
            'token', 42, null, 7, AnalyticsPersonEvent::SIGN_OUT, null, null, null, '127.0.0.1', self::T0,
        ));

        $this->assertSame([], $this->frames());

        $this->freeze(ProtectedModeRuntime::PHASE_VERIFYING);
        $collector->flush();

        $frames = $this->frames();
        $this->assertCount(1, $frames);
        $this->assertSame([], $frames[0]->lines);
        $this->assertSame(0, $frames[0]->events);
        $this->assertCount(1, $frames[0]->losses);
        $this->assertSame(AnalyticsLossReason::RESTORE, $frames[0]->losses[0]->reason);
        $this->assertSame(1, $frames[0]->losses[0]->events);
    }

    /**
     * @throws InvalidArgumentException When a batch cannot be named
     */
    public function testABatchLeavesOnceASecond(): void
    {
        $outbox = new AnalyticsJournalOutbox(self::T0);
        $outbox->add(AnalyticsJournalRecord::browserSessionRename('a', 'b', self::T0), [], self::T0, self::T0);

        $this->assertFalse($outbox->isFlushDue(self::T0 + AnalyticsJournalOutbox::FLUSH_INTERVAL_MS - 1));
        $this->assertTrue($outbox->isFlushDue(self::T0 + AnalyticsJournalOutbox::FLUSH_INTERVAL_MS));
        $this->assertTrue($outbox->isFlushDue(self::T0 + AnalyticsJournalOutbox::FLUSH_INTERVAL_MS));
        $this->assertSame([], $this->batches());
        $outbox->flushIfDue(self::T0 + AnalyticsJournalOutbox::FLUSH_INTERVAL_MS - 1);
        $this->assertSame([], $this->batches());

        $outbox->flushIfDue(self::T0 + AnalyticsJournalOutbox::FLUSH_INTERVAL_MS);
        $this->assertCount(1, $this->batches());
        $this->assertFalse($outbox->isFlushDue(self::T0 + 2 * AnalyticsJournalOutbox::FLUSH_INTERVAL_MS - 1));

        $outbox->flushIfDue(self::T0 + 2 * AnalyticsJournalOutbox::FLUSH_INTERVAL_MS);
        $this->assertSame([], $this->batches());
    }

    /**
     * @throws InvalidArgumentException When a batch cannot be named
     */
    public function testABatchLeavesAtSixtyFourKibibytesWithoutWaitingForTheSecond(): void
    {
        $outbox = new AnalyticsJournalOutbox(self::T0);
        $token = str_repeat('t', 1000);

        $added = 0;
        $signal = null;
        while ($signal === null) {
            $outbox->add(AnalyticsJournalRecord::browserSessionRename($token, $token, self::T0), [], self::T0, self::T0);
            $added++;
            $signal = Hilos::$sr?->getNextQueuedSignal();
        }

        $this->assertInstanceOf(AgentSignalData::class, $signal->data);
        $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $signal->data->data);
        $lines = $signal->data->data->lines;
        $this->assertCount($added, $lines);
        $this->assertGreaterThanOrEqual(AnalyticsJournalOutbox::FLUSH_BYTES, strlen(implode('', $lines)));
        $this->assertLessThan(AnalyticsJournalOutbox::FLUSH_BYTES, strlen(implode('', array_slice($lines, 1))));
    }

    public function testUnderTheFreezeNothingIsRecordedAndTheGatheredBatchIsThrownAway(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal('hil_1154_before', null);

        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVATING);
        $collector->logWorkerSystemSignal('hil_1154_under', null);
        $collector->flush();
        $this->assertSame([], $this->batches());

        $this->freeze(ProtectedModeRuntime::PHASE_VERIFYING);
        $collector->logWorkerSystemSignal('hil_1154_after', null);
        $collector->flush();
        $frames = $this->frames();
        $this->assertCount(1, $frames);
        $this->assertSame(1, $frames[0]->events);
        $this->assertSame(['reason' => 'restore', 'events' => 2], [
            'reason' => $frames[0]->losses[0]->reason->value,
            'events' => $frames[0]->losses[0]->events,
        ]);
        $records = array_map(static fn(string $line): array => (array)json_decode($line, true), $frames[0]->lines);
        $this->assertSame(
            [AnalyticsJournalRecord::TYPE_WORKER_SESSION, AnalyticsJournalRecord::TYPE_WORKER_SYSTEM_SIGNAL],
            array_column($records, 't'),
        );
        $this->assertSame('hil_1154_after', $records[1]['signal']);
    }

    public function testAStopUnderTheFreezeLeavesAfterItWithItsOwnMoment(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->openAgentSession(self::AGENT_TYPE, null);
        $collector->flush();
        $this->batches();
        $collector->logWorkerSystemSignal('hil_1157_pending', null);

        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVE);
        $before = (int)floor(microtime(true) * 1000);
        $collector->closeAgentSession(self::AGENT_TYPE, null);
        $after = (int)floor(microtime(true) * 1000);
        $collector->flush();
        $this->assertSame([], $this->batches());

        $this->setLastFlush($collector, PHP_INT_MAX);
        Hilos::$ac = $collector;
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        Hilos::$sr = new SignalRouter();
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
        Hilos::$sr = new SignalRouter();
        $collector->tick();
        $this->assertSame([], (new ReflectionProperty(AnalyticsCollector::class, 'heldStops'))->getValue($collector));
        $this->assertSame([], $this->frames());
        $this->setLastFlush($collector, 0);
        $collector->tick();

        $frames = $this->frames();
        $this->assertCount(1, $frames);
        $this->assertSame(1, $frames[0]->events);
        $this->assertSame(1, $frames[0]->losses[0]->events);
        $this->assertSame(AnalyticsLossReason::RESTORE, $frames[0]->losses[0]->reason);
        $batches = [array_map(static fn(string $line): array => (array)json_decode($line, true), $frames[0]->lines)];
        $this->assertSame([
            AnalyticsJournalRecord::TYPE_WORKER_SESSION,
            AnalyticsJournalRecord::TYPE_AGENT_SESSION,
            AnalyticsJournalRecord::TYPE_AGENT_SESSION_STOP,
        ], array_column($batches[0], 't'));
        $this->assertGreaterThanOrEqual($before, $batches[0][2]['ts']);
        $this->assertLessThanOrEqual($after, $batches[0][2]['ts']);
    }

    public function testIdleTicksReadTheFreezeOnlyAtTheOutboxDeadline(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        $collector = new AnalyticsCollector();
        $this->setLastFlush($collector, PHP_INT_MAX);
        $collector->tick();
        $this->assertSame(1, Hilos::$rt->protectedModeReads);
        $collector->tick();
        $collector->tick();
        $this->assertSame(1, Hilos::$rt->protectedModeReads);

        $this->setLastFlush($collector, 0);
        $collector->tick();
        $this->assertSame(2, Hilos::$rt->protectedModeReads);
        $collector->tick();
        $this->assertSame(2, Hilos::$rt->protectedModeReads);
    }

    public function testRecordFlushAndShutdownAlwaysReadTheFreezeBetweenDeadlines(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVE);
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $this->setLastFlush($collector, PHP_INT_MAX);
        $reads = Hilos::$rt->protectedModeReads;
        $collector->logWorkerSystemSignal('frozen', null);
        $this->assertSame($reads + 1, Hilos::$rt->protectedModeReads);
        $collector->flush();
        $this->assertSame($reads + 2, Hilos::$rt->protectedModeReads);
        $collector->shutdown();
        $this->assertSame($reads + 3, Hilos::$rt->protectedModeReads);
        $this->assertSame([], $this->frames());
    }

    public function testLocalSyncInvalidatesBeforeTheDeadlineAndDiscardsTheFrozenBatch(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::$ac = $collector = new AnalyticsCollector();
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal('pending', null);
        $this->setLastFlush($collector, PHP_INT_MAX);
        $reads = Hilos::$rt->protectedModeReads;
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive();
        Hilos::$sr = new SignalRouter();
        $collector->tick();
        $this->assertSame($reads + 2, Hilos::$rt->protectedModeReads);
        $collector->tick();
        $this->assertSame($reads + 2, Hilos::$rt->protectedModeReads);
        Hilos::$rt->hilosProtectedModeRuntime->actions->enterVerifying();
        Hilos::$sr = new SignalRouter();
        $collector->tick();
        $this->assertSame($reads + 4, Hilos::$rt->protectedModeReads);
        $this->setLastFlush($collector, 0);
        $collector->tick();
        $frames = $this->frames();
        $this->assertCount(1, $frames);
        $this->assertSame([], $frames[0]->lines);
        $this->assertSame(1, $frames[0]->losses[0]->events);
        $this->assertSame(AnalyticsLossReason::RESTORE, $frames[0]->losses[0]->reason);
    }

    /**
     * @param bool $created Whether the remote payload arrives as CREATED rather than UPDATED
     * @param bool $refused Whether a later field refuses after phase has already changed
     */
    #[DataProvider('remoteFreezeWrites')]
    public function testRemoteSyncInvalidatesBeforeApplyingEvenARefusedDiff(bool $created, bool $refused): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::$ac = $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal('pending', null);
        $this->setLastFlush($collector, PHP_INT_MAX);
        $reads = Hilos::$rt->protectedModeReads;
        $row = [ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE];
        if ($refused) {
            $row[ProtectedModeRuntime::startedAt] = 'invalid';
        }
        if ($created) {
            RtSyncApplicator::applyCreated(new RtSyncCreatedSignalData(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID, $row), false);
        } else {
            RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID, $row), false);
        }
        $collector->tick();
        $this->assertSame($reads + 1, Hilos::$rt->protectedModeReads);
        $collector->tick();
        $this->assertSame($reads + 1, Hilos::$rt->protectedModeReads);
        RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
            ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::ID,
            [ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_VERIFYING],
        ), false);
        $collector->tick();
        $this->assertSame($reads + 2, Hilos::$rt->protectedModeReads);
        $this->setLastFlush($collector, 0);
        $collector->tick();
        $frames = $this->frames();
        $this->assertCount(1, $frames);
        $this->assertSame([], $frames[0]->lines);
        $this->assertSame(AnalyticsLossReason::RESTORE, $frames[0]->losses[0]->reason);
        $this->assertSame(1, $frames[0]->losses[0]->events);
    }

    /** @return iterable<string, array{bool, bool}> Remote delivery and refusal combinations */
    public static function remoteFreezeWrites(): iterable
    {
        yield 'created' => [true, false];
        yield 'updated' => [false, false];
        yield 'partially refused created' => [true, true];
        yield 'partially refused updated' => [false, true];
    }

    /**
     * @param bool $scoped Whether the full singleton arrives through scope replacement
     * @param bool $refused Whether a later field refuses after the phase has changed
     */
    #[DataProvider('snapshotFreezeWrites')]
    public function testSnapshotInvalidatesBeforeApplyingEvenAPartiallyRefusedRow(bool $scoped, bool $refused): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::$ac = $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, false);
        $collector->logWorkerSystemSignal('pending', null);
        $this->setLastFlush($collector, PHP_INT_MAX);
        $reads = Hilos::$rt->protectedModeReads;
        RtSnapshot::replace(ProtectedModeRuntime::RT_ITEM, []);
        RtSnapshot::replace(ProtectedModeRuntime::RT_ITEM, ['other-id' => []]);
        $collector->tick();
        self::assertSame($reads, Hilos::$rt->protectedModeReads);
        $row = [ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE];
        if ($refused) {
            $row[ProtectedModeRuntime::startedAt] = 'invalid';
        }
        $rows = [ProtectedModeRuntime::ID => $row];
        if ($scoped) {
            RtSnapshot::replaceScope(ProtectedModeRuntime::RT_ITEM, [ProtectedModeRuntime::ID], $rows);
        } else {
            RtSnapshot::replace(ProtectedModeRuntime::RT_ITEM, $rows);
        }
        $collector->tick();
        self::assertSame($reads + 1, Hilos::$rt->protectedModeReads);
        $collector->tick();
        self::assertSame($reads + 1, Hilos::$rt->protectedModeReads);
        RtSnapshot::replace(ProtectedModeRuntime::RT_ITEM, [ProtectedModeRuntime::ID => [
            ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_VERIFYING,
        ]]);
        $collector->tick();
        $this->setLastFlush($collector, 0);
        $collector->tick();
        $frames = $this->frames();
        self::assertCount(1, $frames);
        self::assertSame([], $frames[0]->lines);
        self::assertSame(AnalyticsLossReason::RESTORE, $frames[0]->losses[0]->reason);
        self::assertSame(1, $frames[0]->losses[0]->events);
    }

    /** @return iterable<string, array{bool, bool}> Full and scoped singleton replacement with refusal */
    public static function snapshotFreezeWrites(): iterable
    {
        yield 'full' => [false, false];
        yield 'scoped' => [true, false];
        yield 'partially refused full' => [false, true];
        yield 'partially refused scoped' => [true, true];
    }

    public function testSameContextProtectedSingletonRemountInvalidatesTheCollector(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::$ac = $collector = new AnalyticsCollector();
        $this->setLastFlush($collector, PHP_INT_MAX);
        $collector->tick();
        $reads = Hilos::$rt->protectedModeReads;
        $rows = RtSnapshot::rows(ProtectedModeRuntime::RT_ITEM);
        $row = $rows[ProtectedModeRuntime::ID];
        $row[ProtectedModeRuntime::phase] = ProtectedModeRuntime::PHASE_ACTIVE;
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow($row));
        $collector->tick();
        self::assertSame($reads + 1, Hilos::$rt->protectedModeReads);
        $collector->tick();
        self::assertSame($reads + 1, Hilos::$rt->protectedModeReads);
    }

    public function testFailedLocalSyncStillInvalidatesAfterThePhaseChanged(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::$ac = $collector = new AnalyticsCollector();
        RtTruthSourceRegistry::registerDaemon(ProtectedModeRuntime::RT_ITEM);
        $this->setLastFlush($collector, PHP_INT_MAX);
        $collector->tick();
        Hilos::$sr = new AnalyticsJournalOutboxTestRefusingRouter();
        try {
            Hilos::$rt->hilosProtectedModeRuntime->actions->enterActive();
            $this->fail('The router must refuse the sync after the phase mutation');
        } catch (InvalidArgumentException) {
        }
        $collector->tick();
        $this->assertSame(3, Hilos::$rt->protectedModeReads);
        $collector->tick();
        $this->assertSame(3, Hilos::$rt->protectedModeReads);
    }

    public function testContextReplacementAndDatabaseRestoreInvalidateBeforeTheDeadline(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        $collector = new AnalyticsCollector();
        $this->setLastFlush($collector, PHP_INT_MAX);
        $collector->tick();
        $previousContext = Hilos::$rt;
        $this->freeze(ProtectedModeRuntime::PHASE_ACTIVE);
        $collector->tick();
        $this->assertSame(1, $previousContext->protectedModeReads);
        $this->assertSame(1, Hilos::$rt->protectedModeReads);
        $collector->tick();
        $this->assertSame(1, Hilos::$rt->protectedModeReads);
        $collector->forgetReplacedDatabase();
        $collector->tick();
        $this->assertSame(2, Hilos::$rt->protectedModeReads);
        Hilos::$rt = null;
        $collector->tick();
        $collector->openWsConnection('after-context-removal', null);
        $collector->flush();
        $this->assertSame([[AnalyticsJournalRecord::TYPE_WS_CONNECTION_OPEN]], array_map(
            static fn(array $batch): array => array_column($batch, 't'), $this->batches(),
        ));
    }

    public function testOtherStandaloneWritesAndWrongSingletonIdsDoNotInvalidate(): void
    {
        $this->freeze(ProtectedModeRuntime::PHASE_INACTIVE);
        Hilos::$rt->mountFeatureItem(TableLagRuntime::RT_ITEM, TableLagRuntime::create());
        Hilos::$ac = $collector = new AnalyticsCollector();
        $this->setLastFlush($collector, PHP_INT_MAX);
        $collector->tick();
        RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
            TableLagRuntime::RT_ITEM, TableLagRuntime::ID, [TableLagRuntime::windowMs => 42],
        ), false);
        RtSyncApplicator::applyUpdated(new RtSyncUpdatedSignalData(
            ProtectedModeRuntime::RT_ITEM, 'other-id', [ProtectedModeRuntime::phase => ProtectedModeRuntime::PHASE_ACTIVE],
        ), false);
        $collector->tick();
        $this->assertSame(1, Hilos::$rt->protectedModeReads);
    }

    public function testTheJournalDoesNotRecordItsOwnAgents(): void
    {
        $collector = new AnalyticsCollector();
        $collector->openWorkerSession(self::WORKER_INDEX, true);
        foreach ([
            HilosAgentType::HILOS_ANALYTICS_JOURNAL,
            HilosAgentType::HILOS_ANALYTICS_WRITER,
            HilosAgentType::HILOS_ANALYTICS_VISITS,
        ] as $type) {
            $collector->openAgentSession($type, null);
            $collector->logAgentSystemSignal($type, null, 'hil_1154_system', null);
            $collector->logApiAgentAction(self::API_REQUEST_KEY, $type, null, HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, null);
            $collector->closeAgentSession($type, null);
        }
        $collector->flush();

        $this->assertSame([[AnalyticsJournalRecord::TYPE_WORKER_SESSION]], array_map(
            static fn(array $batch): array => array_column($batch, 't'),
            $this->batches(),
        ));
    }

    /**
     * @param AnalyticsCollector $collector Source whose existing outbox deadline is arranged
     * @param int $lastFlushAtMs Last flush moment; zero makes the next tick due
     */
    private function setLastFlush(AnalyticsCollector $collector, int $lastFlushAtMs): void
    {
        $outbox = (new ReflectionProperty(AnalyticsCollector::class, 'outbox'))->getValue($collector);
        (new ReflectionProperty(AnalyticsJournalOutbox::class, 'lastFlushAtMs'))->setValue($outbox, $lastFlushAtMs);
    }

    /**
     * Takes every queued batch off the router.
     *
     * @return list<list<array<string, mixed>>> Each batch as its decoded records
     */
    private function batches(): array
    {
        return array_map(
            static fn(AnalyticsJournalAppendSignalData $batch): array => array_map(
                static fn(string $line): array => (array)json_decode($line, true),
                $batch->lines,
            ),
            $this->frames(),
        );
    }

    /**
     * @return list<AnalyticsJournalAppendSignalData> Frames queued for the journal agent
     */
    private function frames(): array
    {
        $frames = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            $this->assertSame(HilosSignalConstants::ANALYTICS_JOURNAL_APPEND, $signal->signalName->getName());
            $this->assertInstanceOf(AgentSignalData::class, $signal->data);
            $batch = $signal->data->data;
            $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $batch);
            $frames[] = $batch;
        }

        return $frames;
    }

    /**
     * @param string $phase Freeze phase to mount
     */
    private function freeze(string $phase): void
    {
        Hilos::$rt = new AnalyticsJournalOutboxTestRtContext();
        Hilos::$rt->mountFeatureItem(ProtectedModeRuntime::RT_ITEM, ProtectedModeRuntime::fromRow([
            ProtectedModeRuntime::phase => $phase,
            ProtectedModeRuntime::passHashes => [],
            ProtectedModeRuntime::admittedSessionTokenHashes => [],
            ProtectedModeRuntime::circleSessionTokenHashes => [],
            ProtectedModeRuntime::circleNamedCount => 0,
            ProtectedModeRuntime::circlePhotographed => false,
            ProtectedModeRuntime::enteredFromBrowser => false,
        ]));
    }
}

/**
 * Runtime context that registers no project state: the framework mount supplies the freeze row.
 */
final class AnalyticsJournalOutboxTestRtContext extends RtContext
{
    public int $protectedModeReads = 0;

    public function configure(): void
    {
    }

    /**
     * @param string $name Requested runtime alias
     * @return RtCollection|RtItem|null Registered view, counting only protected-mode reads
     */
    public function __get(string $name): RtCollection|RtItem|null
    {
        if ($name === ProtectedModeRuntime::RT_ITEM) {
            $this->protectedModeReads++;
        }

        return parent::__get($name);
    }
}

final class AnalyticsJournalOutboxTestRefusingRouter extends SignalRouter
{
    /**
     * @param string $signalName RT sync signal name
     * @param RtSyncSignalDataInterface $signalData RT sync payload
     */
    public function queueRtSyncSignal(string $signalName, RtSyncSignalDataInterface $signalData): void
    {
        throw new InvalidArgumentException('Refused test sync');
    }
}

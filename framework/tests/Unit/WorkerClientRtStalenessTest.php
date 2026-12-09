<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Core\Agent\Daemon\AgentDaemonInterface;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\RtNativeRetirement;
use Hilos\Core\Daemon\RtReplicaFreezeVisit;
use Hilos\Core\Daemon\RtReplicaFreezeWorker;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Sync\DTO\RtSyncCreatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\RtStaleness;
use Hilos\Runtime\Snapshot\RtSnapshotScope;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Collection\HilosProbeNotes;
use Hilos\Runtime\State\Item\HilosProbeNote;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\Stream\RtSyncStreamChannel;
use Hilos\Runtime\Stream\RtSyncStreamEncoder;
use Hilos\Runtime\Stream\RtSyncStreamFrame;
use Hilos\Runtime\Stream\RtSyncStreamOperation;
use Hilos\Runtime\Stream\RtSyncStreamSnapshot;
use Hilos\Runtime\Stream\RtSyncStreamStatus;
use Hilos\Runtime\Stream\RtWorkerThawTurns;
use Hilos\Runtime\View\Actions\Collection\HilosProbeNotesActions;
use Hilos\Runtime\View\Actions\Item\HilosProbeNoteActions;
use Hilos\Runtime\View\Collection\HilosProbeNotes as ViewHilosProbeNotes;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\AbstractClient;
use Hilos\Socket\Client\WorkerClient;
use Hilos\Socket\Server\WorkerServer;
use Hilos\Socket\Worker\DTO\WorkerRtStalenessMessageDTO;
use Hilos\Socket\Worker\DTO\WorkerRtSyncStreamDTO;
use Hilos\Socket\Worker\WorkerDTO;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Socket;
use WeakReference;

/** The enqueue/encoder window lives inside a tick, so these cases drive its allowances directly. */
final class WorkerClientRtStalenessTest extends TestCase
{
    private const string ROW = 'row';
    private const string LATE = 'late';
    private const string FALLBACK = 'fallback';
    private const string KEPT_A = 'kept-a';
    private const string KEPT_B = 'kept-b';
    private const string OTHER = 'other-notes';
    private const string NODE = 'node-a';
    private const float OLD = 1000.5;
    private const float EFFECTIVE = 2000.5;
    private const float DELIVERED = 3000.5;
    private const string OLD_TEXT = 'cut text';
    private const int MAX_PASSES = 2000;

    private ?EnvAccessor $previousEnv;
    private ?RtContext $previousRt;
    /** @var list<WorkerClient> Local connections, without a worker process */
    private array $clients = [];
    /** @var list<Socket> Other ends of the local connections */
    private array $peers = [];

    /** Installs only the socket catalog; the source belongs to this case. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousEnv = Hilos::$env;
        $this->previousRt = Hilos::$rt;
        Hilos::$env = new EnvAccessor();
        RtStaleness::reset();
    }

    /** Releases both socket ends and restores the process's facade. */
    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
        }
        foreach ($this->peers as $peer) {
            socket_close($peer);
        }
        RtStaleness::reset();
        Hilos::$rt = $this->previousRt;
        Hilos::$env = $this->previousEnv;
        parent::tearDown();
    }

    /** @return array<string, array{string, string, bool}> Queue, exact encoder boundary, and whether the mark starts a new epoch */
    public static function boundaries(): array
    {
        return [
            'waiting C' => ['one', 'queued', false],
            'all waiting C among D and ordinary' => ['mixed', 'queued', false],
            'no stream' => ['closed', 'queued', false],
            'empty stream' => ['empty', 'queued', false],
            'ordinary only' => ['ordinary', 'queued', false],
            'D only' => ['other', 'queued', false],
            'encoder before head' => ['one', 'head', false],
            'encoder inside stale rows' => ['one', 'middle', false],
            'current and queued C among D and ordinary' => ['mixed', 'middle', false],
            'encoder after last stale row yield' => ['one', 'tail', false],
            'encoder at empty stale rows yield' => ['one', 'empty-tail', false],
            'first part already sent' => ['one', 'started', false],
            'started C followed by unstarted C' => ['mixed', 'started', false],
            'new epoch while queued' => ['one', 'queued', true],
            'new epoch inside metadata' => ['one', 'middle', true],
            'new epoch after last metadata yield' => ['one', 'tail', true],
        ];
    }

    /**
     * @param string $queue Operations waiting on this link
     * @param string $boundary Encoder pause before the freeze
     * @param bool $renewed Whether an old freeze was actually lifted after the cut
     */
    #[DataProvider('boundaries')]
    public function testFreezeEnrichesOnlySnapshotsWhoseFirstPartHasNotLeft(string $queue, string $boundary, bool $renewed): void
    {
        $source = new WorkerClientFreezeRtContext();
        $source->configure();
        $source->bindStateCollectionNames();
        Hilos::$rt = $source;
        $text = $boundary === 'started' ? str_repeat(self::OLD_TEXT, RtSyncStreamFrame::MAX_PART_BYTES) : self::OLD_TEXT;
        $source->notes->add(HilosProbeNote::create(self::ROW, self::NODE, $text));
        $original = $source->notes[self::ROW]->toArray();
        $client = $this->worker();
        $stream = $queue === 'closed' ? null : $client->rtSyncStream();
        $marks = $boundary === 'empty-tail' ? [] : [self::KEPT_A => self::OLD, self::KEPT_B => self::OLD];
        if ($renewed) {
            $marks[self::ROW] = self::OLD;
            RtStaleness::mark(WorkerClientFreezeRtContext::NOTES, [self::ROW], self::OLD);
        }
        $count = match ($queue) { 'one' => 1, 'mixed' => 3, default => 0 };
        for ($index = 0; $index < $count; $index++) {
            $stream->sendSnapshot(WorkerClientFreezeRtContext::NOTES, RtSnapshotScope::whole(), staleRows: $marks);
            if ($queue === 'mixed') {
                $stream->sendSnapshot(self::OTHER, RtSnapshotScope::whole(), staleRows: [self::KEPT_A => self::OLD]);
                $stream->send(new RtSyncCreatedSignalData(WorkerClientFreezeRtContext::NOTES, self::ROW, [HilosProbeNote::text => self::OLD_TEXT]));
            }
        }
        if ($queue === 'other') {
            $stream->sendSnapshot(self::OTHER, RtSnapshotScope::whole(), staleRows: [self::KEPT_A => self::OLD]);
        } elseif ($queue === 'ordinary') {
            $stream->send(new RtSyncCreatedSignalData(WorkerClientFreezeRtContext::NOTES, self::ROW, [HilosProbeNote::text => self::OLD_TEXT]));
        }
        $otherClient = $this->worker();
        $otherStream = $otherClient->rtSyncStream();
        $otherStream->sendSnapshot(WorkerClientFreezeRtContext::NOTES, RtSnapshotScope::whole(), staleRows: $marks);
        $source->notes[self::ROW]->applyDiff([HilosProbeNote::text => 'changed after cut']);
        $source->notes->add(HilosProbeNote::create(self::LATE, self::NODE, 'not in cut'));
        if ($boundary !== 'queued') {
            $this->pause($client, $stream, $boundary);
        }
        if ($renewed) {
            RtStaleness::clear(WorkerClientFreezeRtContext::NOTES, [self::ROW]);
            $thaw = new WorkerRtStalenessMessageDTO(WorkerClientFreezeRtContext::NOTES, [self::ROW], null);
            $client->sendRtStaleness($thaw, $thaw->toJson());
        }
        RtStaleness::mark(WorkerClientFreezeRtContext::NOTES, [self::ROW, 'not-announced'], self::EFFECTIVE);
        $freeze = new WorkerRtStalenessMessageDTO(WorkerClientFreezeRtContext::NOTES, [self::ROW, self::FALLBACK], self::DELIVERED);
        $before = $this->messages($client);
        $client->sendRtStaleness($freeze, $freeze->toJson());
        $now = $this->messages($client);
        $this->assertCount(count($before) + 1, $now, 'The single freeze is written before pumping resumes');
        $this->assertSame($freeze->toArray(), $now[array_key_last($now)]->toArray());
        if ($queue === 'closed') {
            $this->assertNull(new ReflectionProperty(WorkerClient::class, 'rtSyncStream')->getValue($client));
        }
        $objects = $stream === null ? [] : $this->drain($client, $stream);
        $freezes = array_values(array_filter($this->messages($client), static fn (WorkerDTO $dto): bool =>
            $dto instanceof WorkerRtStalenessMessageDTO));
        $this->assertCount(1, $freezes, 'Neither a repeated freeze nor the canceled thaw is written');
        $seen = 0;
        foreach ($objects as $object) {
            if ($object[RtSyncStreamOperation::FIELD_SIGNAL_TYPE] !== RtSyncStreamSnapshot::SIGNAL_TYPE) {
                $this->assertSame([HilosProbeNote::text => self::OLD_TEXT], $object[RtSyncStreamOperation::FIELD_ROW]);
                continue;
            }
            if ($object[RtSyncStreamOperation::FIELD_COLLECTION_KEY] === self::OTHER) {
                $this->assertSame([self::KEPT_A => self::OLD], $object[RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
                continue;
            }
            ++$seen;
            $expected = $marks;
            if ($boundary !== 'started' || $seen > 1) {
                $expected[self::ROW] = self::EFFECTIVE;
                $expected[self::FALLBACK] = self::DELIVERED;
            }
            $this->assertSame($expected, $object[RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
            $this->assertSame([self::ROW => $original], $object[RtSyncStreamSnapshot::FIELD_ROWS], 'The original cut survives encoder pauses');
        }
        $this->assertSame($count, $seen);
        $otherObjects = $this->drain($otherClient, $otherStream);
        $this->assertSame($marks, $otherObjects[0][RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
    }

    public function testTheStartedCutWaitsForItsNoticeWithoutPostingAnotherPump(): void
    {
        $source = new WorkerClientFreezeRtContext();
        $source->configure();
        $source->bindStateCollectionNames();
        Hilos::$rt = $source;
        $text = str_repeat(self::OLD_TEXT, RtSyncStreamFrame::MAX_PART_BYTES);
        $source->notes->add(HilosProbeNote::create(self::ROW, self::NODE, $text));
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $stream->sendSnapshot(WorkerClientFreezeRtContext::NOTES, RtSnapshotScope::whole(), announcement: 1);
        $this->pause($client, $stream, 'started');
        $head = $this->messages($client)[0]->frame;
        $position = $stream->holdStartedSnapshot(WorkerClientFreezeRtContext::NOTES);
        $this->assertSame($head->sequence, $position);
        $stream->sendSnapshot(self::OTHER, RtSnapshotScope::whole(), announcement: 2);
        $stream->receive(RtSyncStreamFrame::ack($head->streamId, $head->sequence, $head->part, RtSyncStreamStatus::Next));
        $this->assertFalse($stream->pump(new RtWorkBudget()), 'Only a new fact can continue the held position');
        $this->assertCount(1, $this->messages($client), 'Neither X nor Y uses the credit while the notice is owed');

        $freeze = new WorkerRtStalenessMessageDTO(WorkerClientFreezeRtContext::NOTES, [self::ROW], self::EFFECTIVE);
        $client->sendRtStaleness($freeze, $freeze->toJson(), replicaDeparture: true);
        $stream->releaseStartedSnapshot($position);
        $objects = $this->drain($client, $stream);
        $frames = $this->messages($client);
        $this->assertInstanceOf(WorkerRtStalenessMessageDTO::class, $frames[1]);
        $this->assertSame($head->sequence, $frames[2]->frame->sequence);
        $this->assertSame([WorkerClientFreezeRtContext::NOTES, self::OTHER], array_column($objects, RtSyncStreamOperation::FIELD_COLLECTION_KEY));
        $this->assertSame([1, 2], array_column($objects, RtSyncStreamSnapshot::FIELD_ANNOUNCEMENT));
        $this->assertSame([], $objects[0][RtSyncStreamSnapshot::FIELD_STALE_ROWS], 'A started cut keeps its original metadata on the wire');
    }

    public function testOrderedFreezeSpansOnlyCutsAfterItsThawAndKeepsBothConfirmations(): void
    {
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $notes = WorkerClientFreezeRtContext::NOTES;
        $stream->sendSnapshot($notes, RtSnapshotScope::whole(), staleRows: [self::ROW => self::OLD], announcement: 1);
        $firstWrite = new RtSyncCreatedSignalData($notes, self::ROW, [HilosProbeNote::text => 'first confirmation']);
        $secondWrite = new RtSyncCreatedSignalData($notes, self::ROW, [HilosProbeNote::text => 'second confirmation']);
        $thaw = new WorkerRtStalenessMessageDTO($notes, [self::ROW], null);
        $stream->send($firstWrite);
        $client->sendRtStaleness($thaw, $thaw->toJson());
        $stream->sendSnapshot($notes, RtSnapshotScope::whole(), announcement: 2);
        $freeze = new WorkerRtStalenessMessageDTO($notes, [self::ROW], self::EFFECTIVE);
        $client->sendRtStaleness($freeze, $freeze->toJson(), preserveThaws: true);
        $stream->send($secondWrite);
        $client->sendRtStaleness($thaw, $thaw->toJson());

        [$before, , $after] = $this->drain($client, $stream);
        $this->assertSame([self::ROW => self::OLD], $before[RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
        $this->assertSame([self::ROW => self::EFFECTIVE], $after[RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
        $frames = array_map(static fn (WorkerDTO $dto): int|float|null =>
            $dto instanceof WorkerRtSyncStreamDTO ? $dto->frame->sequence : $dto->since, $this->messages($client));
        $this->assertSame([1, 2, null, 3, self::EFFECTIVE, 4, null], $frames);
    }

    public function testAnOrdinaryFreezeDoesNotAllocateItsWholeSubsetAtAdmission(): void
    {
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $notes = WorkerClientFreezeRtContext::NOTES;
        $ids = [];
        for ($index = 0; $index < 20_000; ++$index) {
            $ids[] = 'row-' . $index;
        }
        RtStaleness::mark($notes, $ids, self::OLD);
        $freeze = new WorkerRtStalenessMessageDTO($notes, $ids, self::EFFECTIVE);
        $message = $freeze->toJson();

        $before = memory_get_usage();
        $client->sendRtStaleness($freeze, $message, preserveThaws: true);
        $allocated = memory_get_usage() - $before;

        self::assertLessThan(64 * 1024, $allocated, 'Admission needs a revision, not a second map over every id');
        self::assertSame([], $this->messages($client));

        for ($step = 0; $step < 128 && $this->messages($client) === []; ++$step) {
            $budget = new RtWorkBudget(1);
            self::assertTrue($stream->pump($budget));
            self::assertSame(1, $budget->usedSteps());
        }
        $prefix = $this->messages($client);
        self::assertCount(1, $prefix);
        self::assertInstanceOf(WorkerRtStalenessMessageDTO::class, $prefix[0]);
        $visited = count($prefix[0]->stateIds);
        self::assertGreaterThan(0, $visited);
        self::assertLessThan(count($ids), $visited);
        self::assertSame(array_slice($ids, 0, $visited), $prefix[0]->stateIds);
    }

    public function testChangingOneQueuedThawDoesNotCopyTheExactFreezeQueue(): void
    {
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $notes = WorkerClientFreezeRtContext::NOTES;
        $stream->send(new RtSyncCreatedSignalData(self::OTHER, self::ROW, [HilosProbeNote::text => self::OLD_TEXT]));
        $original = $stream->outgoingRevision();
        $ids = [self::ROW];
        for ($index = 0; $index < 20_000; ++$index) {
            $ids[] = 'queued-' . $index;
        }
        $thaw = new WorkerRtStalenessMessageDTO($notes, $ids, null);
        $client->sendRtStaleness($thaw, $thaw->toJson());
        $capture = new RtReplicaFreezeWorker(1, $client, $stream, $original, $stream->workerThawTurns()->capture());
        $freeze = new WorkerRtStalenessMessageDTO($notes, [self::ROW], self::EFFECTIVE);
        $freezeMessage = $freeze->toJson();
        for ($reader = 0; $reader < 2048; ++$reader) {
            $client->sendRtStaleness($freeze, $freezeMessage, preserveThaws: true);
        }
        $stream->send(new RtSyncCreatedSignalData(self::OTHER, self::ROW, [HilosProbeNote::text => self::OLD_TEXT]));
        $later = new WorkerRtStalenessMessageDTO($notes, [self::ROW], null);
        $message = $later->toJson();

        $before = memory_get_usage();
        $client->sendRtStaleness($later, $message);
        $allocated = memory_get_usage() - $before;

        self::assertSame($original, $capture->queuedThawRevision($notes, self::ROW));
        self::assertLessThan(64 * 1024, $allocated, 'One row change must not copy the shared queue');
        $turns = $stream->workerThawTurns();
        $history = new ReflectionProperty(RtWorkerThawTurns::class, 'history')->getValue($turns);
        $rows = iterator_to_array($history->values());
        self::assertCount(1, $rows);
        self::assertCount(1, iterator_to_array($rows[0][2]->values()), 'The change is stored once for all original readers');
    }

    public function testAFreezeTakesOneThawPositionBeforeResolvingItsAffectedRows(): void
    {
        $turns = new RtWorkerThawTurns();
        self::assertFalse($turns->hasQueuedThaws());
        for ($index = 0; $index < 8192; ++$index) {
            $turns->enqueue('unrelated-' . $index, [self::ROW], 1);
        }
        self::assertTrue($turns->hasQueuedThaws());
        $capture = $turns->capture();
        $turns->cancel('unrelated-8191', [self::ROW]);
        self::assertNull($capture->queuedRevision(self::OTHER, self::ROW));
        self::assertSame(1, $capture->queuedRevision('unrelated-8191', self::ROW));
    }

    public function testProtectedModeThawWaitsForFreshnessThroughTheFirstByte(): void
    {
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $peer = $this->peers[array_key_last($this->peers)];
        $collection = ProtectedModeRuntime::RT_ITEM;
        $rows = [ProtectedModeRuntime::ID];
        $thaw = new WorkerRtStalenessMessageDTO($collection, $rows, null);
        $ready = false;
        $stream->reserveFreezeTurn(static function () use (&$ready): bool {
            return $ready;
        }, static fn (): bool => true);

        RtStaleness::mark($collection, $rows, self::OLD);
        RtStaleness::clear($collection, $rows);
        $client->sendRtStaleness($thaw, $thaw->toJson());
        self::assertFalse($client->hasPendingWrite());

        $ready = true;
        $stream->pump(new RtWorkBudget());
        self::assertTrue($client->hasPendingWrite());
        RtStaleness::mark($collection, $rows, self::EFFECTIVE);
        $freeze = new WorkerRtStalenessMessageDTO($collection, $rows, self::EFFECTIVE);
        $client->sendRtStaleness($freeze, $freeze->toJson());

        RtStaleness::clear($collection, $rows);
        $client->sendRtStaleness($thaw, $thaw->toJson());
        for ($pass = 0; $pass < self::MAX_PASSES && $client->hasPendingWrite(); ++$pass) {
            $client->write();
        }

        self::assertFalse($client->hasPendingWrite());
        self::assertTrue(socket_set_nonblock($peer));
        self::assertSame($freeze->toJson() . "\n" . $thaw->toJson() . "\n", socket_read($peer, 8192));
    }

    public function testExactAndOrdinaryReadersKeepTheirPositionsThroughLaterThawsAndCancellation(): void
    {
        $client = $this->worker();
        $client->setWorkerIndex(1);
        $stream = $client->rtSyncStream();
        $notes = WorkerClientFreezeRtContext::NOTES;
        $turns = $stream->workerThawTurns();
        $ready = false;
        $stream->reserveFreezeTurn(static function () use (&$ready): bool {
            return $ready;
        }, static fn (): bool => true);
        $thaw = new WorkerRtStalenessMessageDTO($notes, [self::ROW], null);
        $thawFrame = $thaw->toJson();
        $empty = new RtReplicaFreezeWorker(1, $client, $stream, $stream->outgoingRevision(), $turns->capture());
        $client->sendRtStaleness($thaw, $thawFrame);
        $zero = new RtReplicaFreezeWorker(1, $client, $stream, $stream->outgoingRevision(), $turns->capture());
        $ordinary = $turns->capture();
        $stream->send(new RtSyncCreatedSignalData(self::OTHER, self::ROW, [HilosProbeNote::text => self::OLD_TEXT]));
        $unrelatedThaw = new WorkerRtStalenessMessageDTO(self::OTHER, [self::ROW], null);
        $client->sendRtStaleness($unrelatedThaw, $unrelatedThaw->toJson());
        $client->sendRtStaleness($thaw, $thawFrame);
        $first = $turns->capture();
        $stream->send(new RtSyncCreatedSignalData(self::OTHER, self::LATE, [HilosProbeNote::text => self::OLD_TEXT]));
        $client->sendRtStaleness($thaw, $thawFrame);
        $second = $turns->capture();
        $immediateFreeze = new WorkerRtStalenessMessageDTO($notes, [self::ROW], self::EFFECTIVE);
        $client->sendRtStaleness($immediateFreeze, $immediateFreeze->toJson());
        $afterCancel = $turns->capture();
        $client->sendRtStaleness($thaw, $thawFrame);
        $beforeWrite = $turns->capture();
        $ready = true;
        $this->drain($client, $stream);

        self::assertNull($empty->queuedThawRevision($notes, self::ROW));
        self::assertNull($zero->queuedThawRevision(self::OTHER, self::ROW));
        self::assertTrue($empty->hasWrittenLaterThaw($notes, self::ROW));
        self::assertFalse($empty->hasWrittenLaterThaw($notes, self::LATE));
        self::assertSame(0, $zero->queuedThawRevision($notes, self::ROW));
        self::assertNull($zero->queuedThawRevision($notes, self::LATE));
        self::assertSame(0, $ordinary->queuedRevision($notes, self::ROW));
        self::assertSame(1, $first->queuedRevision($notes, self::ROW));
        self::assertSame(2, $second->queuedRevision($notes, self::ROW));
        self::assertNull($afterCancel->queuedRevision($notes, self::ROW));
        self::assertSame(1, $afterCancel->queuedRevision(self::OTHER, self::ROW));
        self::assertSame(2, $beforeWrite->queuedRevision($notes, self::ROW));
        self::assertNull($turns->capture()->queuedRevision($notes, self::ROW));
        self::assertSame([[$notes, $immediateFreeze->since], [self::OTHER, null], [$notes, null]], array_map(
            static fn (WorkerRtStalenessMessageDTO $notice): array => [$notice->collectionKey, $notice->since],
            array_values(array_filter($this->messages($client), static fn (WorkerDTO $frame): bool => $frame instanceof WorkerRtStalenessMessageDTO)),
        ));

        $empty->finishPreparation();
        $zero->finishPreparation();
        unset($ordinary);
        $stream->pump(new RtWorkBudget());
        self::assertSame(1, $first->queuedRevision($notes, self::ROW));
        self::assertSame(2, $second->queuedRevision($notes, self::ROW));
        unset($first, $second, $afterCancel, $beforeWrite);
        $history = new ReflectionProperty(RtWorkerThawTurns::class, 'history');
        self::assertFalse($history->getValue($turns)->isEmpty());
        $budget = new RtWorkBudget(1);
        self::assertTrue($stream->pump($budget));
        self::assertSame(1, $budget->usedSteps());
        self::assertFalse($history->getValue($turns)->isEmpty());
        $stream->pump(new RtWorkBudget());
        self::assertTrue($history->getValue($turns)->isEmpty());

        $stream->reserveFreezeTurn(static fn (): bool => false, static fn (): bool => true);
        $client->sendRtStaleness($thaw, $thawFrame);
        $original = new RtReplicaFreezeWorker(1, $client, $stream, $stream->outgoingRevision(), $turns->capture());
        $client->sendRtStaleness($immediateFreeze, $immediateFreeze->toJson());
        $client->close();
        $replacement = $this->worker();
        $replacement->setWorkerIndex(1);
        self::assertNull($original->queuedThawRevision($notes, self::ROW));
        self::assertNull($replacement->rtSyncStream()->workerThawTurns()->capture()->queuedRevision($notes, self::ROW));
        while (RtNativeRetirement::hasPending()) {
            RtNativeRetirement::advance(new RtWorkBudget());
        }
        self::assertTrue($history->getValue($turns)->isEmpty());
    }

    public function testOneIssuedThawSupersedesOnlyRefusalsAlreadyWatchingTheSameLinkAndRow(): void
    {
        $client = $this->worker();
        $client->setWorkerIndex(1);
        $stream = $client->rtSyncStream();
        $server = new ReflectionProperty(WorkerClient::class, 'workerServer')->getValue($client);
        $notes = WorkerClientFreezeRtContext::NOTES;
        $freeze = new WorkerRtStalenessMessageDTO($notes, [self::ROW, self::LATE], self::EFFECTIVE);
        $frame = $freeze->toJson();
        $visits = [];
        for ($index = 0; $index < 10_000; ++$index) {
            $visit = new RtReplicaFreezeVisit($server, 1, $client, $stream, $freeze, $frame);
            $client->watchRefusedFreezeTurn($visit);
            $visits[] = $visit;
        }
        $thaw = new WorkerRtStalenessMessageDTO($notes, [self::ROW], null);
        $thawFrame = $thaw->toJson();
        $before = memory_get_usage();
        $client->sendRtStaleness($thaw, $thawFrame);
        $allocated = memory_get_usage() - $before;

        $firstWrite = $visits[0]->refusedThaws[self::ROW];
        self::assertTrue($firstWrite->written);
        foreach ($visits as $visit) {
            self::assertSame($firstWrite, $visit->refusedThaws[self::ROW]);
            self::assertFalse($visit->refusedThaws[self::LATE]->written);
        }
        self::assertLessThan(64 * 1024, $allocated, 'An issued thaw updates one shared position, independent of visits');

        $newer = new RtReplicaFreezeVisit($server, 1, $client, $stream, $freeze, $frame);
        $client->watchRefusedFreezeTurn($newer);
        $client->forgetRefusedFreezeTurn($visits[0]);
        $replacement = $this->worker();
        $replacement->setWorkerIndex(1);
        $replacementStream = $replacement->rtSyncStream();
        $onReplacement = new RtReplicaFreezeVisit($server, 2, $replacement, $replacementStream, $freeze, $frame);
        $replacement->watchRefusedFreezeTurn($onReplacement);
        $stream->send(new RtSyncCreatedSignalData(self::OTHER, self::ROW, [HilosProbeNote::text => self::OLD_TEXT]));
        $client->sendRtStaleness($thaw, $thawFrame);
        self::assertFalse($newer->refusedThaws[self::ROW]->written, 'A queued thaw does not supersede a refused freeze');
        $this->drain($client, $stream);
        self::assertTrue($newer->refusedThaws[self::ROW]->written);
        self::assertFalse($onReplacement->refusedThaws[self::ROW]->written);
        foreach (array_slice($visits, 1) as $visit) {
            $client->forgetRefusedFreezeTurn($visit);
        }
        $client->forgetRefusedFreezeTurn($newer);
        self::assertTrue(new ReflectionProperty(RtWorkerThawTurns::class, 'writes')->getValue($stream->workerThawTurns())->isEmpty());
    }

    public function testDiscardingTheQueueOrClosingTheLinkReleasesAnUnfinishedFreeze(): void
    {
        $notes = WorkerClientFreezeRtContext::NOTES;
        $freeze = new WorkerRtStalenessMessageDTO($notes, [self::ROW, self::LATE], self::EFFECTIVE);
        foreach (['queue', 'stream', 'link'] as $boundary) {
            $client = $this->worker();
            $stream = $client->rtSyncStream();
            $client->sendRtStaleness($freeze, $freeze->toJson(), preserveThaws: true);
            self::assertTrue($stream->pump(new RtWorkBudget(1)));
            $this->assertFreezeCaptures($client, 1);

            if ($boundary === 'queue') {
                $discard = $stream->takeUnsentWrites();
                self::assertNotNull($discard);
                self::assertFalse($discard());
            } elseif ($boundary === 'stream') {
                $stream->close();
            } else {
                $client->close();
            }
            $this->assertFreezeCaptures($client, 1);
            while (RtNativeRetirement::hasPending()) {
                RtNativeRetirement::advance(new RtWorkBudget(1));
            }
            $this->assertFreezeCaptures($client, 0);
            self::assertSame([], $this->messages($client));
        }
    }

    public function testPhysicalWorkerCloseRetiresStartedAndQueuedCutsOnTheProcessShare(): void
    {
        $source = new WorkerClientFreezeRtContext();
        $source->configure();
        $source->bindStateCollectionNames();
        Hilos::$rt = $source;
        $source->notes->add(HilosProbeNote::create(self::ROW, self::NODE, str_repeat(self::OLD_TEXT, RtSyncStreamFrame::MAX_PART_BYTES)));
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $notes = WorkerClientFreezeRtContext::NOTES;
        RtStaleness::mark($notes, [self::ROW], self::OLD);
        $original = new ReflectionProperty(RtStaleness::class, 'frozen')->getValue()[$notes];
        for ($position = 0; $position < 3; ++$position) {
            $stream->sendSnapshot($notes, RtSnapshotScope::whole(), staleRows: RtStaleness::cut($notes));
        }
        $this->pause($client, $stream, 'started');
        self::assertCount(3, $original->reads);
        $freeze = new WorkerRtStalenessMessageDTO($notes, [self::ROW], self::OLD);
        $client->sendRtStaleness($freeze, $freeze->toJson(), preserveThaws: true);
        self::assertCount(4, $original->reads);
        RtStaleness::install($notes, []);

        $client->close();

        self::assertTrue($stream->isIdle());
        self::assertCount(4, $original->reads);
        $budget = new RtWorkBudget(1);
        RtNativeRetirement::advanceProcessShare($budget);
        self::assertSame(1, $budget->usedSteps());
        self::assertGreaterThan(0, count($original->reads));
        while (RtNativeRetirement::processHasPending()) {
            RtNativeRetirement::advanceProcessShare(new RtWorkBudget());
        }
        self::assertCount(0, $original->reads);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testASparseThawQueueRetainsItsOneLiveNoticeThroughWorkerClose(bool $keepFirst): void
    {
        $client = $this->worker();
        $turns = $client->rtSyncStream()->workerThawTurns();
        $notices = [];
        for ($position = 0; $position < RtWorkBudget::DEFAULT_STEPS * 4; ++$position) {
            $notices[$position] = $turns->enqueue(self::OTHER, [self::ROW], $position);
        }
        $old = $turns->capture();
        $first = array_key_first($notices);
        $last = array_key_last($notices);
        $keep = $keepFirst ? $first : $last;
        foreach ($notices as $position => $notice) {
            if ($position !== $keep) {
                self::assertSame([self::ROW], $turns->take(self::OTHER, [self::ROW], $notice));
            }
        }
        self::assertSame($last, $old->queuedRevision(self::OTHER, self::ROW));
        self::assertSame($keep, $turns->capture()->queuedRevision(self::OTHER, self::ROW));
        $queued = new ReflectionProperty(RtWorkerThawTurns::class, 'queued')->getValue($turns);
        $backing = WeakReference::create($queued->values()->current());
        unset($queued);
        $client->close();
        $budget = new RtWorkBudget(1);
        RtNativeRetirement::advanceProcessShare($budget);
        self::assertSame(1, $budget->usedSteps());
        self::assertNotNull($backing->get());
        while (RtNativeRetirement::processHasPending()) {
            RtNativeRetirement::advanceProcessShare(new RtWorkBudget());
        }
        self::assertNull($old->queuedRevision(self::OTHER, self::ROW));
        self::assertTrue($backing->get() === null);
    }

    public function testABatchedOrderedFreezePreparesSeveralThawRevisionsBeforeTheirCutsAdvance(): void
    {
        $client = $this->worker();
        $stream = $client->rtSyncStream();
        $notes = WorkerClientFreezeRtContext::NOTES;
        $stream->send(new RtSyncCreatedSignalData(self::OTHER, self::ROW, [HilosProbeNote::text => 'independent']));
        $stream->pump(new RtWorkBudget());
        $independent = $this->messages($client)[0]->frame;
        self::assertTrue($independent->final);
        $answered = false;
        $stream->afterAnswered(static function () use (&$answered): void {
            $answered = true;
        });
        $stream->send(new RtSyncCreatedSignalData(
            self::OTHER, self::ROW, [HilosProbeNote::text => str_repeat(self::OLD_TEXT, RtSyncStreamFrame::MAX_PART_BYTES)],
        ));
        for ($step = 0; $step < self::MAX_PASSES && count($this->messages($client)) < 2; ++$step) {
            $stream->pump(new RtWorkBudget());
        }
        $prefix = $this->messages($client);
        self::assertCount(2, $prefix);
        $head = $prefix[1]->frame;
        self::assertFalse($head->final);

        $halves = ['early' => [], 'late' => []];
        foreach (array_keys($halves) as $group) {
            for ($id = 0; $id < 36; ++$id) {
                $halves[$group][] = $group . '-' . $id;
            }
        }
        $all = [...$halves['early'], ...$halves['late']];
        $reconfirmed = $all[array_key_last($all)];
        $source = new WorkerClientFreezeRtContext();
        $source->configure();
        $source->bindStateCollectionNames();
        Hilos::$rt = $source;
        $source->notes->add(HilosProbeNote::create($reconfirmed, self::NODE, self::OLD_TEXT));
        $original = $source->notes[$reconfirmed]->toArray();
        $stream->sendSnapshot($notes, RtSnapshotScope::whole(), staleRows: array_fill_keys($all, self::OLD), announcement: 1);
        $announcement = 1;
        foreach ($halves as $ids) {
            foreach ($ids as $id) {
                $stream->send(new RtSyncCreatedSignalData($notes, $id, [HilosProbeNote::text => $id]));
            }
            $thaw = new WorkerRtStalenessMessageDTO($notes, $ids, null);
            $client->sendRtStaleness($thaw, $thaw->toJson());
            $stream->sendSnapshot($notes, RtSnapshotScope::whole(), announcement: ++$announcement);
        }
        $lastCut = $stream->outgoingRevision();
        RtStaleness::mark($notes, [$reconfirmed], self::OLD);
        $freeze = new WorkerRtStalenessMessageDTO($notes, $all, self::EFFECTIVE);
        $client->sendRtStaleness($freeze, $freeze->toJson(), preserveThaws: true);
        self::assertTrue($stream->pump(new RtWorkBudget(1)));
        $this->assertFreezeCaptures($client, 1);
        $stream->receive(RtSyncStreamFrame::ack($independent->streamId, $independent->sequence, $independent->part, RtSyncStreamStatus::Applied));
        self::assertTrue($answered);
        $stream->receive(RtSyncStreamFrame::ack($head->streamId, $head->sequence, $head->part, RtSyncStreamStatus::Next));

        $source->notes->remove($reconfirmed);
        $source->notes->add(HilosProbeNote::create($reconfirmed, self::NODE, 'confirmed during preparation'));
        $current = $source->notes[$reconfirmed]->toArray();
        RtStaleness::clear($notes, [$reconfirmed]);
        $stream->send(new RtSyncCreatedSignalData($notes, $reconfirmed, $current));
        $laterWrite = $stream->outgoingRevision();
        $laterThaw = new WorkerRtStalenessMessageDTO($notes, [$reconfirmed], null);
        $client->sendRtStaleness($laterThaw, $laterThaw->toJson());
        $stream->sendSnapshot($notes, RtSnapshotScope::whole(), announcement: 4);

        for ($step = 0; $step < 8; ++$step) {
            $budget = new RtWorkBudget(1);
            self::assertTrue($stream->pump($budget));
            self::assertSame(1, $budget->usedSteps());
            self::assertCount(2, $this->messages($client), 'Fresh credit cannot send the original cut before its preparation');
        }
        $incoming = new RtSyncStreamEncoder(RtSyncStreamOperation::fromSignalData(
            new RtSyncCreatedSignalData(self::OTHER, 'incoming', [HilosProbeNote::text => 'independent']), 1,
        ));
        $incomingId = str_repeat('a', 32);
        $stream->receive(RtSyncStreamFrame::part($incomingId, 1, 0, true, $incoming->nextPart(new RtWorkBudget())));
        for ($step = 0; $step < 32 && count($this->messages($client)) === 2; ++$step) {
            $stream->pump(new RtWorkBudget(8));
        }
        $prefix = $this->messages($client);
        self::assertCount(3, $prefix);
        self::assertSame($incomingId, $prefix[2]->frame->streamId);
        self::assertSame(RtSyncStreamStatus::Applied, $prefix[2]->frame->status);
        $this->assertFreezeCaptures($client, 1);

        for ($step = 0; $step < self::MAX_PASSES && count($this->messages($client)) === 3; ++$step) {
            $stream->pump(new RtWorkBudget(32));
        }
        self::assertCount(4, $this->messages($client), 'The preceding multipart write can resume once preparation is ready');
        $this->assertFreezeCaptures($client, 0);

        $objects = $this->drain($client, $stream);
        $cuts = array_values(array_filter($objects, static fn (array $object): bool =>
            $object[RtSyncStreamOperation::FIELD_SIGNAL_TYPE] === RtSyncStreamSnapshot::SIGNAL_TYPE));
        self::assertSame([1, 2, 3, 4], array_column($cuts, RtSyncStreamSnapshot::FIELD_ANNOUNCEMENT));
        self::assertSame($lastCut, $cuts[2][RtSyncStreamOperation::FIELD_REVISION]);
        self::assertSame([$reconfirmed => $original], $cuts[2][RtSyncStreamSnapshot::FIELD_ROWS]);
        self::assertSame(array_fill_keys($all, self::OLD), $cuts[0][RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
        self::assertSame(array_fill_keys($halves['early'], self::EFFECTIVE), $cuts[1][RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
        $moments = array_fill_keys($all, self::EFFECTIVE);
        $moments[$reconfirmed] = self::OLD;
        self::assertSame($moments, $cuts[2][RtSyncStreamSnapshot::FIELD_STALE_ROWS]);
        self::assertSame($laterWrite + 1, $cuts[3][RtSyncStreamOperation::FIELD_REVISION]);
        self::assertSame([$reconfirmed => $current], $cuts[3][RtSyncStreamSnapshot::FIELD_ROWS]);
        self::assertSame([], $cuts[3][RtSyncStreamSnapshot::FIELD_STALE_ROWS]);

        $messages = $this->messages($client);
        $thaws = array_keys(array_filter($messages, static fn (WorkerDTO $dto): bool =>
            $dto instanceof WorkerRtStalenessMessageDTO && $dto->since === null));
        self::assertCount(3, $thaws);
        foreach (array_values($halves) as $index => $ids) {
            $cut = $cuts[$index + 1][RtSyncStreamOperation::FIELD_REVISION];
            $thaw = $thaws[$index];
            self::assertSame($ids, $messages[$thaw]->stateIds);
            self::assertSame($cut - 1, $messages[$thaw - 1]->frame->sequence);
            self::assertSame($cut, $messages[$thaw + 1]->frame->sequence);
        }

        $tail = array_slice($messages, -7);
        self::assertSame([$lastCut, self::EFFECTIVE, self::EFFECTIVE, self::EFFECTIVE, $laterWrite, null, $laterWrite + 1], array_map(
            static fn (WorkerDTO $dto): int|float|null => $dto instanceof WorkerRtSyncStreamDTO ? $dto->frame->sequence : $dto->since,
            $tail,
        ));
        $after = array_slice($tail, 1, 3);
        $recovered = [];
        foreach ($after as $notice) {
            self::assertInstanceOf(WorkerRtStalenessMessageDTO::class, $notice);
            self::assertSame(self::EFFECTIVE, $notice->since);
            array_push($recovered, ...$notice->stateIds);
        }
        self::assertSame($all, $recovered);
    }

    /**
     * @param WorkerClient $client Physical link that owns the pending thaw reads
     * @param int $count Number of ordinary notices that still hold their captures
     */
    private function assertFreezeCaptures(WorkerClient $client, int $count): void
    {
        $notes = WorkerClientFreezeRtContext::NOTES;
        $marks = new ReflectionProperty(RtStaleness::class, 'frozen')->getValue();
        $thaws = new ReflectionProperty(RtWorkerThawTurns::class, 'captures')->getValue($client->rtSyncStream()->workerThawTurns());
        self::assertCount($count, $marks[$notes]->reads ?? []);
        self::assertCount($count, $thaws);
    }

    /** @return WorkerClient Real sender on a socket pair; all stream work waits for the case */
    private function worker(): WorkerClient
    {
        $sockets = [];
        $this->assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $sockets));
        $this->peers[] = $sockets[1];
        $manager = new WorkerClientFreezeAgentManager();
        $server = new ReflectionClass(WorkerClientFreezeServer::class)->newInstanceWithoutConstructor();
        new ReflectionProperty(WorkerServer::class, 'agentManager')->setValue($server, $manager);
        $client = new WorkerClient($sockets[0], $manager, $server);
        $client->setRtSyncStreamWake(static function (): void {});
        $this->clients[] = $client;

        return $client;
    }

    /**
     * @param WorkerClient $client Connection whose actual write buffer is read
     * @return list<WorkerDTO> Decoded transport frames, without writing to the socket
     */
    private function messages(WorkerClient $client): array
    {
        $buffer = new ReflectionProperty(AbstractClient::class, 'writeBuffer')->getValue($client);

        return array_map(WorkerDTO::factoryWorkerDTO(...), array_values(array_filter(explode("\n", $buffer))));
    }

    /**
     * @param WorkerClient $client Connection whose first part must still wait, except in the started case
     * @param RtSyncStreamChannel $stream Link being encoded
     * @param string $boundary Exact buffer boundary to stop at
     */
    private function pause(WorkerClient $client, RtSyncStreamChannel $stream, string $boundary): void
    {
        if ($boundary === 'head') {
            $stream->pump(new RtWorkBudget(1, 4096));
        } else {
            $reached = false;
            for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
                $snapshot = new ReflectionProperty(RtSyncStreamChannel::class, 'sending')->getValue($stream);
                // Resuming the cut's own wait takes a step before the cut can use its allowance.
                $steps = $snapshot instanceof RtSyncStreamSnapshot && !$snapshot->isReadOut() ? 2 : 1;
                $stream->pump(new RtWorkBudget($steps, 4096));
                if ($boundary === 'started') {
                    $messages = $this->messages($client);
                    if ($messages !== []) {
                        $this->assertInstanceOf(WorkerRtSyncStreamDTO::class, $messages[0]);
                        $this->assertFalse($messages[0]->frame->final);
                        $reached = true;
                        break;
                    }
                }
                $encoder = new ReflectionProperty(RtSyncStreamChannel::class, 'encoder')->getValue($stream);
                if ($encoder === null) {
                    continue;
                }
                $buffer = new ReflectionProperty(RtSyncStreamEncoder::class, 'buffer')->getValue($encoder);
                $prefix = '"' . RtSyncStreamSnapshot::FIELD_STALE_ROWS . '":';
                if (!str_contains($buffer, $prefix)) {
                    continue;
                }
                $metadata = substr($buffer, strpos($buffer, $prefix) + strlen($prefix));
                $reached = match ($boundary) {
                    'middle' => str_contains($metadata, '"' . self::KEPT_A . '"') && !str_contains($metadata, '"' . self::KEPT_B . '"'),
                    'tail' => str_contains($metadata, '"' . self::KEPT_B . '"'),
                    'empty-tail' => $metadata === '',
                    default => false,
                };
                if ($boundary === 'tail') {
                    $snapshot = new ReflectionProperty(RtSyncStreamChannel::class, 'sending')->getValue($stream);
                    $reached = $reached && substr_count($metadata, ':') === count($snapshot->staleRows());
                }
                if ($reached) {
                    break;
                }
            }
            $this->assertTrue($reached, 'The requested encoder boundary is reached with structural steps');
        }
        $this->assertInstanceOf(RtSyncStreamEncoder::class, new ReflectionProperty(RtSyncStreamChannel::class, 'encoder')->getValue($stream));
        $this->assertSame($boundary === 'started' ? 0 : -1, new ReflectionProperty(RtSyncStreamChannel::class, 'sentPart')->getValue($stream));
        if ($boundary !== 'started') {
            $this->assertSame([], $this->messages($client));
        }
    }

    /**
     * @param WorkerClient $client Connection to collect frames from
     * @param RtSyncStreamChannel $stream Sending link to pump and answer
     * @return list<array<string, mixed>> Logical operations assembled from their actual parts
     */
    private function drain(WorkerClient $client, RtSyncStreamChannel $stream): array
    {
        $read = 0;
        $bytes = [];
        $objects = [];
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $stream->pump(new RtWorkBudget(32, 4096));
            $messages = $this->messages($client);
            while ($read < count($messages)) {
                $dto = $messages[$read++];
                if (!$dto instanceof WorkerRtSyncStreamDTO || $dto->frame->isAnswer()) {
                    continue;
                }
                $part = $dto->frame;
                $key = $part->streamId . ':' . $part->sequence;
                if ($part->part === 0) {
                    $bytes[$key] = '';
                }
                $bytes[$key] .= $part->data;
                if ($part->final) {
                    $objects[] = json_decode($bytes[$key], true, flags: JSON_THROW_ON_ERROR);
                }
                $stream->receive(RtSyncStreamFrame::ack($part->streamId, $part->sequence, $part->part,
                    $part->final ? RtSyncStreamStatus::Applied : RtSyncStreamStatus::Next));
            }
            if ($stream->isIdle()) {
                return $objects;
            }
        }
        $this->fail('The stream must finish under bounded passes');
    }
}

/** Minimal roster; the test creates no agents. */
final class WorkerClientFreezeAgentManager extends AgentManagerDaemon
{
    /**
     * @param RtSyncStreamOperation $operation Independent worker write
     * @param Closure(bool, ?SignalDispatch): void $settled Acknowledgement for the write
     * @param ?SignalDispatch $origin Causal dispatch of the worker write, when present
     */
    public function handleWorkerRtSyncStream(RtSyncStreamOperation $operation, Closure $settled, ?SignalDispatch $origin = null): void
    {
        $settled(true, $origin);
    }

    /**
     * @param string $agentType Unused agent type
     * @param ?string $agentIndex Unused instance
     * @return AgentDaemonInterface No agent is started by these cases
     */
    protected function createAgentDaemon(string $agentType, ?string $agentIndex): AgentDaemonInterface
    {
        throw new LogicException('This fixture starts no agents');
    }
}

/** Source of one link's pinned rows, independent of the master freshness store. */
final class WorkerClientFreezeRtContext extends RtContext
{
    public const string NOTES = 'freezeNotes';
    public readonly HilosProbeNotes $notes;

    /** Registers the probe source and its normal view. */
    public function configure(): void
    {
        $this->notes = HilosProbeNotes::init();
        $this->_stateCollections[self::NOTES] = $this->notes;
        $this->setRepresent(self::NOTES, ViewHilosProbeNotes::class, HilosProbeNotesActions::class, HilosProbeNoteActions::class);
    }
}

/** No listener is opened by the socket-pair fixture. */
final class WorkerClientFreezeServer extends WorkerServer
{
    /** This fixture never starts a listener. */
    protected function onStart(): void
    {
    }
}

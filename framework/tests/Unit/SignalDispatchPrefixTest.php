<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Daemon\AgentManagerDaemon;
use Hilos\Core\Daemon\AgentSignalHold;
use Hilos\Core\Daemon\AgentSignalHolds;
use Hilos\Core\Daemon\ParkedAgentSignal;
use Hilos\Core\Daemon\SignalDispatch;
use Hilos\Core\Daemon\SignalDispatchHost;
use Hilos\Core\Daemon\SignalDispatchIntake;
use Hilos\Core\Daemon\SignalDispatchObservers;
use Hilos\Core\Daemon\SignalDispatchOrigins;
use Hilos\Core\Daemon\SignalDispatchPrefix;
use Hilos\Core\Daemon\SignalDispatcher;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\LocalClientSignalBatch;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Socket\Server\WorkerServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakMap;
use WeakReference;

/** Finite metadata invariants; native fixtures own the actual master/server shutdown ordering. */
final class SignalDispatchPrefixTest extends TestCase
{
    public function testCapturedInputFinishesWithoutWaitingForContinuousNewIntake(): void
    {
        $router = new SignalRouter();
        $this->queue($router, 'first');
        $this->queue($router, 'last');
        $intake = new SignalDispatchIntake(1, $router);
        $prefix = new SignalDispatchPrefix(1, $intake, [], 0, 0, 0);
        $holds = new AgentSignalHolds();
        for ($position = 1; $position <= 2; $position++) {
            $signal = $intake->consumeSignal();
            self::assertNotNull($signal);
            $dispatch = $this->cursor($signal);
            $dispatch->intakeId = $intake->id;
            $dispatch->inputPosition = $intake->consumed;
            $prefix->track($dispatch);
            $this->queue($router, 'new-' . $position);
            $dispatch->runPortion(64);
            $prefix->settle($dispatch);
        }
        self::assertFalse($prefix->includesInput(1, 3));
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertSame(2, $router->getQueuedSignalCount());
        $prefix->completeAfterAccounting();
        self::assertTrue($prefix->complete);
    }

    public function testGeneratedChildInputDoesNotGiveUnrelatedLaterInputPrefixOwnership(): void
    {
        $router = new SignalRouter();
        $intake = new SignalDispatchIntake(1, $router);
        $prefix = new SignalDispatchPrefix(1, $intake, [], 0, 0, 0);
        $this->queue($router, 'unrelated');
        $this->queue($router, 'child');
        $this->queue($router, 'later');
        $prefix->addChildren($intake->router, 2, 2);
        $unrelated = $this->cursor($intake->consumeSignal());
        $unrelated->intakeId = 1;
        $unrelated->inputPosition = 1;
        self::assertFalse($prefix->track($unrelated));
        $this->validate($prefix, new AgentSignalHolds());
        self::assertFalse($prefix->isReadyForAccounting());
        $child = $this->admit($intake);
        $child->intakeId = 1;
        $child->inputPosition = 2;
        self::assertTrue($prefix->track($child));
        $child->runPortion(64);
        $prefix->settle($child);
        $this->validate($prefix, new AgentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertSame('later', $router->getNextQueuedSignal()->signalName->getName());
    }

    public function testReplayedChildWindowsKeepTheirPhysicalOrderAndLatestEnd(): void
    {
        $fifo = new SignalRouter();
        $reader = new SignalDispatchIntake(2, $fifo);
        $prefix = new SignalDispatchPrefix(1, new SignalDispatchIntake(1, new SignalRouter()), [], 0, 0, 0);
        foreach (['first', 'unrelated', 'last', 'later'] as $name) {
            $this->queue($fifo, $name);
        }
        $prefix->addChildren($fifo, 3, 3);
        $prefix->addChildren($fifo, 1, 1);
        $prefix->addChildren($fifo, 1, 1);
        self::assertTrue($prefix->includesChild($fifo, 1));
        self::assertFalse($prefix->includesChild($fifo, 2));
        $this->admit($reader)->runPortion(2);
        $this->validate($prefix, new AgentSignalHolds());
        self::assertFalse($prefix->isReadyForAccounting());
        $unrelated = $this->admit($reader);
        self::assertFalse($prefix->track($unrelated));
        $unrelated->runPortion(2);
        $last = $this->admit($reader);
        self::assertTrue($prefix->track($last));
        $last->runPortion(2);
        $this->validate($prefix, new AgentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertSame(1, $fifo->getQueuedSignalCount());
    }

    public function testActiveLifetimeBlocksCompletionWithoutPinningItsCompletedPayload(): void
    {
        $prefix = new SignalDispatchPrefix(1, new SignalDispatchIntake(1, new SignalRouter()), [], 0, 0, 0);
        $signal = $this->signal('active');
        $payload = WeakReference::create($signal->data);
        $dispatch = $this->cursor($signal);
        unset($signal);
        $prefix->captureActive($dispatch);
        self::assertFalse($prefix->hasRunnableValidation());
        $dispatch->runPortion(1);
        self::assertTrue($dispatch->hasWork());
        self::assertFalse($prefix->isReadyForAccounting());
        $dispatch->runPortion(64);
        self::assertNull($payload->get(), 'Prefix memory must not retain completed envelopes');
        $prefix->settle($dispatch);
        $this->validate($prefix, new AgentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
    }

    public function testAnActiveReleasedJournalRemainsABlockerUntilItsActualSettlement(): void
    {
        $holds = new AgentSignalHolds();
        $hold = $holds->add(new ParkedAgentSignal($this->signal('held'), 'journal', 0.0, false));
        $worker = new PrefixMetadataWorkerServer();
        $prefix = new SignalDispatchPrefix(1, new SignalDispatchIntake(1, new SignalRouter()), [], $hold->id, 0, 0, $worker, 3);
        $holds->release($hold->id);
        $dispatch = $this->cursor($hold->getSignal());
        $holds->begin($hold->id, $dispatch);
        self::assertSame(0, $holds->getParkedCount());
        $this->validate($prefix, $holds);
        self::assertFalse($prefix->isReadyForAccounting());
        self::assertFalse($prefix->hasRunnableValidation(), 'An unchanged blocked journal is not runnable');
        $dispatch->runPortion(64);
        $holds->settle($hold->id);
        $prefix->noteHoldChanged($hold);
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
    }

    public function testLateDiscoveryVisitsOneLiveMembershipPerStepAcrossRepeatedIntakes(): void
    {
        $fifo = new SignalRouter();
        $this->queue($fifo, 'root');
        $retired = new SignalDispatchIntake(1, $fifo);
        $parent = $this->admit($retired);
        $holds = new AgentSignalHolds();
        $live = [];
        for ($i = 0; $i < 192; $i++) {
            $hold = $holds->add(new ParkedAgentSignal($parent->getSignal(), 'owner-' . $i, 0.0, false), origin: $parent);
            if ($i % 3 === 0) {
                $holds->settle($hold->id);
            } else {
                $live[] = $hold->id;
            }
        }
        $parent->runPortion(2);
        $retired->retire();
        $current = new SignalDispatchIntake(2, $fifo);
        $prefix = new SignalDispatchPrefix(1, $current, [spl_object_id($fifo->dispatchOrigins()) => $retired->physicalBoundary()], 0, 0, 0);
        $observed = new ReflectionProperty($prefix, 'observedHolds');
        self::assertNull($observed->getValue($prefix), 'Capturing the tail performs no hold visits');
        $foreign = new AgentSignalHolds();
        $probes = new ReflectionProperty($prefix, 'discovery');
        for ($step = 0; $step < count($live); $step++) {
            $prefix->advanceValidation($foreign);
            self::assertCount($step + 1, $observed->getValue($prefix), 'Each discovery share visits exactly one live obligation');
        }
        for ($step = 0; $step < 4; $step++) {
            $prefix->advanceValidation($foreign);
        }
        self::assertSame([], $probes->getValue($prefix), 'Two assignments of this FIFO share the same finite scan');
        $this->validate($prefix, $foreign);
        self::assertTrue($prefix->isReadyForAccounting());
    }

    /** @param bool $current Whether another reader froze this prefix's current assignment */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testDiscoveryStepsExcludeTheSuffixEvenWhenThePriorIndexOpensLater(bool $current): void
    {
        $fifo = new SignalRouter();
        $intake = new SignalDispatchIntake(1, $fifo);
        $this->queue($fifo, 'root');
        $parent = $this->admit($intake);
        $holds = new AgentSignalHolds();
        $early = $holds->add(new ParkedAgentSignal($parent->getSignal(), 'journal', 0.0, false), origin: $parent);
        $parent->runPortion(2);
        $intake->retire();
        $next = new SignalDispatchIntake(2, $fifo);
        $boundary = $current ? $intake : new SignalDispatchIntake(3, new SignalRouter());
        $prior = $current ? [] : [spl_object_id($fifo->dispatchOrigins()) => $intake->physicalBoundary()];
        $prefix = new SignalDispatchPrefix(1, $boundary, $prior, 0, 0, 0, new PrefixMetadataWorkerServer(), 3);
        $this->queue($fifo, 'suffix');
        $later = $this->admit($next);
        for ($i = 0; $i < 256; $i++) {
            $holds->add(new ParkedAgentSignal($later->getSignal(), 'suffix-' . $i, 0.0, false), origin: $later);
        }
        $later->runPortion(2);
        $foreign = new AgentSignalHolds();
        for ($step = 0; $step < 12 && $prefix->hasRunnableValidation(); $step++) {
            $prefix->advanceValidation($foreign);
        }
        self::assertFalse($prefix->hasRunnableValidation(), 'Discovery spent its steps only on the accepted physical range');
        self::assertFalse($prefix->isReadyForAccounting(), 'The single original journal still owes its terminal');
        $holds->settle($early->id);
        $this->validate($prefix, $foreign);
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertSame(256, $holds->getParkedCount());
    }

    public function testEarlierInheritanceReachesThePrefixBehindItsCursorAndBeyondItsCohort(): void
    {
        $fifo = new SignalRouter();
        $intake = new SignalDispatchIntake(1, $fifo);
        $this->queue($fifo, 'accepted');
        $intake->consumeSignal();
        $intake->retire();
        $index = $fifo->dispatchOrigins();
        $cursors = [];
        foreach ([2, 1] as $position) {
            $cursor = $this->cursor($this->signal('effect'));
            $cursor->origins = new SignalDispatchOrigins($cursor);
            $cursor->origins->record($index, $position);
            $cursors[] = $cursor;
        }
        $prefix = new SignalDispatchPrefix(1, $intake, [], 0, 0, 0);
        $holds = new AgentSignalHolds();
        $prefix->advanceValidation($holds);
        self::assertFalse($prefix->includesDispatch($cursors[0]));
        self::assertTrue($prefix->includesDispatch($cursors[1]));
        $new = $this->cursor($this->signal('later'));
        $new->origins = new SignalDispatchOrigins($new);
        $new->origins->record($index, 2);
        foreach ([$cursors[0], $new] as $cursor) {
            $cursor->origins->inherit($cursors[1]);
            self::assertTrue($prefix->includesDispatch($cursor));
        }
        foreach ($cursors as $cursor) {
            $cursor->runPortion(2);
        }
        $this->validate($prefix, $holds);
        self::assertFalse($prefix->isReadyForAccounting());
        $new->runPortion(2);
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
    }

    /** @param bool $fail Whether accounting finishes by failing the captured boundary */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalBoundaryDropsItsRouterAndLiveObservers(bool $fail): void
    {
        $fifo = new SignalRouter();
        $reference = WeakReference::create($fifo);
        $intake = new SignalDispatchIntake(1, $fifo);
        $this->queue($fifo, 'original');
        $parent = $this->admit($intake);
        $holds = new AgentSignalHolds();
        $hold = $holds->add(new ParkedAgentSignal($parent->getSignal(), 'journal', 0.0, false), origin: $parent);
        $parent->runPortion(2);
        $index = $fifo->dispatchOrigins();
        $prefix = new SignalDispatchPrefix(1, $intake, [], 0, 0, 0);
        $this->validate($prefix, new AgentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
        unset($intake, $fifo);
        self::assertNull($reference->get(), 'The physical claim is drained while the browser still observes the hold');
        if ($fail) {
            $prefix->fail();
        } else {
            $prefix->completeAfterAccounting();
        }
        $registrations = new ReflectionProperty(SignalDispatchObservers::class, 'registrations');
        self::assertCount(0, $registrations->getValue(new ReflectionProperty($index, 'prefixes')->getValue($index)));
        self::assertCount(0, $registrations->getValue(new ReflectionProperty($hold, 'prefixes')->getValue($hold)));
    }

    /** @param bool $fail Whether a new stop replaces the original before its accounting */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalUnsubscriptionSharesMasterPortionsWithReadyInput(bool $fail): void
    {
        $fifo = new SignalRouter();
        $original = WeakReference::create($fifo);
        $host = $this->createStub(SignalDispatchHost::class);
        $host->method('mayContinueSignalDispatch')->willReturn(true);
        $reader = new SignalDispatcher($host);
        $reader->assignSignalRouter($fifo);
        $holds = new AgentSignalHolds();
        $live = [];
        for ($i = 0; $i < 160; $i++) {
            $this->queue($fifo, 'original');
            $parent = $this->admit($reader->retainedState()->intake);
            $live[] = $holds->add(new ParkedAgentSignal($parent->getSignal(), 'journal-' . $i, 0.0, false), origin: $parent);
            $parent->runPortion(2);
        }
        $generation = 1;
        $workers = $this->createStub(WorkerServer::class);
        $workers->method('pendingStopDispatch')->willReturnCallback(static function () use (&$generation): int { return $generation; });
        $workers->method('isStopDispatchAgent')->willReturnCallback(static fn(int $at): bool => $at === 2);
        $reader->captureSignalDispatchPrefixes($fail ? $workers : null, !$fail);
        $prefix = $fail ? $reader->retainedState()->stop : $reader->retainedState()->browsers;
        $this->validate($prefix, $reader->agentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
        $registrations = new ReflectionProperty(AgentSignalHold::class, 'prefixes');
        $count = static fn(SignalDispatchPrefix $observer): int => count(array_filter($live,
            static fn(AgentSignalHold $hold): bool => $registrations->getValue($hold)?->tail($observer) !== null));
        self::assertSame(160, $count($prefix));

        $next = new SignalRouter();
        $reader->assignSignalRouter($next);
        unset($fifo);
        $agents = $this->createStub(AgentManagerDaemon::class);
        $loop = new EventLoop();
        $reader->attachEventLoop($loop, null, $agents, null);
        try {
            $loop->tick();
            self::assertFalse($loop->hasReadyWork());
            if (!$fail) {
                $reader->dispatch(null, null, null, null, null, true);
                self::assertTrue($prefix->complete);
                self::assertTrue($loop->hasReadyWork(), 'Accounting itself wakes the retirement');
            }
            $generation++;
            $reader->captureSignalDispatchPrefixes($workers, false);
            $replacement = $reader->retainedState()->stop;
            self::assertSame($fail, $prefix->failed);
            self::assertTrue($loop->hasReadyWork());
            self::assertGreaterThanOrEqual(160 - 64, $count($prefix), 'Terminal work is bounded before any later pass');
            $successor = $this->cursor($this->signal('release'));
            $live[array_key_last($live)]->trackSuccessor($successor);
            $observers = new ReflectionProperty($successor, 'prefixes')->getValue($successor);
            self::assertNull($observers->tail($prefix), 'A hold awaiting unsubscription cannot enroll its terminal observer again');
            self::assertNotNull($observers->tail($replacement), 'The same transition belongs to the new stop');
            $successor->runPortion(2);
            $reader->detachEventLoop();
            $reader->attachEventLoop($loop, null, $agents, null);
            self::assertTrue($loop->hasReadyWork());
            $batch = new LocalClientSignalBatch(new SignalName('independent'), new SignalData(),
                (static function (): Generator { yield 1; })(), static fn() => null);
            $next->queueLocalClientSignals($batch);
            $remaining = $count($prefix);
            for ($pass = 0; $pass < 256 && $reader->hasRunnableSignalDispatch(null); $pass++) {
                $loop->tick();
                $reader->dispatch(null, null, null, null, null, false);
                $reader->wakeRemainder(null);
                $after = $count($prefix);
                self::assertLessThanOrEqual(64, $remaining - $after);
                if ($pass === 0) {
                    self::assertTrue($batch->isComplete());
                    self::assertGreaterThan(0, $after, 'The independent batch finished before terminal retirement');
                    self::assertNull($original->get(), 'A drained FIFO can leave while its holds remain observed');
                }
                if ($after > 0) {
                    self::assertTrue($loop->hasReadyWork(), 'The remaining registrations keep the workerless master runnable');
                }
                $remaining = $after;
            }
            self::assertFalse($reader->hasRunnableSignalDispatch(null));
            self::assertSame(0, $remaining);
            self::assertSame(160, $count($replacement));
            self::assertFalse($replacement->failed);
            self::assertFalse($replacement->complete);
            self::assertSame(!$fail, $prefix->complete);
            self::assertSame($fail, $prefix->failed);
            $reader->discard();
            self::assertSame(0, $count($replacement));
        } finally {
            $reader->detachEventLoop();
            $loop->close();
        }
    }

    /** @param bool $fail Whether the prefix fails or completes accounting */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTerminalLeavesEachPhysicalObserverEntryForItsRetirementStep(bool $fail): void
    {
        $reader = new SignalDispatcher($this->createStub(SignalDispatchHost::class));
        $reader->assignSignalRouter(new SignalRouter());
        $prefix = $reader->newSignalDispatchPrefix();
        $holds = new AgentSignalHolds();
        $slot = new ReflectionProperty(AgentSignalHold::class, 'prefixes');
        $sources = [];
        for ($i = 0; $i < 160; $i++) {
            $hold = $holds->add(new ParkedAgentSignal($this->signal('pending'), 'journal', 0.0, false));
            $prefix->captureHold($hold);
            $sources[] = $slot->getValue($hold);
        }
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
        // Count every native map on a source, including its owner buckets. No weak key is retained by the measurement.
        $entries = static function () use ($sources): int {
            $count = 0;
            foreach ($sources as $source) {
                foreach ((array)$source as $map) {
                    if ($map instanceof WeakMap) {
                        $count += count($map);
                        foreach ($map as $value) {
                            if ($value instanceof WeakMap) {
                                $count += count($value);
                            }
                        }
                    }
                }
            }
            return $count;
        };
        $before = $entries();
        self::assertSame(320, $before, 'One owner and one tail on every hold');
        if ($fail) {
            $prefix->fail();
        } else {
            $prefix->completeAfterAccounting();
        }
        self::assertSame($before, $entries(), 'Terminal must preserve even the weak entries until the first master step');
        foreach ($sources as $source) {
            self::assertSame([], iterator_to_array($source->members(), false));
        }
        $state = $reader->retainedState();
        for ($step = 0; $step < 256 && $state->prefixReleases !== []; $step++) {
            $state->advancePrefixRelease();
            $after = $entries();
            self::assertContains($before - $after, [0, 2], 'Each step removes at most one hold registration and its empty bucket');
            $before = $after;
        }
        self::assertSame(0, $before);
        self::assertSame([], $state->prefixReleases);
    }

    public function testTerminalWakesOnlyItsOriginalWaitersOnePerRetirementStep(): void
    {
        $prior = new SignalRouter();
        $current = new SignalRouter();
        $child = new SignalRouter();
        $host = $this->createStub(SignalDispatchHost::class);
        $owner = new SignalDispatcher($host);
        $owner->assignSignalRouter($prior);
        $this->queue($prior, 'prior');
        $owner->assignSignalRouter($current);
        $this->queue($current, 'current');
        $this->queue($child, 'child');
        $owner->captureSignalDispatchPrefixes(new PrefixMetadataWorkerServer(), false);
        $state = $owner->retainedState();
        $prefix = $state->stop;
        $this->validate($prefix, $owner->agentSignalHolds());
        $prefix->addChildren($child, 1, 1);

        $waiters = [];
        $woken = [];
        $loop = new EventLoop();
        try {
            foreach ([$current, $current, $current, $prior, $child] as $id => $fifo) {
                $waiter = new SignalDispatcher($host);
                $waiter->assignSignalRouter(new SignalRouter());
                $wake = $loop->createReadyWork(static function () use (&$woken, $id): void { $woken[] = $id; });
                new ReflectionProperty($waiter, 'signalDispatchWake')->setValue($waiter, $wake);
                $waiters[] = $waiter;
                self::assertFalse($fifo->canAdmitDispatchHead($waiter->retainedState(), $fifo !== $child));
            }
            $prefix->fail();
            $loop->tick();
            self::assertSame([0], $woken);
            $registrations = new ReflectionProperty($child, 'dispatchPrefixes')->getValue($child);
            self::assertSame(0, $registrations->tail($prefix), 'The child FIFO is still physically registered at the first wake');
            self::assertSame([], iterator_to_array($registrations->members(), false));
            self::assertTrue($prior->canAdmitDispatchHead($waiters[3]->retainedState()));
            self::assertFalse($current->canAdmitDispatchHead($waiters[0]->retainedState(), false));
            for ($step = 0; $step < 32 && $state->prefixReleases !== []; $step++) {
                $before = count($woken);
                $state->advancePrefixRelease();
                if ($loop->hasReadyWork()) {
                    $loop->tick();
                }
                self::assertLessThanOrEqual(1, count($woken) - $before);
            }
            self::assertSame([], $state->prefixReleases);
            self::assertSame([0, 1, 2, 3, 4], $woken);
            $current->wakeDispatchReaders();
            $loop->tick();
            self::assertSame([0, 1, 2, 3, 4, 0], $woken, 'The repeated wait belongs to the new snapshot');
        } finally {
            foreach ($waiters as $waiter) {
                $waiter->detachEventLoop();
            }
            $loop->close();
        }
    }

    /**
     * @param string $assignment Physical input under capture at the final generation
     * @param int $retired Number of terminal generations still awaiting their first retirement step
     */
    #[TestWith(['current', 1])]
    #[TestWith(['current', 24])]
    #[TestWith(['prior', 24])]
    #[TestWith(['return', 24])]
    public function testLiveObserverVisitsFollowOnlyThePhysicalSource(string $assignment, int $retired): void
    {
        $fifo = new SignalRouter();
        $reader = new SignalDispatcher($this->createStub(SignalDispatchHost::class));
        $reader->assignSignalRouter($fifo);
        $state = $reader->retainedState();
        $intake = $state->intake;
        $index = $this->countVisits($fifo->dispatchOrigins(), 'prefixes');
        $router = $this->countVisits($fifo, 'dispatchPrefixes');
        $children = new SignalRouter();
        $childRouter = $this->countVisits($children, 'dispatchPrefixes');
        $this->queue($children, 'before_child');
        $this->queue($children, 'child');
        $this->queue($fifo, 'active');
        $parent = $this->admit($intake);
        $cursor = $this->countVisits($parent, 'prefixes');
        $holds = new AgentSignalHolds();
        $hold = $holds->add(new ParkedAgentSignal($parent->getSignal(), 'journal', 0.0, false), origin: $parent);
        $parked = $this->countVisits($hold, 'prefixes');
        $this->queue($fifo, 'original_tail');
        if ($assignment !== 'current') {
            $reader->assignSignalRouter(new SignalRouter());
        }
        $workers = new PrefixMetadataWorkerServer();
        $replacement = new PrefixMetadataWorkerServer();
        for ($i = 0; $i <= $retired; $i++) {
            if ($assignment === 'return' && $i === $retired) {
                $reader->assignSignalRouter($fifo);
                $this->queue($fifo, 'new_tail');
            }
            $server = $assignment === 'prior' && $i % 2 === 1 ? $replacement : $workers;
            $server->generation++;
            $reader->captureSignalDispatchPrefixes($server, false);
            $prefix = $state->stop;
            $this->validate($prefix, $holds);
            $prefix->addChildren($children, 2, 2);
        }
        self::assertCount($retired, $state->prefixReleases);
        self::assertSame($fifo->dispatchTail, $router->tail($prefix));
        self::assertTrue($prefix->includesOrigin($fifo->dispatchOrigins(), $fifo->dispatchTail));
        self::assertFalse($prefix->includesOrigin($fifo->dispatchOrigins(), $fifo->dispatchTail + 1));
        foreach ([$index, $cursor, $router, $parked, $childRouter] as $source) {
            $source->visits = [];
        }

        $hold->notifyPrefixes();
        self::assertSame([$prefix->id], $parked->visits);
        $release = $this->cursor($parent->getSignal());
        $hold->trackSuccessor($release);
        $parent->trackSuccessor($release);
        $this->queue($children, 'generated');
        $parent->recordChild($children);
        self::assertTrue($prefix->includesChild($children, 3));
        $parent->runPortion(2);
        self::assertSame([$prefix->id, $prefix->id], $parked->visits);
        self::assertSame(array_fill(0, 3, $prefix->id), $cursor->visits);
        self::assertSame([$prefix->id], array_values(array_unique($index->visits)));
        self::assertCount(6, $index->visits, 'One membership and one prior-reader check per transition');
        $this->admit($intake)->runPortion(2);
        self::assertSame([$prefix->id, $prefix->id], $router->visits);
        $childIntake = new SignalDispatchIntake(1, $children);
        $before = $this->admit($childIntake);
        self::assertFalse($prefix->includesDispatch($before));
        $before->runPortion(2);
        $child = $this->admit($childIntake);
        self::assertTrue($prefix->includesDispatch($child));
        self::assertSame(array_fill(0, 4, $prefix->id), $childRouter->visits, 'Includes the rejected position before the child');
        $child->runPortion(2);
        $release->runPortion(2);

        $otherInputs = [];
        for ($i = 0; $i < $retired; $i++) {
            $otherFifo = new SignalRouter();
            $this->queue($otherFifo, 'other');
            $otherInputs[] = [$otherFifo, new SignalDispatchPrefix($i + 1, new SignalDispatchIntake(1, $otherFifo), [], 0, 0, 0)];
        }
        $independent = new SignalRouter();
        $independentIntake = new SignalDispatchIntake(1, $independent);
        $independentRouter = $this->countVisits($independent, 'dispatchPrefixes');
        $independentIndex = $this->countVisits($independent->dispatchOrigins(), 'prefixes');
        $this->queue($independent, 'retained');
        $retained = $this->admit($independentIntake);
        $holds->add(new ParkedAgentSignal($retained->getSignal(), 'independent', 0.0, false), origin: $retained);
        $retained->runPortion(2);
        $this->queue($independent, 'independent');
        $other = new SignalDispatchPrefix($prefix->id + 1, $independentIntake, [], 0, 0, 0);
        $this->queue($independent, 'suffix');
        $this->admit($independentIntake)->runPortion(2);
        $suffix = $this->admit($independentIntake);
        self::assertFalse($other->includesDispatch($suffix));
        $suffix->runPortion(2);
        self::assertSame([$other->id, $other->id], $independentRouter->visits);
        self::assertSame(array_fill(0, 4, $other->id), $independentIndex->visits, 'Includes two rejected visits beyond the captured tail');
        self::assertCount($retired, $otherInputs);
        self::assertCount($retired, $state->prefixReleases);
        $reader->discard();
    }

    /**
     * @param object $source Physical owner before its first observation
     * @param string $field Observer registrations on that owner
     * @return CountingDispatchObservers Counter at candidate lookup, before its tail or capture verdict
     */
    private function countVisits(object $source, string $field): CountingDispatchObservers
    {
        $counter = new CountingDispatchObservers();
        new ReflectionProperty($source, $field)->setValue($source, $counter);
        return $counter;
    }

    public function testReparkAndEffectHandoffKeepLateObserversUntilEachPhysicalTerminal(): void
    {
        $fifo = new SignalRouter();
        $this->queue($fifo, 'ordinary');
        $intake = new SignalDispatchIntake(1, $fifo);
        $ordinary = $this->admit($intake);
        $payload = WeakReference::create($ordinary->getSignal());
        $holds = new AgentSignalHolds();
        $foreign = new AgentSignalHolds();
        $hold = $holds->add(new ParkedAgentSignal($ordinary->getSignal(), 'journal', 0.0, false), origin: $ordinary);
        $ordinary->runPortion(2);
        $holds->release($hold->id);
        $release = $this->cursor($hold->getSignal());
        $holds->begin($hold->id, $release);
        $holds->park($hold->id, new ParkedAgentSignal($hold->getSignal(), 'journal', 0.0, false));

        $stop = new SignalDispatchPrefix(1, $intake, [], 0, 0, 0, new PrefixMetadataWorkerServer(), 3);
        $browser = new SignalDispatchPrefix(2, $intake, [], 0, 0, 0);
        $this->validate($browser, $foreign);
        self::assertFalse($browser->isReadyForAccounting(), 'The old release is still executing after repark');
        $release->runPortion(2);
        $this->validate($browser, $foreign);
        self::assertTrue($browser->isReadyForAccounting());
        $browser->completeAfterAccounting();
        $this->validate($stop, $foreign);
        self::assertFalse($stop->isReadyForAccounting(), 'This stop still owes the reparked journal');

        $effect = new SignalDispatch(null, static function (): Generator { yield; yield; });
        $hold->trackSuccessor($effect);
        $holds->settle($hold->id);
        self::assertNull($payload->get());
        $late = new SignalDispatchPrefix(3, $intake, [], 0, 0, 0);
        $this->validate($late, $foreign);
        self::assertFalse($late->isReadyForAccounting(), 'After the hold is gone, its physical input still finds the live effect');
        $this->validate($stop, $foreign);
        self::assertFalse($stop->isReadyForAccounting());
        $effect->runPortion(2);
        foreach ([$stop, $late] as $prefix) {
            $this->validate($prefix, $foreign);
            self::assertTrue($prefix->isReadyForAccounting());
        }
    }

    public function testCapturedChildHoldBlocksButUnrelatedPostPrefixTrafficDoesNot(): void
    {
        $holds = new AgentSignalHolds();
        $prefix = new SignalDispatchPrefix(7, new SignalDispatchIntake(1, new SignalRouter()), [], 0, 0, 0,
            new PrefixMetadataWorkerServer(), 3);
        $captured = $holds->add(new ParkedAgentSignal($this->signal('captured'), 'journal', 0.0, false), 7);
        $prefix->noteHoldChanged($captured);
        $this->validate($prefix, $holds);
        self::assertFalse($prefix->isReadyForAccounting());
        $late = $holds->add(new ParkedAgentSignal($this->signal('late'), 'journal', 0.0, false));
        $prefix->noteHoldChanged($late);
        self::assertFalse($prefix->hasRunnableValidation());
        $holds->settle($captured->id);
        $prefix->noteHoldChanged($captured);
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertSame($late, $holds->get($late->id));
    }

    /** @return iterable<string, array{bool}> Worker stop and independent final-browser ownership */
    public static function indexedHoldPrefixes(): iterable
    {
        yield 'worker stop' => [false];
        yield 'final browser' => [true];
    }

    /** @param bool $browser Whether the original debt belongs to the independent browser boundary */
    #[DataProvider('indexedHoldPrefixes')]
    public function testValidationVisitsOnlyOriginalHoldsAndTheirChildrenWhileUnrelatedHoldsKeepArriving(bool $browser): void
    {
        $holds = new AgentSignalHolds();
        $original = $holds->add(new ParkedAgentSignal($this->signal('original'), 'journal', 0.0, false));
        $holds->release($original->id);
        $prefix = new SignalDispatchPrefix(7, new SignalDispatchIntake(1, new SignalRouter()), [], $holds->getWatermark(), 0, 0,
            $browser ? null : new PrefixMetadataWorkerServer(), $browser ? null : 3);
        $child = $holds->add(new ParkedAgentSignal($this->signal('child'), 'journal', 0.0, false),
            $browser ? null : $prefix->id, $browser ? $prefix->id : null);
        $holds->release($child->id);
        $prefix->noteHoldChanged($child);
        for ($index = 0; $index < 1000; $index++) {
            $address = $index % 2 === 0 ? 'journal' : 'another-journal';
            $later = $holds->add(new ParkedAgentSignal($this->signal('later'), $address, 0.0, false));
            $holds->release($later->id);
        }
        for ($step = 0; $step < 8; $step++) {
            $prefix->advanceValidation($holds);
        }
        self::assertFalse($prefix->isReadyForAccounting());
        self::assertFalse($prefix->hasRunnableValidation(), 'A known original blocker needs no scan through unrelated later holds');
        foreach ([$original, $child] as $captured) {
            $holds->settle($captured->id);
            $prefix->noteHoldChanged($captured);
            for ($step = 0; $step < 8; $step++) {
                $later = $holds->add(new ParkedAgentSignal($this->signal('ongoing'), 'journal', 0.0, false));
                $holds->release($later->id);
                $prefix->noteHoldChanged($later);
                $prefix->advanceValidation($holds);
            }
            self::assertSame($captured === $child, $prefix->isReadyForAccounting(), 'The original child retains its separate debt');
        }
        self::assertTrue($holds->hasReleased());
        self::assertFalse($prefix->hasRunnableValidation());
        $prefix->completeAfterAccounting();
        self::assertTrue($prefix->complete);
        self::assertNotNull($holds->get($later->id));
    }

    public function testRetiredRouterTailDoesNotAbsorbLateInputOnTheDetachedIncarnation(): void
    {
        $oldRouter = new SignalRouter();
        $this->queue($oldRouter, 'old-prefix');
        $old = new SignalDispatchIntake(1, $oldRouter);
        $old->retire();
        $this->queue($oldRouter, 'detached-late');
        $router = new SignalRouter();
        $this->queue($router, 'new-prefix');
        $current = new SignalDispatchIntake(2, $router);
        $prefix = new SignalDispatchPrefix(1, $current, [spl_object_id($old->router->dispatchOrigins()) => $old->physicalBoundary()], 0, 0, 0);
        self::assertSame('old-prefix', $old->consumeSignal()->signalName->getName());
        self::assertNull($old->consumeSignal());
        self::assertSame('new-prefix', $current->consumeSignal()->signalName->getName());
        $this->queue($router, 'new-late');
        $this->validate($prefix, new AgentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertSame('detached-late', $oldRouter->getNextQueuedSignal()->signalName->getName());
        self::assertSame(1, $router->getQueuedSignalCount());
    }

    public function testSharedHeadCanSettleAnOverlappingTailWithoutAnotherLocalAdmission(): void
    {
        $router = new SignalRouter();
        $this->queue($router, 'original');
        $old = new SignalDispatchIntake(1, $router);
        $old->retire();
        $current = new SignalDispatchIntake(2, $router);
        $prefix = new SignalDispatchPrefix(1, $current, [spl_object_id($old->router->dispatchOrigins()) => $old->physicalBoundary()], 0, 0, 0);
        $holds = new AgentSignalHolds();
        $this->validate($prefix, $holds);
        self::assertFalse($prefix->isReadyForAccounting());
        $this->queue($router, 'later');
        self::assertSame('original', $old->consumeSignal()->signalName->getName());
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
        $late = $this->cursor($current->consumeSignal());
        $late->intakeId = $current->id;
        $late->inputPosition = $current->consumed;
        self::assertFalse($prefix->track($late));
    }

    public function testChildrenKeepTheirIncarnationAfterAnotherIntakeCrossesAChildWindow(): void
    {
        $router = new SignalRouter();
        $original = new SignalDispatchIntake(1, $router);
        $other = new SignalDispatchIntake(2, $router);
        $holds = new AgentSignalHolds();
        $prefix = new SignalDispatchPrefix(1, $original, [], 0, 0, 0);
        $this->queue($router, 'first child');
        $prefix->addChildren($original->router, 1, 1);
        $this->queue($router, 'unrelated');
        $this->queue($router, 'second child');
        $prefix->addChildren($original->router, 3, 3);
        foreach (['first child', 'unrelated'] as $name) {
            $cursor = $this->admit($other);
            self::assertSame($name, $cursor->getSignal()->signalName->getName());
            self::assertSame($name === 'first child', $prefix->track($cursor));
            $cursor->runPortion(64);
        }
        $child = $this->admit($original);
        $child->intakeId = $original->id;
        $child->inputPosition = $original->consumed;
        self::assertTrue($prefix->track($child));
        self::assertFalse($prefix->isReadyForAccounting());
        $child->runPortion(64);
        $prefix->settle($child);
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
    }

    public function testCapturedLifecycleCohortAndItsChildReplyRemainPartOfTheFinitePrefix(): void
    {
        $router = new SignalRouter();
        $intake = new SignalDispatchIntake(1, $router);
        $prefix = new SignalDispatchPrefix(1, $intake, [], 0, 0, 0, effectWatermark: 4);
        $holds = new AgentSignalHolds();
        for ($step = 0; $step < 8 && $prefix->hasRunnableValidation(); $step++) {
            $prefix->advanceValidation($holds, firstEffect: 4);
        }
        self::assertFalse($prefix->isReadyForAccounting());
        self::assertFalse($prefix->hasRunnableValidation());
        $effect = new SignalDispatch(null, static function (): Generator { yield; yield; });
        $effect->effectId = 4;
        self::assertTrue($prefix->track($effect));
        $this->queue($router, 'unrelated');
        $this->queue($router, 'refusal');
        $prefix->addChildren($intake->router, 2, 2);
        $effect->runPortion(64);
        $prefix->settle($effect);
        $this->validate($prefix, $holds);
        self::assertFalse($prefix->isReadyForAccounting());
        $intake->consumeSignal();
        $reply = $this->admit($intake);
        $reply->intakeId = 1;
        $reply->inputPosition = 2;
        self::assertTrue($prefix->track($reply));
        $late = new SignalDispatch(null, static function (): Generator { yield; yield; });
        $late->effectId = 5;
        self::assertFalse($prefix->track($late));
        $reply->runPortion(64);
        $prefix->settle($reply);
        $this->validate($prefix, $holds);
        self::assertTrue($prefix->isReadyForAccounting());
        self::assertTrue($late->hasWork());
    }

    public function testStaleStopGenerationCannotComplete(): void
    {
        $worker = new PrefixMetadataWorkerServer();
        $prefix = new SignalDispatchPrefix(1, new SignalDispatchIntake(1, new SignalRouter()), [], 0, 0, 0, $worker, 3);
        $worker->generation = 4;
        $this->validate($prefix, new AgentSignalHolds());
        self::assertFalse($prefix->isReadyForAccounting());
        $this->expectException(LogicException::class);
        $prefix->completeAfterAccounting();
    }

    public function testAFailedPrefixCannotBeAcknowledgedByALaterEmptyPass(): void
    {
        $prefix = new SignalDispatchPrefix(1, new SignalDispatchIntake(1, new SignalRouter()), [], 0, 0, 0);
        $this->validate($prefix, new AgentSignalHolds());
        self::assertTrue($prefix->isReadyForAccounting());
        $prefix->fail();
        self::assertFalse($prefix->hasRunnableValidation());
        self::assertFalse($prefix->isReadyForAccounting());
        $this->expectException(LogicException::class);
        $prefix->completeAfterAccounting();
    }

    /**
     * @param SignalDispatchPrefix $prefix Captured metadata owner
     * @param AgentSignalHolds $holds Pending payload owner
     */
    private function validate(SignalDispatchPrefix $prefix, AgentSignalHolds $holds): void
    {
        for ($step = 0; $step < 1000 && $prefix->hasRunnableValidation(); $step++) {
            $prefix->advanceValidation($holds);
        }
        self::assertFalse($prefix->hasRunnableValidation(), 'A finite metadata pass must end');
    }

    /**
     * @param SignalDispatchIntake $intake Reader accepting the physical head
     * @return SignalDispatch Original two-step delivery
     */
    private function admit(SignalDispatchIntake $intake): SignalDispatch
    {
        $cursor = $this->cursor($intake->router->dispatchEntry());
        $cursor->intakeId = $intake->id;
        $cursor->inputPosition = $intake->router->dispatchHead;
        $intake->consumeSignal($cursor);
        return $cursor;
    }

    /**
     * @param SignalDTO $signal Ordinary envelope
     * @return SignalDispatch Two bounded steps before settlement
     */
    private function cursor(SignalDTO $signal): SignalDispatch
    {
        return new SignalDispatch($signal, static function (): Generator { yield; yield; });
    }

    /**
     * @param SignalRouter $router Existing queue owner
     * @param string $marker Distinct FIFO label
     */
    private function queue(SignalRouter $router, string $marker): void
    {
        $signal = $this->signal($marker);
        $router->queueSignal($signal->signalSource, $signal->signalType, $signal->signalName, $signal->data);
    }

    /**
     * @param string $marker Distinct FIFO label
     * @return SignalDTO Ordinary process-local envelope
     */
    private function signal(string $marker): SignalDTO
    {
        return new SignalDTO(new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::AGENT_SIGNAL),
            new SignalName($marker), new SignalData());
    }
}

/** Counts physical membership checks, including a candidate rejected by the source. */
final class CountingDispatchObservers extends SignalDispatchObservers
{
    /** @var list<int> Prefix identities in lookup order */
    public array $visits = [];

    /** @inheritDoc */
    public function tail(SignalDispatchPrefix $prefix): ?int
    {
        $this->visits[] = $prefix->id;
        return parent::tail($prefix);
    }
}

/** Socket-free metadata fixture; native shutdown ordering remains the real server fixture's duty. */
final class PrefixMetadataWorkerServer extends WorkerServer
{
    public ?int $generation = 3;

    /** Leaves process and transport ownership to the existing native barrier fixtures. */
    public function __construct()
    {
    }

    /** @return ?int Current simulated owner generation */
    public function pendingStopDispatch(): ?int
    {
        return $this->generation;
    }

    /**
     * @param int $generation Exact owner generation
     * @param string $agentId Addressed agent
     * @return bool Whether the current generation waits for this journal
     */
    public function isStopDispatchAgent(int $generation, string $agentId): bool
    {
        return $generation === $this->generation && $agentId === 'journal';
    }

    /** The metadata fixture opens no listener or process pool. */
    protected function onStart(): void
    {
    }
}

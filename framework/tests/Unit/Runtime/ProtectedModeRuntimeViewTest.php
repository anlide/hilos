<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Runtime;

use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Sync\DTO\RtSyncSignalDataInterface;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeWatchdogSnapshot;
use Hilos\ProtectedMode\LocalFreezeState;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\Row\RtRowArena;
use Hilos\Runtime\Row\RtRowRole;
use Hilos\Runtime\RtRowValues;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWorkDriver;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Actions\Item\ProtectedModeRuntimeActions;
use Hilos\Runtime\View\Item\ProtectedModeRuntime;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the protected-mode runtime singleton's view layer.
 *
 * Both lockdown checks in the framework now ask this view whether a connection is frozen
 * out, and the freeze itself is written through its actions, so what is pinned here is the
 * delegate answering per phase and the five transitions leaving the row a reader can act on.
 * The verification window adds two writers of its own - a minted pass and an admitted
 * connection - and what is pinned about them is mostly where they stop being true.
 */
final class ProtectedModeRuntimeViewTest extends TestCase
{
    private const string INITIATOR_KEY = 'accept-9';

    private const string INITIATOR_SESSION_HASH = 'session-hash-9';

    private const array MAINTENANCE_NODES = [
        ['nodeId' => 'node-a', 'nodeName' => 'Node A', 'phase' => 'verifying', 'quiesced' => true,
            'isLeader' => true, 'isInitiator' => false, 'reportState' => 'current'],
        ['nodeId' => 'node-b', 'nodeName' => null, 'phase' => null, 'quiesced' => false,
            'isLeader' => false, 'isInitiator' => true, 'reportState' => 'missing'],
        ['nodeId' => 'node-c', 'nodeName' => null, 'phase' => null, 'quiesced' => null,
            'isLeader' => false, 'isInitiator' => false, 'reportState' => 'silent'],
    ];

    private ?SignalRouter $previousSignalRouter = null;

    protected function setUp(): void
    {
        $this->previousSignalRouter = Hilos::$sr;
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        Hilos::$sr = $this->previousSignalRouter;

        parent::tearDown();
    }

    public function testGenerationFlowsThroughActionsSyncDiffsAndLift(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        Hilos::$sr = $recorder = new WatchdogViewChangeRecorder();
        $freeze = $this->freeze()->withFreezeId('generation-a')->withFreezeAttemptId('attempt-a');
        $view->actions->enterActivating($freeze, self::INITIATOR_KEY);
        $this->assertSame('generation-a', $view->freezeId);
        $this->assertSame('generation-a', $recorder->changes[0]->row[StateProtectedModeRuntime::freezeId]);
        $this->assertSame('attempt-a', $view->freezeAttemptId);
        $this->assertSame('attempt-a', $recorder->changes[0]->row[StateProtectedModeRuntime::freezeAttemptId]);

        $row = $view->toArray();
        $replica = StateProtectedModeRuntime::fromRow($row);
        unset($row[StateProtectedModeRuntime::freezeAttemptId]);
        $this->assertNull(StateProtectedModeRuntime::fromRow($row)->freezeAttemptId);

        $replica->applyDiff([StateProtectedModeRuntime::progressAt => 123]);
        $this->assertSame('generation-a', $replica->freezeId);
        $this->assertSame('attempt-a', $replica->freezeAttemptId);
        $replica->applyDiff([StateProtectedModeRuntime::freezeId => 'generation-b']);
        $this->assertSame('generation-b', new ProtectedModeRuntime($replica)->freezeId);
        $replica->applyDiff([StateProtectedModeRuntime::freezeId => null, StateProtectedModeRuntime::freezeAttemptId => null]);
        $this->assertNull($replica->freezeId);
        $this->assertNull($replica->freezeAttemptId);

        $view->actions->enterActive();
        $view->actions->enterVerifying();
        $this->assertSame('generation-a', $view->freezeId);
        $this->assertSame('attempt-a', $view->freezeAttemptId);
        $view->actions->enterDeactivating();
        $this->assertSame('generation-a', $view->freezeId);
        $this->assertSame('attempt-a', $view->freezeAttemptId);
        $view->actions->enterInactive();
        $this->assertNull($view->freezeId);
        $this->assertNull($view->freezeAttemptId);
        $this->assertNull($recorder->changes[array_key_last($recorder->changes)]->row[StateProtectedModeRuntime::freezeId]);
        $this->assertNull($recorder->changes[array_key_last($recorder->changes)]->row[StateProtectedModeRuntime::freezeAttemptId]);
    }

    public function testDirectWindowAndDiskRestoreRetainGenerationUntilLift(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $this->assertNull($view->freezeId);
        $this->assertNull($view->freezeAttemptId);
        $freeze = $this->freeze()->withFreezeId('window-a')->withFreezeAttemptId('attempt-window');
        $view->actions->enterVerificationWindow($freeze, self::INITIATOR_KEY);
        $this->assertSame('window-a', $view->freezeId);
        $this->assertSame('attempt-window', $view->freezeAttemptId);

        $restored = $this->viewWithActions(StateProtectedModeRuntime::create());
        $restored->actions->restoreFromDisk(StateProtectedModeRuntime::fromRow($state->toArray()));
        $this->assertSame('window-a', $restored->freezeId);
        $this->assertSame('attempt-window', $restored->freezeAttemptId);
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $restored->phase);
        $restored->actions->enterInactive();
        $this->assertNull($restored->freezeId);
        $this->assertNull($restored->freezeAttemptId);
    }

    public function testRefreshingAnInstalledWindowPreservesLocalRightsAndItsLastProgress(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $freeze = $this->freeze()->withFreezeId('window-a');
        $view->actions->enterVerificationWindow($freeze, self::INITIATOR_KEY);
        $view->actions->issuePass('local-pass');
        $view->actions->admitSession('local-session');
        $state->applyDiff([StateProtectedModeRuntime::progressAt => 100]);

        $entryMode = StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW;
        $phase = StateProtectedModeRuntime::PHASE_VERIFYING;
        $view->actions->importLocalFreeze(new LocalFreezeState($freeze, $entryMode, $phase));
        $this->assertSame(['local-pass'], $view->passHashes);
        $this->assertSame(['local-session'], $view->admittedSessionTokenHashes);
        $this->assertSame(100, $view->progressAt);

        $view->actions->importLocalFreeze(new LocalFreezeState($freeze->withFreezeId('window-b'), $entryMode, $phase));
        $this->assertSame([], $view->passHashes);
        $this->assertSame([], $view->admittedSessionTokenHashes);
    }

    public function testProgressEpochTracksTheLocalFreezeContext(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $freeze = $this->freeze()->withFreezeId('generation-a');
        $view->actions->enterActivating($freeze, self::INITIATOR_KEY);
        $this->assertNull($view->progressEpoch);
        Hilos::$sr = $recorder = new WatchdogViewChangeRecorder();

        $view->actions->updateProgressEpoch('epoch-a');
        $view->actions->updateProgressEpoch('epoch-a');
        $this->assertCount(1, $recorder->changes);
        $this->assertSame([StateProtectedModeRuntime::progressEpoch => 'epoch-a'], $recorder->changes[0]->row);
        $view->actions->enterActive();
        $view->actions->enterVerifying();
        $this->assertSame('epoch-a', $view->progressEpoch);
        $imported = new LocalFreezeState(
            $freeze, StateProtectedModeRuntime::ENTRY_MODE_FREEZE, StateProtectedModeRuntime::PHASE_ACTIVE,
        );
        $view->actions->importLocalFreeze($imported);
        $this->assertSame('epoch-a', $view->progressEpoch);
        $view->actions->importLocalFreeze(new LocalFreezeState(
            $freeze->withFreezeId('generation-b'), $imported->entryMode, $imported->phase,
        ));
        $this->assertNull($view->progressEpoch);

        $view->actions->updateProgressEpoch('epoch-b');
        $view->actions->restoreFromDisk(StateProtectedModeRuntime::fromRow($state->toArray()));
        $this->assertNull($view->progressEpoch);
        $view->actions->updateProgressEpoch('epoch-c');
        $view->actions->enterVerificationWindow($freeze->withFreezeId('generation-c'), self::INITIATOR_KEY);
        $this->assertNull($view->progressEpoch);
        $view->actions->updateProgressEpoch('epoch-d');
        $view->actions->enterDeactivating();
        $this->assertSame('epoch-d', $view->progressEpoch);
        $view->actions->enterInactive();
        $this->assertNull($view->progressEpoch);
        $this->assertNull($recorder->changes[array_key_last($recorder->changes)]->row[StateProtectedModeRuntime::progressEpoch]);
    }

    public function testProgressEpochRoundTripsThroughNativeAndSegmentedRowsAndPatches(): void
    {
        $row = StateProtectedModeRuntime::create()->toArray();
        $legacy = $row;
        unset($legacy[StateProtectedModeRuntime::progressEpoch]);
        $codec = StateProtectedModeRuntime::create()->rowCodec();
        $this->assertNull(StateProtectedModeRuntime::fromRow($legacy)->progressEpoch);
        $this->assertNull(RtWorkDriver::runSynchronously($codec->restore(RtRowValues::fromNative($legacy)->reader()))->progressEpoch);

        $row[StateProtectedModeRuntime::progressEpoch] = 'epoch-a';
        $native = StateProtectedModeRuntime::fromRow($row);
        $segmented = RtWorkDriver::runSynchronously($codec->restore(RtRowValues::fromNative($row)->reader()));
        $this->assertSame('epoch-a', $native->toArray()[StateProtectedModeRuntime::progressEpoch]);
        $this->assertSame('epoch-a', $segmented->toArray()[StateProtectedModeRuntime::progressEpoch]);

        $unrelated = [StateProtectedModeRuntime::progressAt => 123];
        $native->applyDiff($unrelated);
        RtWorkDriver::runSynchronously($codec->patch($segmented, RtRowValues::fromNative($unrelated)->reader()));
        $this->assertSame('epoch-a', $native->progressEpoch);
        $this->assertSame('epoch-a', $segmented->progressEpoch);
        $out = new RtRowWriter(RtRowArena::process(), RtRowRole::Transient);
        RtWorkDriver::runSynchronously($codec->export($segmented, $out));
        $this->assertSame('epoch-a', RtWorkDriver::runSynchronously($out->finish())->toNative()[StateProtectedModeRuntime::progressEpoch]);

        $clear = [StateProtectedModeRuntime::progressEpoch => null];
        $native->applyDiff($clear);
        RtWorkDriver::runSynchronously($codec->patch($segmented, RtRowValues::fromNative($clear)->reader()));
        $this->assertNull($native->progressEpoch);
        $this->assertNull($segmented->progressEpoch);
    }

    public function testAnInactiveFreezeLocksNobodyOut(): void
    {
        $state = StateProtectedModeRuntime::create();

        $this->assertFalse(new ProtectedModeRuntime($state)->locksOut('any-key', null));
    }

    public function testAFrozenNodeLocksTheInitiatorOutWithEveryoneElse(): void
    {
        $view = $this->frozenView();

        $this->assertTrue($view->locksOut(self::INITIATOR_KEY, null));
        $this->assertTrue($view->locksOut('accept-1', null));
        // A connection with no key of its own is not the initiator either.
        $this->assertTrue($view->locksOut(null, null));
    }

    public function testEveryTabOfTheInitiatorSessionWaitsOutTheFreezeTogether(): void
    {
        $view = $this->frozenView(self::INITIATOR_SESSION_HASH);

        // The tab that asked, by its accept key, and the reload that replaced it, by its session:
        // both halves name the same operator, and while the node is frozen both halves wait. That
        // is the point of the leaf - two tabs of one person must not disagree about the screen.
        $this->assertTrue($view->locksOut(self::INITIATOR_KEY, self::INITIATOR_SESSION_HASH));
        $this->assertTrue($view->locksOut('accept-reloaded', self::INITIATOR_SESSION_HASH));
        $this->assertTrue($view->locksOut('accept-stranger', 'session-hash-stranger'));
    }

    public function testEveryTabOfTheInitiatorSessionIsLetInOnceTheWindowOpens(): void
    {
        // Same two halves one phase later: the system is live again, so both carry the operator
        // back in at once and neither tab needs an F5 the other did not need.
        $view = $this->verifyingView(self::INITIATOR_SESSION_HASH);

        $this->assertFalse($view->locksOut(self::INITIATOR_KEY, self::INITIATOR_SESSION_HASH));
        $this->assertFalse($view->locksOut('accept-reloaded', self::INITIATOR_SESSION_HASH));
        $this->assertTrue($view->locksOut('accept-stranger', 'session-hash-stranger'));
    }

    public function testAFreezeWithNoInitiatorSessionLocksOutEverySessionlessConnection(): void
    {
        // A CLI or scheduled operation records no session, and a connection carrying no cookie
        // hashes to null too: letting those two nulls meet would open the node to everybody.
        $view = $this->frozenView();

        $this->assertTrue($view->locksOut('accept-1', null));
        $this->assertTrue($view->locksOut(null, null));
        $this->assertTrue($view->locksOut('accept-1', self::INITIATOR_SESSION_HASH));
    }

    public function testEnterInactiveForgetsTheInitiatorSessionToo(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze()->withInitiatorSessionTokenHash(self::INITIATOR_SESSION_HASH), self::INITIATOR_KEY);

        $view->actions->enterInactive();

        // A session hash left standing would outlive the operation that earned it by as long as
        // the browser keeps its cookie - a far longer privilege than a stale accept key.
        $this->assertNull($view->initiatorSessionTokenHash);
        $this->assertFalse($view->locksOut('accept-1', self::INITIATOR_SESSION_HASH));
    }

    public function testEnterActivatingRecordsTheFreezeAndItsInitiator(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);

        $view->actions->enterActivating($this->freeze()->withInitiatorSessionTokenHash(self::INITIATOR_SESSION_HASH), self::INITIATOR_KEY);

        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
        $this->assertSame(self::INITIATOR_SESSION_HASH, $view->initiatorSessionTokenHash);
        $this->assertSame('restore', $view->operation);
        $this->assertSame(self::INITIATOR_KEY, $view->initiatorAcceptKey);
        $this->assertSame('backup', $view->initiatorAgentType);
        $this->assertSame(2, $view->initiatorAgentIndex);
        $this->assertSame('node-a', $view->initiatorNodeId);
        $this->assertNotNull($view->startedAt);
        $this->assertNull($view->activatedAt);
        $this->assertTrue($view->enteredFromBrowser);
    }

    public function testDirectWindowRecordsBrowserOrConsoleAndLiftClearsTheOrigin(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());

        $view->actions->enterVerificationWindow($this->freeze(), null);
        $this->assertFalse($view->enteredFromBrowser);

        $view->actions->enterVerificationWindow(
            $this->freeze()->withInitiatorSessionTokenHash(self::INITIATOR_SESSION_HASH),
            self::INITIATOR_KEY,
        );
        $this->assertTrue($view->enteredFromBrowser);

        $view->actions->enterInactive();
        $this->assertFalse($view->enteredFromBrowser);
    }

    public function testEnterActiveStampsTheMomentEveryNodeQuiesced(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);

        $view->actions->enterActive();

        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
        $this->assertNotNull($view->activatedAt);
    }

    public function testEnterDeactivatingKeepsTheLockdownUp(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);

        $view->actions->enterDeactivating();

        $this->assertSame(StateProtectedModeRuntime::PHASE_DEACTIVATING, $view->phase);
        // Lifting is not lifted: the way out of the freeze is the lift, not the window, so this
        // phase holds every connection - the initiator's included - until the row is inactive.
        $this->assertTrue($view->locksOut('accept-1', null));
        $this->assertTrue($view->locksOut(self::INITIATOR_KEY, null));
    }

    public function testEnterInactiveForgetsTheInitiatorWithTheFreeze(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();

        $view->actions->enterInactive();

        $this->assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view->phase);
        $this->assertNull($view->operation);
        $this->assertNull($view->initiatorAcceptKey);
        $this->assertNull($view->initiatorAgentType);
        $this->assertNull($view->initiatorAgentIndex);
        $this->assertNull($view->initiatorNodeId);
        $this->assertNull($view->startedAt);
        $this->assertNull($view->activatedAt);
        // The accept key is gone with the freeze, so the ex-initiator holds no privilege.
        $this->assertFalse($view->locksOut('accept-1', null));
    }

    public function testEnterVerifyingKeepsTheInitiatorDriving(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();

        $view->actions->enterVerifying();

        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view->phase);
        // The operation is over, but the identity that ran it is what may end this phase.
        $this->assertSame('restore', $view->operation);
        $this->assertSame(self::INITIATOR_KEY, $view->initiatorAcceptKey);
        $this->assertSame('backup', $view->initiatorAgentType);
        $this->assertSame(2, $view->initiatorAgentIndex);
        $this->assertSame('node-a', $view->initiatorNodeId);
        // Nobody has a pass yet, so everyone else is still on the stub.
        $this->assertTrue($view->locksOut('accept-1', null));
    }

    public function testAPassAdmitsTheSessionThatPresentedIt(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();
        $view->actions->enterVerifying();

        $view->actions->issuePass('hash-a');
        $view->actions->issuePass('hash-b');
        $view->actions->admitSession('session-hash-1');

        $this->assertSame(['hash-a', 'hash-b'], $view->passHashes);
        $this->assertSame(['session-hash-1'], $view->admittedSessionTokenHashes);
        $this->assertTrue($view->admits('session-hash-1'));
        $this->assertFalse($view->locksOut('accept-1', 'session-hash-1'));
        $this->assertTrue($view->locksOut('accept-2', 'session-hash-2'));
    }

    public function testThePhotographedCircleIsLetInWithoutAPass(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->admitCircle(new VerifierCircleSnapshot(2, ['session-hash-circle']));
        $view->actions->enterVerifying();

        $this->assertSame(['session-hash-circle'], $view->circleSessionTokenHashes);
        $this->assertSame(2, $view->circleNamedCount);
        $this->assertTrue($view->admitsCircle('session-hash-circle'));
        $this->assertFalse($view->admits('session-hash-circle'));
        $this->assertFalse($view->locksOut('accept-1', 'session-hash-circle'));
        $this->assertTrue($view->locksOut('accept-2', 'session-hash-stranger'));
    }

    public function testTheCircleIsVoidedWhenTheWindowCloses(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->admitCircle(new VerifierCircleSnapshot(2, ['session-hash-circle']));
        $view->actions->enterVerifying();

        // A circle photographed before one database replacement says nothing about who belongs
        // inside the next one, so both ways out of the window forget it.
        $view->actions->enterActive();

        $this->assertSame([], $view->circleSessionTokenHashes);
        $this->assertSame(0, $view->circleNamedCount);

        $view->actions->enterVerifying();
        $this->assertFalse($view->admitsCircle('session-hash-circle'));
    }

    public function testTheSameSessionPresentingThePassAgainAddsNoSecondEntry(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();
        $view->actions->enterVerifying();

        // A verifier reconnecting, or opening a second tab that still remembers the code, arrives
        // with a brand new accept key and the same cookie. Without the guard the list would grow
        // by one on every one of those.
        $view->actions->admitSession('session-hash-1');
        $view->actions->admitSession('session-hash-1');

        $this->assertSame(['session-hash-1'], $view->admittedSessionTokenHashes);
    }

    public function testASecondBrowserWithTheSamePassIsAdmittedAsItsOwnEntry(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();
        $view->actions->enterVerifying();

        // The code is deliberately reusable, so a second verifier reading it over the phone is a
        // second session and a second entry - the circle is a list, not a single holder.
        $view->actions->admitSession('session-hash-1');
        $view->actions->admitSession('session-hash-2');

        $this->assertSame(['session-hash-1', 'session-hash-2'], $view->admittedSessionTokenHashes);
        $this->assertTrue($view->admits('session-hash-1'));
        $this->assertTrue($view->admits('session-hash-2'));
    }

    public function testClosingBackToActiveVoidsEveryPass(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();
        $view->actions->enterVerifying();
        $view->actions->issuePass('hash-a');
        $view->actions->admitSession('session-hash-1');

        $view->actions->enterActive();

        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVE, $view->phase);
        $this->assertSame([], $view->passHashes);
        $this->assertSame([], $view->admittedSessionTokenHashes);
        // The verifier is back on the stub with everyone else, and its session buys nothing.
        $this->assertTrue($view->locksOut('accept-1', 'session-hash-1'));
    }

    public function testANewFreezeStartsWithNoPassesWhateverTheRowHeld(): void
    {
        // The row a node re-enters a freeze on is not always an empty one: a demoted leader still
        // in the window is quiesced again by whoever took leadership, and its abandoned passes
        // would otherwise ride into the next operation and admit their holders to it.
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();
        $view->actions->enterVerifying();
        $view->actions->issuePass('hash-a');
        $view->actions->admitSession('session-hash-1');

        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);

        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $view->phase);
        $this->assertSame([], $view->passHashes);
        $this->assertSame([], $view->admittedSessionTokenHashes);
    }

    public function testLiftingTheModeVoidsEveryPass(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $view->actions->enterActive();
        $view->actions->enterVerifying();
        $view->actions->issuePass('hash-a');
        $view->actions->admitSession('session-hash-1');
        $view->actions->enterDeactivating();

        $view->actions->enterInactive();

        $this->assertSame([], $view->passHashes);
        $this->assertSame([], $view->admittedSessionTokenHashes);
    }

    public function testAWriterThatIsNotTheTruthSourceIsRefused(): void
    {
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);

        $this->expectException(RtTruthSourceWriteNotAllowedException::class);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
    }

    public function testMaintenanceNodesRoundTripDistinguishesUnpublishedEmptyAndReported(): void
    {
        $state = StateProtectedModeRuntime::create();
        $this->assertNull($state->maintenanceNodes);
        $this->assertNull(new ProtectedModeRuntime($state)->maintenanceNodes);
        $legacy = $state->toArray();
        unset($legacy[StateProtectedModeRuntime::maintenanceNodes]);
        $this->assertNull(StateProtectedModeRuntime::fromRow($legacy)->maintenanceNodes);

        foreach ([self::MAINTENANCE_NODES, [], null] as $nodes) {
            $state->applyDiff([StateProtectedModeRuntime::maintenanceNodes => $nodes]);
            $this->assertSame($nodes, $state->toArray()[StateProtectedModeRuntime::maintenanceNodes]);
            $restored = StateProtectedModeRuntime::fromRow($state->toArray());
            $this->assertSame($nodes, new ProtectedModeRuntime($restored)->maintenanceNodes);
            $restored->applyDiff([StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_VERIFYING]);
            $this->assertSame($nodes, $restored->maintenanceNodes);
        }
    }

    public function testMaintenanceNodePublicationSyncsOnlyChangesAndPreservesTheFreeze(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $before = $view->toArray();
        $recorder = new WatchdogViewChangeRecorder();
        Hilos::$sr = $recorder;

        $view->actions->updateMaintenanceNodes(self::MAINTENANCE_NODES);
        $this->assertSame([...$before, StateProtectedModeRuntime::maintenanceNodes => self::MAINTENANCE_NODES], $view->toArray());
        $this->assertCount(1, $recorder->changes);
        $this->assertSame([StateProtectedModeRuntime::maintenanceNodes => self::MAINTENANCE_NODES], $recorder->changes[0]->row);
        $view->actions->updateMaintenanceNodes(self::MAINTENANCE_NODES);
        $this->assertCount(1, $recorder->changes);

        $view->actions->updateMaintenanceNodes([]);
        $this->assertSame([], $view->maintenanceNodes);
        $view->actions->updateMaintenanceNodes(null);
        $this->assertNull($view->maintenanceNodes);
        $this->assertCount(3, $recorder->changes);
        $this->assertSame([StateProtectedModeRuntime::maintenanceNodes => null], $recorder->changes[2]->row);
    }

    public function testMaintenanceNodePublicationRefusesANonOwnerEvenForAnUnchangedNull(): void
    {
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $before = $view->toArray();
        $recorder = new WatchdogViewChangeRecorder();
        Hilos::$sr = $recorder;

        foreach ([self::MAINTENANCE_NODES, null] as $nodes) {
            try {
                $view->actions->updateMaintenanceNodes($nodes);
                $this->fail('A non-owner must not publish maintenance nodes');
            } catch (RtTruthSourceWriteNotAllowedException) {
                $this->assertSame($before, $view->toArray());
                $this->assertSame([], $recorder->changes);
            }
        }
    }

    public function testPhaseTransitionsDoNotInvalidateThePublishedNodeProjection(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $view->actions->updateMaintenanceNodes(self::MAINTENANCE_NODES);
        $view->actions->enterActivating($this->freeze(), self::INITIATOR_KEY);
        $this->assertSame(self::MAINTENANCE_NODES, $view->maintenanceNodes);
        foreach (['enterActive', 'enterVerifying', 'enterDeactivating', 'enterInactive'] as $transition) {
            $view->actions->$transition();
            $this->assertSame(self::MAINTENANCE_NODES, $view->maintenanceNodes);
        }
        $view->actions->enterVerificationWindow($this->freeze(), self::INITIATOR_KEY);
        $this->assertSame(self::MAINTENANCE_NODES, $view->maintenanceNodes);
    }

    /** @param array<mixed> $nodes Invalid projection at the serialization boundary */
    #[DataProvider('badMaintenanceNodes')]
    public function testMalformedMaintenanceNodesAreRefusedBeforeActionOrDiffWrites(array $nodes): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $state = StateProtectedModeRuntime::create();
        $view = $this->viewWithActions($state);
        $view->actions->updateMaintenanceNodes(self::MAINTENANCE_NODES);
        $before = $view->toArray();
        $recorder = new WatchdogViewChangeRecorder();
        Hilos::$sr = $recorder;

        try {
            $view->actions->updateMaintenanceNodes($nodes);
            $this->fail('A malformed projection must not be published');
        } catch (InvalidFormatException) {
            $this->assertSame($before, $view->toArray());
            $this->assertSame([], $recorder->changes);
        }
        try {
            $state->applyDiff([
                StateProtectedModeRuntime::phase => StateProtectedModeRuntime::PHASE_ACTIVE,
                StateProtectedModeRuntime::maintenanceNodes => $nodes,
            ]);
            $this->fail('A malformed projection must not partially apply a diff');
        } catch (InvalidFormatException) {
            $this->assertSame($before, $view->toArray());
        }
    }

    /** @return iterable<string, array{array<mixed>}> Invalid node-report shapes */
    public static function badMaintenanceNodes(): iterable
    {
        yield 'map' => [['node-a' => self::MAINTENANCE_NODES[0]]];
        yield 'non-row' => [['node-a']];
        foreach ([
            'nodeId' => 1,
            'phase' => 'unknown',
            'quiesced' => 1,
            'isLeader' => null,
            'isInitiator' => 'true',
            'reportState' => 'unknown',
        ] as $field => $value) {
            yield $field => [[[...self::MAINTENANCE_NODES[0], $field => $value]]];
        }
        foreach (array_keys(self::MAINTENANCE_NODES[0]) as $field) {
            $node = self::MAINTENANCE_NODES[0];
            unset($node[$field]);
            yield 'missing ' . $field => [[$node]];
        }
    }

    public function testWatchdogPublicationExposesAllSevenFieldsInOneChange(): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $recorder = new WatchdogViewChangeRecorder();
        Hilos::$sr = $recorder;

        $view->actions->updateWatchdog($this->watchdogSnapshot());

        $this->assertSame('quiesce-overdue', $view->watchdogVerdict);
        $this->assertSame(['node-b'], $view->watchdogPendingNodeIds);
        $this->assertSame(31, $view->watchdogQuiesceTimeoutSeconds);
        $this->assertSame(601, $view->watchdogSilenceTimeoutSeconds);
        $this->assertSame(901, $view->watchdogAlertIntervalSeconds);
        $this->assertSame(['ops@example.test'], $view->watchdogAlertEmails);
        $this->assertFalse($view->watchdogManualRestartIsNormal);
        $this->assertCount(1, $recorder->changes);
        $this->assertSame($this->watchdogSnapshot()->toArray(), $recorder->changes[0]->row);
    }

    public function testWatchdogPublicationRefusesANonOwnerWithoutChangingTheRow(): void
    {
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $before = $view->toArray();
        try {
            $view->actions->updateWatchdog($this->watchdogSnapshot());
            $this->fail('A non-owner must not publish the watchdog');
        } catch (RtTruthSourceWriteNotAllowedException) {
            $this->assertSame($before, $view->toArray());
        }
    }

    /**
     * @param string $field Corrupted snapshot key
     * @param mixed $value Invalid value accepted by the direct DTO constructor
     */
    #[DataProvider('badWatchdogSnapshots')]
    public function testWatchdogPublicationValidatesBeforeAnyAssignmentOrSync(string $field, mixed $value): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $view->actions->updateWatchdog($this->watchdogSnapshot());
        $before = $view->toArray();
        $recorder = new WatchdogViewChangeRecorder();
        Hilos::$sr = $recorder;

        try {
            $view->actions->updateWatchdog(new ProtectedModeWatchdogSnapshot(...[
                ...$this->watchdogSnapshot()->toArray(),
                ProtectedModeWatchdogSnapshot::watchdogVerdict => 'silent',
                ProtectedModeWatchdogSnapshot::watchdogQuiesceTimeoutSeconds => 99,
                $field => $value,
            ]));
            $this->fail('An invalid snapshot must not be partially published');
        } catch (InvalidFormatException) {
            $this->assertSame($before, $view->toArray());
            $this->assertSame([], $recorder->changes);
        }
    }

    /** @return iterable<string, array{string, mixed}> Invalid direct snapshot constructor values */
    public static function badWatchdogSnapshots(): iterable
    {
        yield 'unknown verdict' => [ProtectedModeWatchdogSnapshot::watchdogVerdict, 'unknown'];
        yield 'pending map' => [ProtectedModeWatchdogSnapshot::watchdogPendingNodeIds, ['node' => 'node-b']];
        yield 'email map' => [ProtectedModeWatchdogSnapshot::watchdogAlertEmails, ['ops' => 'ops@example.test']];
        yield 'numeric email' => [ProtectedModeWatchdogSnapshot::watchdogAlertEmails, [1]];
    }

    /** @param string $transition Freeze boundary that clears the current alarm */
    #[DataProvider('watchdogResetTransitions')]
    public function testFreezeBoundariesClearTheAlarmAndKeepEffectiveConfiguration(string $transition): void
    {
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
        $view = $this->viewWithActions(StateProtectedModeRuntime::create());
        $view->actions->updateWatchdog($this->watchdogSnapshot());
        $recorder = new WatchdogViewChangeRecorder();
        Hilos::$sr = $recorder;

        if ($transition === 'enterInactive') {
            $view->actions->enterInactive();
        } else {
            $view->actions->$transition($this->freeze(), self::INITIATOR_KEY);
        }

        $this->assertNull($view->watchdogVerdict);
        $this->assertSame([], $view->watchdogPendingNodeIds);
        $this->assertSame(31, $view->watchdogQuiesceTimeoutSeconds);
        $this->assertSame(601, $view->watchdogSilenceTimeoutSeconds);
        $this->assertSame(901, $view->watchdogAlertIntervalSeconds);
        $this->assertSame(['ops@example.test'], $view->watchdogAlertEmails);
        $this->assertFalse($view->watchdogManualRestartIsNormal);
        $this->assertCount(1, $recorder->changes);
        $this->assertArrayHasKey(StateProtectedModeRuntime::watchdogVerdict, $recorder->changes[0]->row);
        $this->assertSame([], $recorder->changes[0]->row[StateProtectedModeRuntime::watchdogPendingNodeIds]);
    }

    /** @return iterable<string, array{string}> Alarm-resetting transitions */
    public static function watchdogResetTransitions(): iterable
    {
        yield 'inactive' => ['enterInactive'];
        yield 'new freeze' => ['enterActivating'];
        yield 'direct window' => ['enterVerificationWindow'];
    }

    /** @return ProtectedModeWatchdogSnapshot Published configuration and an overdue quiesce cause */
    private function watchdogSnapshot(): ProtectedModeWatchdogSnapshot
    {
        return new ProtectedModeWatchdogSnapshot('quiesce-overdue', ['node-b'], 31, 601, 901, ['ops@example.test'], false);
    }

    /**
     * @param ?string $initiatorSessionTokenHash Session hash the freeze recognizes, or null when it names none
     * @return ProtectedModeRuntime View over a node frozen for the initiator's restore
     */
    private function frozenView(?string $initiatorSessionTokenHash = null): ProtectedModeRuntime
    {
        return $this->viewInPhase(StateProtectedModeRuntime::PHASE_ACTIVE, $initiatorSessionTokenHash);
    }

    /**
     * @param ?string $initiatorSessionTokenHash Session hash the freeze recognizes, or null when it names none
     * @return ProtectedModeRuntime View over a node whose verification window is open
     */
    private function verifyingView(?string $initiatorSessionTokenHash = null): ProtectedModeRuntime
    {
        return $this->viewInPhase(StateProtectedModeRuntime::PHASE_VERIFYING, $initiatorSessionTokenHash);
    }

    /**
     * @param string $phase Freeze phase to mount the row in
     * @param ?string $initiatorSessionTokenHash Session hash the freeze recognizes, or null when it names none
     * @return ProtectedModeRuntime View over a node in that phase, frozen for the initiator's restore
     */
    private function viewInPhase(string $phase, ?string $initiatorSessionTokenHash): ProtectedModeRuntime
    {
        $state = StateProtectedModeRuntime::fromRow([
            StateProtectedModeRuntime::phase => $phase,
            StateProtectedModeRuntime::operation => 'restore',
            StateProtectedModeRuntime::initiatorAcceptKey => self::INITIATOR_KEY,
            StateProtectedModeRuntime::initiatorSessionTokenHash => $initiatorSessionTokenHash,
            StateProtectedModeRuntime::passHashes => [],
            StateProtectedModeRuntime::admittedSessionTokenHashes => [],
            StateProtectedModeRuntime::circleSessionTokenHashes => [],
            StateProtectedModeRuntime::circleNamedCount => 0,
            StateProtectedModeRuntime::circlePhotographed => false,
            StateProtectedModeRuntime::enteredFromBrowser => false,
        ]);

        return new ProtectedModeRuntime($state);
    }

    /**
     * @return ProtectedModeQuiesceData Freeze descriptor the executor hands to the actions
     */
    private function freeze(): ProtectedModeQuiesceData
    {
        return new ProtectedModeQuiesceData('restore', 'backup', 2, 'node-a', null);
    }

    /**
     * Builds the view with its item actions wired, the way the runtime context does.
     *
     * @param StateProtectedModeRuntime $state Backing row the view wraps
     * @return ProtectedModeRuntime View whose actions are usable
     */
    private function viewWithActions(StateProtectedModeRuntime $state): ProtectedModeRuntime
    {
        $view = new ProtectedModeRuntime($state);
        $view->setItemActionsClass(ProtectedModeRuntimeActions::class);

        return $view;
    }
}

/** Records update sync frames at the router boundary. */
final class WatchdogViewChangeRecorder extends SignalRouter
{
    /** @var list<RtSyncUpdatedSignalData> Published updates for the protected-mode singleton */
    public array $changes = [];

    /**
     * @param string $signalName Queued sync signal name
     * @param RtSyncSignalDataInterface $signalData Queued sync payload
     */
    public function queueRtSyncSignal(string $signalName, RtSyncSignalDataInterface $signalData): void
    {
        if ($signalData instanceof RtSyncUpdatedSignalData && $signalData->collectionKey === StateProtectedModeRuntime::RT_ITEM) {
            $this->changes[] = $signalData;
        }
        parent::queueRtSyncSignal($signalName, $signalData);
    }
}

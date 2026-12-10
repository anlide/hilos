<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\ProtectedMode;

use Closure;
use Generator;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\ProtectedMode\DTO\ProtectedModeQuiesceData;
use Hilos\ProtectedMode\DTO\ProtectedModeStateSignalData;
use Hilos\ProtectedMode\DaemonProtectedModeExecutor;
use Hilos\ProtectedMode\FreezeDispatchBudget;
use Hilos\ProtectedMode\FreezeWindowNotification;
use Hilos\ProtectedMode\FreezeWindowSessionNotice;
use Hilos\ProtectedMode\ProtectedModeAgentFreezer;
use Hilos\ProtectedMode\ProtectedModeClientNotifier;
use Hilos\ProtectedMode\ProtectedModeInitiatorRelay;
use Hilos\ProtectedMode\ProtectedModeStubCopy;
use Hilos\ProtectedMode\VerifierCircleSnapshot;
use Hilos\Runtime\Exception\Actions\RtActionsCollectionNameNullException;
use Hilos\Runtime\Exception\TruthSource\RtTruthSourceWriteNotAllowedException;
use Hilos\Runtime\ProtectedModeAdmission;
use Hilos\Runtime\Snapshot\RtWorkBudget;
use Hilos\Runtime\State\Item\ProtectedModeRuntime as StateProtectedModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Worker\WorkerCircleWork;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for what the daemon executor tells this node's browser connections.
 *
 * A page loaded before the freeze landed hears about it exactly twice - entering and lifting -
 * and both of those frames leave nobody out: while the node is frozen there is no application for
 * the initiator to be kept in either, and after a restore its data is as stale as everyone else's.
 * The two phases in between say nothing, because the surface is already up and must stay up. The
 * verification window is where the exclusions live, and it is the one phase that speaks twice: the
 * broadcast keeps the stub up for everyone still outside, and a session frame carries the operator
 * back into the application without an F5. Beside it stands one announcement that moves no phase at
 * all - the first minted pass, which turns the waiting sentence on the stub into the code field
 * without the verifier touching anything, and reaches only the browsers the freeze still holds.
 * With no notifier registered the executor is inert, the same way it already is with no runtime
 * row mounted.
 */
final class DaemonProtectedModeExecutorNotifyTest extends TestCase
{
    private DaemonProtectedModeExecutor $executor;

    private RecordingClientNotifier $notifier;

    /** Daemon log directory the executor leaves the freeze file in (HIL-482) */
    private string $logDirectory = '';

    private ?EnvAccessor $previousEnv = null;

    protected function setUp(): void
    {
        // Every phase this executor writes is also left on disk, so these cases need a directory
        // for it: without one each transition would log a failure of the freeze store, which has
        // nothing to do with the frames asserted here.
        $this->logDirectory = (string)tempnam(sys_get_temp_dir(), 'hilos-executor-notify');
        unlink($this->logDirectory);
        mkdir($this->logDirectory);
        $this->previousEnv = isset(Hilos::$env) ? Hilos::$env : null;
        Hilos::$env = new EnvAccessor();
        putenv(EnvConstants::DAEMON_LOG_FILE->name . '=' . $this->logDirectory . '/daemon.log');

        $this->executor = new DaemonProtectedModeExecutor();
        $this->notifier = new RecordingClientNotifier();

        Hilos::$rt = new ExecutorNotifyTestRtContext();
        Hilos::$rt->mountFeatureRuntime([]);
        Hilos::$cluster = new ClusterContext();
        Hilos::$cluster->registerProtectedModeClientNotifier($this->notifier);
        RtTruthSourceRegistry::registerDaemon(StateProtectedModeRuntime::RT_ITEM);
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregisterDaemon(StateProtectedModeRuntime::RT_ITEM);
        Hilos::$rt = null;
        Hilos::$cluster = null;

        foreach ((array)glob($this->logDirectory . '/*') as $leftover) {
            unlink((string)$leftover);
        }
        rmdir($this->logDirectory);
        putenv(EnvConstants::DAEMON_LOG_FILE->name);
        Hilos::$env = $this->previousEnv;

        parent::tearDown();
    }

    public function testEnteringAnnouncesTheModeWithCopyAndExcludesNobody(): void
    {
        // Not even the browser that asked: the agents behind every page have just been stopped, so
        // the operator would be held in an application that answers nothing. Every tab they have,
        // the one they pressed Restore in included, goes to the stub - where the restore panel is
        // the thing that keeps being fed (HIL-718).
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');

        $this->assertCount(1, $this->notifier->frames);
        [$state, $excludedKey, $excludedSession] = $this->notifier->frames[0];
        $this->assertTrue($state->active);
        $this->assertSame('restore', $state->operation);
        $this->assertNotNull($state->title);
        $this->assertNotNull($state->message);
        $this->assertNull($excludedKey);
        $this->assertNull($excludedSession);
        // And nothing is said to the initiator's session on its own either: the entry has one
        // verdict and it is the same for everybody.
        $this->assertSame([], $this->notifier->sessionFrames);
    }

    public function testOnAFollowerNobodyIsExcludedEither(): void
    {
        // The initiator's connection lives on the initiator's node, so a follower has no accept
        // key to spare and no session hash to name. It arrives at the same broadcast the leader
        // makes, which is what the two nodes are supposed to agree on.
        $this->executor->enterActivating($this->freeze(), null);

        $this->assertNull($this->notifier->frames[0][1]);
        $this->assertNull($this->notifier->frames[0][2]);
    }

    public function testTheMiddlePhasesSayNothing(): void
    {
        $this->executor->enterActivating($this->freeze(), 'accept-7');
        $this->notifier->frames = [];

        $this->executor->enterActive();
        $this->executor->enterDeactivating();

        $this->assertSame([], $this->notifier->frames);
    }

    public function testLiftingAnnouncesTheModeIsOffToEveryone(): void
    {
        $this->executor->enterActivating($this->freeze(), 'accept-7');
        $this->notifier->frames = [];

        $this->executor->enterDeactivating();
        $this->executor->enterInactive();

        // Nothing yet: the frame means reload, and it waits for the roster the lift asked for.
        $this->assertSame([], $this->notifier->frames);

        $this->executor->finishLift();

        $this->assertCount(1, $this->notifier->frames);
        [$state, $excludedKey, $excludedSession] = $this->notifier->frames[0];
        $this->assertFalse($state->active);
        $this->assertNull($state->operation);
        $this->assertNull($state->title);
        $this->assertNull($state->message);
        // Neither half is spared on the way out: after a restore the initiator's data is as stale
        // as anybody else's, and this frame means reload.
        $this->assertNull($excludedKey);
        $this->assertNull($excludedSession);
    }

    public function testTheVerificationWindowKeepsTheStubUpAndOffersACodeField(): void
    {
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->notifier->frames = [];

        $this->executor->enterVerifying();

        $this->assertSame(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            Hilos::$rt?->hilosProtectedModeRuntime?->phase,
        );
        // The broadcast goes with the phase and does not wait for the roster: the locked out need
        // no agent to read it, and held back it would overtake the first-pass announcement
        // (HIL-1012). Only the operator's frame waits.
        $this->assertSame([], $this->notifier->sessionFrames);

        $this->assertCount(1, $this->notifier->frames);
        [$state, $excludedKey, $excludedSession] = $this->notifier->frames[0];
        // Still active: everyone without a pass has to keep seeing the stub. What changed is
        // only that the stub may now ask for a code.
        $this->assertTrue($state->active);
        $this->assertTrue($state->acceptsPass);
        // Open, and empty: nothing has been minted yet, so the surface says to wait instead of
        // offering a field that could take nothing.
        $this->assertFalse($state->passIssued);
        $this->assertSame('restore', $state->operation);
        $this->assertNotNull($state->title);
        // The broadcast is addressed to the locked out, and carries no sentence for a banner
        // none of them is in a position to render.
        $this->assertNull($state->bannerMessage);
        // The operator is left out of this one because the next frame says the opposite to them.
        $this->assertSame('accept-7', $excludedKey);
        $this->assertSame('session-hash-7', $excludedSession);
    }

    public function testDirectWindowKeepsAgentsRunningAndCompletesAfterCirclePhoto(): void
    {
        $freezer = new RecordingDirectWindowFreezer();
        Hilos::$cluster?->registerProtectedModeAgentFreezer($freezer);
        $this->executor->enterVerificationWindow(
            $this->freeze()->withInitiatorSessionTokenHash('session-hash-7'),
            'accept-7',
        );

        $view = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(StateProtectedModeRuntime::PHASE_VERIFYING, $view?->phase);
        $this->assertSame(StateProtectedModeRuntime::ENTRY_MODE_VERIFICATION_WINDOW, $view?->entryMode);
        $this->assertNull($view?->activatedAt);
        $this->assertNotNull($view?->startedAt);
        $this->assertSame(intdiv($view->startedAt, TimeConstants::MS_PER_SECOND), $view->progressAt);
        $this->assertSame([], $this->notifier->lockedOutFrames);
        $this->assertSame([], $this->notifier->sessionFrames);
        $this->assertFalse($view?->silencesUnstoppedWriters());
        $this->assertSame([], $freezer->calls);

        $view?->actions->admitCircle(new VerifierCircleSnapshot(2, ['session-hash-circle']));
        $view?->actions->issuePass('pass-hash');
        $this->executor->finishVerifying();

        $this->assertSame(['locked', 'state:session-hash-7', 'reassess:session-hash-7',
            'state:session-hash-circle', 'reassess:session-hash-circle'], $this->notifier->windowEvents);
        $this->assertTrue($this->notifier->lockedOutFrames[0]->active);
        $this->assertTrue($this->notifier->lockedOutFrames[0]->acceptsPass);
        $this->assertTrue($this->notifier->lockedOutFrames[0]->passIssued);
        $this->assertFalse($this->notifier->sessionFrames[0][0]->active);
        $this->assertTrue($this->notifier->sessionFrames[0][0]->passIssued);

        $this->executor->enterInactive();
        $this->executor->finishLift();
        $this->assertSame(StateProtectedModeRuntime::PHASE_INACTIVE, $view?->phase);
        $this->assertNull($view?->entryMode);
        $this->assertFalse($this->notifier->frames[0][0]->active);
        $this->assertSame([], $freezer->calls);
    }

    public function testTheWindowCarriesEveryTabOfTheOperatorBackInWithoutAReload(): void
    {
        // Nothing tore those connections down on the way into the freeze, so every tab of the
        // operator is standing on the stub and would stand there for the whole window waiting for
        // an F5 nobody told them to press. This frame is what takes them all off it at once.
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->notifier->sessionFrames = [];

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertCount(1, $this->notifier->sessionFrames);
        [$state, $sessionTokenHash] = $this->notifier->sessionFrames[0];
        $this->assertSame('session-hash-7', $sessionTokenHash);
        $this->assertFalse($state->active);
        // The row's own bit, not this session's: a client reading active: false without it takes
        // the frame for a lift and reloads itself straight back out of the window.
        $this->assertTrue($state->acceptsPass);
        // The window opens before anything is minted, and this session is not the one that mints.
        $this->assertFalse($state->passIssued);
        // No stub copy: a browser being let into the application renders no stub to put words on.
        // The banner it does render is worded instead, off the same registry entry.
        $this->assertNull($state->title);
        $this->assertNull($state->message);
        $this->assertSame(
            ProtectedModeStubCopy::forOperation('restore')->bannerMessage,
            $state->bannerMessage,
        );
        $this->assertNotNull($state->bannerMessage);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testALongStandaloneWindowReleasesItsEffectsInSharedPortions(bool $direct): void
    {
        $work = new WorkerCircleWork();
        $this->executor = new DaemonProtectedModeExecutor(circleWork: $work);
        $operator = StateProtectedModeRuntime::hashSessionToken('operator');
        $hashes = array_map(StateProtectedModeRuntime::hashSessionToken(...), array_map(strval(...), range(1, 80)));
        $freeze = $this->freeze()->withInitiatorSessionTokenHash($operator);
        if ($direct) {
            $this->executor->enterVerificationWindow($freeze, 'accept-7');
        } else {
            $this->executor->enterActivating($freeze, 'accept-7');
            $this->executor->enterActive();
        }
        $this->photographCircle([$operator, ...$hashes]);
        if (!$direct) {
            $this->executor->enterVerifying();
        }
        $competingSteps = 0;
        $work->enqueue((static function () use (&$competingSteps): Generator {
            for ($step = 0; $step < 48; ++$step) {
                yield 1024;
                ++$competingSteps;
            }
        })());

        $this->executor->finishVerifying();
        $this->assertSame([], $this->notifier->sessionFrames);

        $bytes = 0;
        $passesWithAdmissions = 0;
        for ($turn = 0; $turn < 256 && $work->hasWork(); ++$turn) {
            $before = count($this->notifier->sessionFrames);
            $budget = new RtWorkBudget(FreezeDispatchBudget::STEPS, FreezeDispatchBudget::BYTES);
            $work->advance($budget);
            $bytes += $budget->usedBytes();
            $released = count($this->notifier->sessionFrames) - $before;
            $this->assertLessThanOrEqual($budget->usedSteps(), $released);
            $passesWithAdmissions += (int)($released > 0);
        }

        $this->assertFalse($work->hasWork());
        $this->assertSame(48, $competingSteps);
        $this->assertGreaterThan(48 * 1024, $bytes);
        $this->assertGreaterThan(1, $passesWithAdmissions);
        $events = $direct ? ['locked'] : [];
        foreach ([$operator, ...$hashes] as $hash) {
            $events[] = 'state:' . $hash;
            $events[] = 'reassess:' . $hash;
        }
        $this->assertSame($events, $this->notifier->windowEvents);
    }

    public function testTheWindowAnswersTheOperatorsOpenPagesAgain(): void
    {
        // Out of the stub is not far enough: each tab lands on the page it had, answered while the
        // phase was inactive, and the backup page built its reopen block from that phase. Nothing
        // but a re-decision answers those pages again, and without it the banner tells the operator
        // to reopen the system from a page that offers nothing to press (HIL-911).
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertSame(['session-hash-7'], $this->notifier->reassessedSessions);
    }

    public function testTheWindowCarriesEveryCircleMemberInBesideTheOperator(): void
    {
        // The circle is the second door of the window, and a member's tab that was already open is
        // standing on the stub exactly like the operator's. The 101 lets it in on a reload; without
        // this frame and this re-answer the live tab never comes in at all, and a reload changes
        // what the tab is let into (HIL-912).
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->photographCircle(['circle-hash-1', 'circle-hash-2']);
        $this->notifier->sessionFrames = [];

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertSame(
            ['session-hash-7', 'circle-hash-1', 'circle-hash-2'],
            array_column($this->notifier->sessionFrames, 1),
        );
        foreach ($this->notifier->sessionFrames as [$state]) {
            $this->assertFalse($state->active);
            $this->assertTrue($state->acceptsPass);
            $this->assertFalse($state->passIssued);
        }
        $this->assertSame(
            ['session-hash-7', 'circle-hash-1', 'circle-hash-2'],
            $this->notifier->reassessedSessions,
        );
    }

    public function testAnOperatorInTheirOwnCircleIsToldOnce(): void
    {
        // The operator can be named in the circle they froze with; they are one browser and are
        // owed one frame and one re-answer, not two of each.
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->photographCircle(['session-hash-7', 'circle-hash-1']);
        $this->notifier->sessionFrames = [];

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertSame(['session-hash-7', 'circle-hash-1'], array_column($this->notifier->sessionFrames, 1));
        $this->assertSame(['session-hash-7', 'circle-hash-1'], $this->notifier->reassessedSessions);
    }

    public function testAnAcceptedCircleNoticeReassessesItsAddressedSession(): void
    {
        $generation = 'f1:issuer:1';
        $freeze = $this->freeze()->withFreezeId($generation)->withInitiatorSessionTokenHash('session-hash-7');
        $this->executor->enterActivating($freeze, 'accept-7');
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $view = Hilos::$rt->hilosProtectedModeRuntime;
        $view->actions->issuePass('pass-hash');
        $this->executor->admitVerifier('admitted-hash');
        $view->actions->admitCircle(new VerifierCircleSnapshot(
            3,
            ['session-hash-7', 'admitted-hash', 'new-circle-hash'],
            $generation,
        ));
        $this->executor->finishVerifying(new FreezeWindowNotification(
            static fn (): bool => true,
            sessionTokenHash: 'new-circle-hash',
        ));

        $this->assertSame(
            ['session-hash-7', 'admitted-hash', 'new-circle-hash'],
            array_column($this->notifier->sessionFrames, 1),
        );
        $this->assertSame(['session-hash-7', 'admitted-hash', 'new-circle-hash'], $this->notifier->reassessedSessions);
        $this->assertSame([], $this->notifier->lockedOutFrames);
        $this->assertTrue($this->notifier->sessionFrames[2][0]->passIssued);
    }

    public function testAnEmptyCircleLeavesTheOperatorAlone(): void
    {
        // A freeze that named a circle nobody of which was online photographs nothing; the window
        // then addresses the operator and nobody else, as it did before the circle existed.
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->photographCircle([]);
        $this->notifier->sessionFrames = [];

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertSame(['session-hash-7'], array_column($this->notifier->sessionFrames, 1));
        $this->assertSame(['session-hash-7'], $this->notifier->reassessedSessions);
    }

    public function testTheCircleIsServedWhenNoBrowserStartedTheOperation(): void
    {
        // A CLI restore has no browser behind the initiator, and the circle is then the only way
        // anyone gets in without a pass: it must not ride on the initiator's session being known.
        $this->executor->enterActivating($this->freeze(), 'accept-7');
        $this->executor->enterActive();
        $this->photographCircle(['circle-hash-1']);

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertSame(['circle-hash-1'], array_column($this->notifier->sessionFrames, 1));
        $this->assertSame(['circle-hash-1'], $this->notifier->reassessedSessions);
    }

    public function testClosingBackAndLiftingAnswerNoPageAgain(): void
    {
        // Closing back puts the tabs behind the stub, where nothing of a page is visible, and the
        // next window re-decides them anyway; the lift reloads the pages on the client. Neither is
        // a second place that has to be kept in step with the window.
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        $this->executor->finishVerifying();
        $this->notifier->reassessedSessions = [];

        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterDeactivating();
        $this->executor->enterInactive();
        $this->executor->finishLift();

        $this->assertSame([], $this->notifier->reassessedSessions);
    }

    public function testAnInitiatorWithNoBrowserBehindItIsAddressedByNeitherFrame(): void
    {
        // The freeze recognized one socket and no browser behind it - a CLI restore, or a browser
        // whose session the agent could not read, which it warns about. The broadcast goes on
        // sparing only what it was actually told about, and the session frame is not sent at all:
        // there is no session to address it to, and inventing one would be addressing a stranger.
        $this->executor->enterActivating($this->freeze(), 'accept-7');
        $this->executor->enterActive();
        $this->notifier->frames = [];

        $this->executor->enterVerifying();
        $this->executor->finishVerifying();

        $this->assertCount(1, $this->notifier->frames);
        $this->assertSame('accept-7', $this->notifier->frames[0][1]);
        $this->assertNull($this->notifier->frames[0][2]);
        $this->assertSame([], $this->notifier->sessionFrames);
        $this->assertSame([], $this->notifier->reassessedSessions);
    }

    public function testTheFirstMintTurnsTheSentenceIntoTheField(): void
    {
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->issuePass('hash-a');
        $this->notifier->frames = [];

        $this->executor->announcePassIssued();

        // Addressed to the held alone and not sent as the broadcast the window push made: this
        // frame says active, and whom it reaches is the row's to say, connection by connection -
        // pinned over real connections by ProtectedModeLockedOutDeliveryIntegrationTest.
        $this->assertSame([], $this->notifier->frames);
        $this->assertCount(1, $this->notifier->lockedOutFrames);
        $state = $this->notifier->lockedOutFrames[0];
        $this->assertTrue($state->active);
        $this->assertTrue($state->acceptsPass);
        $this->assertTrue($state->passIssued);
        $this->assertSame('restore', $state->operation);
        $this->assertNotNull($state->title);
    }

    public function testAPassMintedWhileTheRosterComesBackIsNotAnnouncedAway(): void
    {
        // The roster comes back over several passes, and the operator may mint before it is done.
        // The window's own broadcast went out with the phase, so the last word every locked-out
        // browser holds is the mint's; and the operator's frame, which waits for the roster, reads
        // the bit off the row instead of assuming nothing was minted (HIL-1012).
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->notifier->frames = [];

        $this->executor->enterVerifying();
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->issuePass('hash-a');
        $this->executor->announcePassIssued();
        $this->executor->finishVerifying();

        // The window broadcast only; the mint went to the held by its own address.
        $this->assertCount(1, $this->notifier->frames);
        $this->assertFalse($this->notifier->frames[0][0]->passIssued);
        $this->assertCount(1, $this->notifier->lockedOutFrames);
        $this->assertTrue($this->notifier->lockedOutFrames[0]->passIssued);
        $this->assertCount(1, $this->notifier->sessionFrames);
        $this->assertTrue($this->notifier->sessionFrames[0][0]->passIssued);
    }

    public function testTheMintLeavesEveryoneTheWindowLetInWhereTheyAre(): void
    {
        // The normal order: the window opens, the roster comes back and the circle walks in, and
        // only then does the operator mint a code for somebody outside the circle. The mint is the
        // one push saying active after those tabs have left the stub, and a frame saying so would
        // put their page back under it - the shell remounts the page, and whatever was open in it
        // is gone (HIL-1082). So the admitted are sent nothing at all: no broadcast they would have
        // to be argued out of, no second frame to put them back, and no page asked to be answered
        // again - the no-blink shape.
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();
        $this->photographCircle(['circle-hash-1']);
        $this->executor->enterVerifying();
        $this->executor->finishVerifying();
        $this->notifier->frames = [];
        $this->notifier->sessionFrames = [];
        $this->notifier->reassessedSessions = [];
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->issuePass('hash-a');

        $this->executor->announcePassIssued();

        $this->assertSame([], $this->notifier->sessionFrames);
        $this->assertSame([], $this->notifier->reassessedSessions);
        $this->assertSame([], $this->notifier->frames);
        $this->assertCount(1, $this->notifier->lockedOutFrames);
    }

    public function testTheMintAnnouncementMovesNoPhaseAndWritesNoPass(): void
    {
        $this->executor->enterActivating($this->freeze(), 'accept-7');
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->issuePass('hash-a');

        $this->executor->announcePassIssued();

        $this->assertSame(
            StateProtectedModeRuntime::PHASE_VERIFYING,
            Hilos::$rt?->hilosProtectedModeRuntime?->phase,
        );
        $this->assertSame(['hash-a'], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);
    }

    public function testAcceptedWindowReassessesEachNewSessionWhileItsDecisionIsCurrent(): void
    {
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('operator'), 'accept-7');
        $this->executor->enterActive();
        $this->photographCircle(['circle-member']);
        $this->executor->enterVerifying();
        $this->executor->finishVerifying(new FreezeWindowNotification(static fn (): bool => true));
        $this->executor->finishVerifying(new FreezeWindowNotification(static fn (): bool => true, 'operator'));
        $this->executor->finishVerifying(new FreezeWindowNotification(static fn (): bool => true, 'circle-member'));

        $this->assertSame(
            ['state:operator', 'reassess:operator', 'state:circle-member', 'reassess:circle-member'],
            $this->notifier->admissionEvents,
        );
        $this->executor->finishVerifying(new FreezeWindowNotification(static fn (): bool => false, 'circle-member'));
        $this->assertSame(['operator', 'circle-member'], $this->notifier->reassessedSessions);
        $this->assertCount(2, $this->notifier->sessionFrames);
    }

    public function testClosingBackFromTheWindowIsAnEntryThatTakesTheCodeFieldAway(): void
    {
        $this->executor->enterActivating($this->freeze(), 'accept-7');
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->issuePass('hash-a');
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->admitSession('session-hash-1');
        $this->notifier->frames = [];

        // The close is an entry (HIL-1128): activating until the agents have stopped again.
        $this->executor->enterActivating($this->freeze(), 'accept-7');

        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVATING,
            Hilos::$rt?->hilosProtectedModeRuntime?->phase,
        );
        // Every pass is void, so the verifier that was inside is back on the stub with everyone.
        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->passHashes);
        $this->assertSame([], Hilos::$rt?->hilosProtectedModeRuntime?->admittedSessionTokenHashes);
        $this->assertTrue(Hilos::$rt?->hilosProtectedModeRuntime?->locksOut('accept-1', 'session-hash-1'));

        $this->assertCount(1, $this->notifier->frames);
        [$state, $excludedKey, $excludedSession] = $this->notifier->frames[0];
        $this->assertTrue($state->active);
        $this->assertFalse($state->acceptsPass);
        // Both bits fall together on the way out: the field is gone because the window is, not
        // because it ran out of codes.
        $this->assertFalse($state->passIssued);
        // Nobody is left out, the mirror of the entry: the node is shut again and the operator
        // goes back behind the stub with everyone else.
        $this->assertNull($excludedKey);
        $this->assertNull($excludedSession);
    }

    public function testWithoutARegisteredNotifierTheExecutorStillFreezes(): void
    {
        Hilos::$cluster = new ClusterContext();

        $this->executor->enterActivating($this->freeze(), 'accept-7');

        $this->assertSame([], $this->notifier->frames);
        $this->assertSame(
            StateProtectedModeRuntime::PHASE_ACTIVATING,
            Hilos::$rt?->hilosProtectedModeRuntime?->phase,
        );
    }

    public function testEnteringAgainFromTheWindowRebindsTheInitiatorVoidsThePassesAndAnnouncesTheStub(): void
    {
        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-old'), 'accept-old');
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        $this->executor->finishVerifying();
        $this->notifier->frames = [];

        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-new'), 'accept-new');

        $row = Hilos::$rt?->hilosProtectedModeRuntime;
        $this->assertSame(StateProtectedModeRuntime::PHASE_ACTIVATING, $row?->phase);
        $this->assertSame('accept-new', $row?->initiatorAcceptKey);
        $this->assertSame('session-hash-new', $row?->initiatorSessionTokenHash);
        $this->assertSame('backup', $row?->initiatorAgentType);
        $this->assertSame(2, $row?->initiatorAgentIndex);
        $this->assertSame([], $row?->passHashes);
        $this->assertSame([], $row?->admittedSessionTokenHashes);

        $this->assertCount(1, $this->notifier->frames);
        [$state, $excludedKey, $excludedSession] = $this->notifier->frames[0];
        $this->assertTrue($state->active);
        $this->assertFalse($state->acceptsPass);
        $this->assertFalse($state->passIssued);
        $this->assertNull($excludedKey);
        $this->assertNull($excludedSession);
    }

    public function testNotifyInitiatorReadyDeliversToRelay(): void
    {
        $relay = new RecordingInitiatorRelay();
        Hilos::$cluster?->registerProtectedModeInitiatorRelay($relay);

        $this->executor->enterActivating($this->freeze()->withInitiatorSessionTokenHash('session-hash-7'), 'accept-7');
        $this->executor->enterActive();

        $this->executor->notifyInitiatorReady('ready-freeze');

        $this->assertSame([
            ['agentType' => 'backup', 'agentIndex' => '2', 'freezeId' => 'ready-freeze'],
        ], $relay->readyCalls);
    }

    public function testAdmittingVerifierAnnouncesTheCrossingAndReassessesItsPagesOnce(): void
    {
        $this->executor->enterActivating($this->freeze(), null);
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        $this->notifier->sessionFrames = [];
        $this->notifier->reassessedSessions = [];
        $this->notifier->admissionEvents = [];

        $this->executor->admitVerifier('session-verifier');

        $this->assertSame(['session-verifier'], Hilos::$rt?->hilosProtectedModeRuntime?->admittedSessionTokenHashes);
        $this->assertCount(1, $this->notifier->sessionFrames);
        [$state, $session] = $this->notifier->sessionFrames[0];
        $this->assertSame('session-verifier', $session);
        $this->assertFalse($state->active);
        $this->assertTrue($state->acceptsPass);
        $this->assertTrue($state->passIssued);
        $this->assertSame(ProtectedModeStubCopy::forOperation('restore')->bannerMessage, $state->bannerMessage);
        $this->assertSame(['session-verifier'], $this->notifier->reassessedSessions);
        $this->assertSame(['state:session-verifier', 'reassess:session-verifier'], $this->notifier->admissionEvents);

        $this->executor->admitVerifier('session-verifier');

        $this->assertCount(1, $this->notifier->sessionFrames);
        $this->assertSame(['session-verifier'], $this->notifier->reassessedSessions);
    }

    public function testEachVerifierSessionGetsItsOwnAdmissionFrame(): void
    {
        $this->executor->enterActivating($this->freeze(), null);
        $this->executor->enterActive();
        $this->executor->enterVerifying();
        $this->notifier->sessionFrames = [];

        $this->executor->admitVerifier('session-first');
        $this->executor->admitVerifier('session-second');

        $this->assertSame(['session-first', 'session-second'], array_column($this->notifier->sessionFrames, 1));
    }

    /**
     * Writes the circle photograph the way the freeze does, between the database swap and the window.
     *
     * The circle names one person more than it found online, so the photograph is written even
     * when it came out empty - an installation that named nobody writes no photograph at all.
     *
     * @param list<string> $sessionTokenHashes Session token hashes of the named people found online
     * @throws RtActionsCollectionNameNullException When collection name is unavailable
     * @throws RtTruthSourceWriteNotAllowedException When the test did not register the daemon truth source
     */
    private function photographCircle(array $sessionTokenHashes): void
    {
        Hilos::$rt?->hilosProtectedModeRuntime?->actions->admitCircle(
            new VerifierCircleSnapshot(count($sessionTokenHashes) + 1, $sessionTokenHashes),
        );
    }

    /**
     * @return ProtectedModeQuiesceData Freeze descriptor of a single-node restore
     */
    private function freeze(): ProtectedModeQuiesceData
    {
        return new ProtectedModeQuiesceData('restore', 'backup', 2, null, null);
    }
}

final class ExecutorNotifyTestRtContext extends RtContext
{
    /**
     * Registers no project runtime state: the framework mount supplies the freeze row.
     */
    public function configure(): void
    {
    }
}

/**
 * Recording fake of the client-notifier port: captures each frame, by which address it went and
 * whom it left out.
 */
final class RecordingClientNotifier implements ProtectedModeClientNotifier
{
    /**
     * @var list<array{0: ProtectedModeStateSignalData, 1: ?string, 2: ?string}> Frames announced, each
     *      with the accept key and the session hash it left out
     */
    public array $frames = [];

    /** @var list<array{0: ProtectedModeStateSignalData, 1: string}> Session frames, with the session addressed */
    public array $sessionFrames = [];

    /** @var list<ProtectedModeStateSignalData> Frames addressed to whoever the freeze still holds */
    public array $lockedOutFrames = [];

    /** @var list<string> Sessions whose open pages were asked to be answered again, in order */
    public array $reassessedSessions = [];

    /** @var list<string> Ordered state and page reassessment events */
    public array $admissionEvents = [];

    /** @var list<string> Ordered direct-window frames and page reassessments */
    public array $windowEvents = [];

    public function notifyProtectedModeState(
        ProtectedModeStateSignalData $state,
        ?string $excludeAcceptKey,
        ?string $excludeSessionTokenHash,
    ): void {
        $this->frames[] = [$state, $excludeAcceptKey, $excludeSessionTokenHash];
    }

    public function notifyProtectedModeSessionState(
        ProtectedModeStateSignalData $state,
        string $sessionTokenHash,
    ): void {
        $this->sessionFrames[] = [$state, $sessionTokenHash];
        $this->admissionEvents[] = 'state:' . $sessionTokenHash;
        $this->windowEvents[] = 'state:' . $sessionTokenHash;
    }

    /**
     * @param ProtectedModeStateSignalData $state State to announce
     * @param string $sessionTokenHash Hash of the session receiving the notice
     * @param Closure(): bool $isCurrent Checks the decision at the addressed effect
     * @param ?FreezeWindowSessionNotice $notice Retained progress for the original cohort
     */
    public function queueProtectedModeWindowSession(
        ProtectedModeStateSignalData $state, string $sessionTokenHash, Closure $isCurrent, ?FreezeWindowSessionNotice $notice = null,
    ): void {
        if ($isCurrent()) {
            $this->notifyProtectedModeSessionState($state, $sessionTokenHash);
            $this->reassessPagesOfSession($sessionTokenHash);
            $notice?->finish();
        }
    }

    /**
     * @param ProtectedModeStateSignalData $state Frame announced to the connections the freeze still holds
     */
    public function notifyProtectedModeLockedOutState(ProtectedModeStateSignalData $state, ?ProtectedModeAdmission $prepared = null): void
    {
        $this->lockedOutFrames[] = $state;
        $this->windowEvents[] = 'locked';
    }

    /**
     * @param string $sessionTokenHash Hash of the session whose open pages are to be re-judged
     */
    public function reassessPagesOfSession(string $sessionTokenHash): void
    {
        $this->reassessedSessions[] = $sessionTokenHash;
        $this->admissionEvents[] = 'reassess:' . $sessionTokenHash;
        $this->windowEvents[] = 'reassess:' . $sessionTokenHash;
    }
}

final class RecordingDirectWindowFreezer implements ProtectedModeAgentFreezer
{
    /** @var list<string> Roster calls */
    public array $calls = [];

    public function stopAgentsForProtectedMode(string $initiatorAgentType, ?string $initiatorAgentIndex): void
    {
        $this->calls[] = 'stop';
    }

    public function resumeAgentsForProtectedMode(): void
    {
        $this->calls[] = 'resume';
    }

    public function agentsStillStarting(): array
    {
        return [];
    }
}

/**
 * Recording fake of the initiator relay port: captures ready and refusal notices.
 */
final class RecordingInitiatorRelay implements ProtectedModeInitiatorRelay
{
    /** @var list<array{agentType: string, agentIndex: ?string, freezeId: ?string}> */
    public array $readyCalls = [];

    /** @var list<array{agentType: string, agentIndex: ?string, reason: string}> */
    public array $refusedCalls = [];

    public function deliverProtectedModeReady(string $agentType, ?string $agentIndex, ?string $freezeId): void
    {
        $this->readyCalls[] = [
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
            'freezeId' => $freezeId,
        ];
    }

    public function deliverProtectedModeRefused(string $agentType, ?string $agentIndex, string $reason): void
    {
        $this->refusedCalls[] = [
            'agentType' => $agentType,
            'agentIndex' => $agentIndex,
            'reason' => $reason,
        ];
    }
}

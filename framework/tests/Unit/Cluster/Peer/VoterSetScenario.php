<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Consensus\ClusterCoordinator;
use Hilos\Cluster\Consensus\VoterChangeOutcome;
use Hilos\Cluster\Consensus\VoterChangeRefusal;
use Hilos\Cluster\Consensus\VoterChangeResult;
use Hilos\Cluster\Consensus\VoterPair;
use Hilos\Cluster\Consensus\VoterSetControl;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetState;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\Consensus\VoteStage;
use Hilos\Cluster\Peer\DTO\PeerDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestOutcomeDTO;
use Hilos\Cluster\Peer\DTO\PeerRequestVoteDTO;
use Hilos\Cluster\Peer\DTO\PeerTopicChangeDTO;
use Hilos\Cluster\Peer\DTO\PeerVoteReplyDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordDTO;
use Hilos\Cluster\Peer\DTO\PeerVoterRecordStatusDTO;
use Hilos\Cluster\Peer\Topic\MembershipChange;
use Hilos\Cluster\Peer\Topic\MembershipVoting;
use Hilos\Hilos;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use ReflectionProperty;

/**
 * Two changes of the voter set on real peer servers and real voter files: a vote given and taken back
 * (3 → 4 → 3), or the vote of a lost file taken and given to the new file of the same master (3 → 2 → 3).
 *
 * Every frame stays in flight until the scenario delivers it, and its receiver takes one turn whose own
 * output stays in flight as well. So a fault after a turn finds its save on disk and nothing of it on the
 * wire. What the protocol promises is checked after every turn. Time is virtual and moves only when
 * nothing is in flight.
 */
final class VoterSetScenario
{
    use ScriptedVoterMasters;

    public const string LEADER_RESTARTS = 'the leader restarts';
    public const string LEADER_IS_GONE = 'the leader is gone';
    public const string LINK_IS_CUT = 'the leader loses its link to ';
    public const string COMMAND_IS_REPEATED = 'the command is repeated';

    private const string MEMORY = '/dev/shm';
    /** Virtual moment every scenario starts at, in seconds: decades of uptime, so far ahead of the process clock on any machine */
    private const float START = 1e9;
    /** Virtual seconds between two turns of the clock; a follower doubts its leader after one second */
    private const float TURN = 0.1;
    /** Virtual seconds a link stays cut or the leader away: long enough for the others to elect another one */
    private const float ABSENCE = 2.5;
    /** Virtual seconds within which the operator must be told of both changes */
    private const float PATIENCE = 12.0;
    /** Frames delivered in one go after which the masters are taken to answer each other without end */
    private const int MAX_FRAMES = 1000;
    /** Frames that can carry a record or a vote; only these are decoded */
    private const array ABOUT_VOTES = [
        PeerVoterRecordDTO::MESSAGE_TYPE, PeerRequestOutcomeDTO::MESSAGE_TYPE, PeerRequestVoteDTO::MESSAGE_TYPE,
        PeerVoteReplyDTO::MESSAGE_TYPE, PeerTopicChangeDTO::MESSAGE_TYPE,
    ];
    /** Answers that leave the command to be repeated: they say when, not that it is a wrong one */
    private const array TEMPORARY = [
        VoterChangeRefusal::NotLeader, VoterChangeRefusal::LeaderUnconfirmed, VoterChangeRefusal::NoMajority,
        VoterChangeRefusal::CandidateNotReady, VoterChangeRefusal::CandidateNotLinked,
    ];

    /**
     * @var list<array{step: string, peers: list<string>, given: bool, accepted: int}> Steps a fault can follow: what happened, the masters
     *     whose link to A it concerns, whether a command had been given and how many changes the operator knew to be accepted
     */
    public private(set) array $points = [];
    /** Changes the operator knows to be accepted, which is also the number of the next command */
    public private(set) int $accepted = 0;
    /** @var list<VoterPair> Voter set both changes must end with */
    public private(set) array $expected = [];

    /** @var array<string, ScriptedPeerPipe> Standing links by the names of both ends */
    private array $pipes = [];
    /** @var array<string, ClusterCoordinator> Masters that run now */
    private array $masters = [];
    /** @var array<string, string> Content of the voter files at the last look */
    private array $files = [];
    /** @var array<string, VoterSetState> The same files, read */
    private array $disks = [];
    /** @var array<int, string> The one leader of each term, by whoever led or followed it */
    private array $leaders = [];
    /** @var array<string, int> Term of the leader each master followed last */
    private array $followed = [];
    /** @var array<string, array<string, mixed>> Every record ever saved, by its term and number */
    private array $records = [];
    /** @var array<string, array{int, int}> Newest record each voter file has ever held, by the identity of the file */
    private array $held = [];

    /** @var list<array{string, string, int, string}> Method, master, base number and identifier of each command */
    private array $commands;
    private bool $given = false;
    private bool $waiting = false;
    private ?VoterChangeOutcome $answer = null;
    private ?VoterSetRecord $acceptedRecord = null;
    private bool $handOver = false;
    /** @var ?PeerRequestVoteDTO Poll or vote request the acting master has just read */
    private ?PeerRequestVoteDTO $request = null;
    /** @var array<string, true> Directions whose frames stay in flight until the scenario asks for them */
    private array $delayed = [];

    private bool $counting = false;
    private ?int $faultAfter = null;
    private string $fault = '';
    /** @var ?Closure(): void Brings back what the fault took */
    private ?Closure $repair = null;
    private float $repairAt = INF;
    private float $now;

    /**
     * @param bool $fileLost Whether C loses its voter file and gets its vote back, instead of D getting one for a while
     */
    public function __construct(private readonly bool $fileLost)
    {
        // Every save waits for the disk, and hundreds of scenarios save dozens of times each: a file system in memory answers at once.
        $this->openNetwork(is_writable(self::MEMORY) ? self::MEMORY : null);
        // Far ahead of the process clock: a deadline a master takes from it has always passed. And the same in every run:
        // a turn of 0.1 is rounded by the size of the moment it is added to, which decides the turn a timeout falls on.
        $this->now = self::START;
        $this->commands = $fileLost
            ? [['revoke', 'c', 1, 'take the vote of c'], ['grant', 'c', 2, 'give c a vote']]
            : [['grant', 'd', 1, 'give d a vote'], ['revoke', 'd', 2, 'take the vote of d']];
    }

    /** Discards the masters and their files. */
    public function close(): void
    {
        $this->closeNetwork();
    }

    /**
     * Plays the election of A and both changes, with one fault or none.
     *
     * @param ?int $after Number of the step the fault follows, from zero, or null for none
     * @param string $fault What happens then
     */
    public function play(?int $after = null, string $fault = ''): void
    {
        $this->faultAfter = $after;
        $this->fault = $fault;
        $this->counting = !$this->fileLost;
        $this->begin();
        if ($this->fileLost) {
            $this->counting = true;
            $this->loseFileOfC();
        }
        $this->finish();
    }

    /** Assembles the masters, lets the timer of A run out first and has its record confirmed. */
    public function begin(): void
    {
        $this->assemble();
        $this->pass(1.0);
        $this->turn('a');
        $this->settle();
    }

    /** Joins the masters with every link, lets them save the same record of an earlier term and starts their timers. */
    public function assemble(): void
    {
        $nodes = $this->fileLost ? self::INITIAL : [...self::INITIAL, 'd'];
        foreach ($nodes as $node) {
            $this->addMaster($node);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        foreach ($nodes as $node) {
            $this->save($node, $record, 1);
            $this->network->restart($node);
            $this->start($node);
        }
        foreach ($nodes as $node) {
            $this->join($node);
        }
        $this->settle();
        foreach ($nodes as $node) {
            $this->turn($node);
        }
        $this->settle();
    }

    /** Lets the operator go on until both changes are accepted, then lets every link stand again and the masters settle. */
    public function finish(): void
    {
        $this->delayed = [];
        $this->settle();
        $this->expected = $this->pairs(...self::INITIAL);
        $limit = $this->now + self::PATIENCE;
        while (isset($this->commands[$this->accepted])) {
            if ($this->now > $limit) {
                Assert::fail("The operator was not told of an acceptance in time.\n" . $this->story());
            }
            $this->turns(self::TURN);
            if ($this->handOver) {
                // Without the leader that leaves, the others need every one of themselves for a majority.
                if ($this->repair === null) {
                    $this->handOver();
                }
            } elseif (!$this->waiting && isset($this->commands[$this->accepted]) && $this->leading() !== []) {
                $this->give();
            }
            $this->settle();
        }
        $this->counting = false;
        $this->repair();
        $this->turns(1.5);
    }

    /** @param float $seconds Virtual time that passes while nobody takes a turn */
    public function pass(float $seconds): void
    {
        $this->now += $seconds;
    }

    /** @param string $node Master whose clock is observed at the virtual moment */
    public function turn(string $node): void
    {
        $this->step($node, fn () => $this->tick($node, $this->now));
    }

    /**
     * Keeps what a master sends in flight until it is delivered by name or the scenario is finished.
     *
     * @param string $from Sender
     * @param string ...$to Receivers that do not hear it for now
     */
    public function delay(string $from, string ...$to): void
    {
        foreach ($to as $node) {
            $this->delayed[$from . $node] = true;
        }
    }

    /**
     * @param string $from Sender
     * @param string $to Receiver whose frames are delivered in turn again, the delayed ones first
     */
    public function hearAgain(string $from, string $to): void
    {
        unset($this->delayed[$from . $to]);
    }

    /**
     * Delivers what is in flight and not delayed, one frame at a time. The master whose vote changes hears first
     * and C last, so a change is accepted before C has heard of it.
     *
     * @param ?Closure(): bool $until Moment to stop at, asked after every frame, or null to deliver everything
     */
    public function settle(?Closure $until = null): void
    {
        $order = $this->fileLost ? ['ac', 'ca', 'ab', 'ba', 'bc', 'cb'] : ['ad', 'da', 'ab', 'ba', 'bd', 'db', 'ac', 'ca', 'cd', 'dc', 'bc', 'cb'];
        for ($frames = 0; $frames < self::MAX_FRAMES; ++$frames) {
            $delivered = array_any($order, fn (string $way): bool => !isset($this->delayed[$way]) && $this->deliver($way[0], $way[1]) !== null);
            if (!$delivered || ($until !== null && $until())) {
                return;
            }
        }
        // A data provider plays scenarios too, and no alarm of a test would end an endless exchange there.
        Assert::fail('The masters did not fall silent after ' . self::MAX_FRAMES . " frames.\n" . $this->story());
    }

    /**
     * @param string $from Sender
     * @param string $to Receiver, which takes its turn with this one frame
     * @param ?string $type Wire type of an unguaranteed frame that overtakes the older ones, or null for the oldest frame
     * @return ?string Delivered frame, or null when none is in flight
     */
    public function deliver(string $from, string $to, ?string $type = null): ?string
    {
        $line = ($this->pipes[self::link($from, $to)] ?? null)?->releaseFrame($from, $type);
        if ($line !== null) {
            $frame = in_array(ScriptedPeerTransport::frameType($line), self::ABOUT_VOTES, true) ? PeerDTO::fromWire($line) : null;
            $this->request = $frame instanceof PeerRequestVoteDTO ? $frame : null;
            $this->step($to, null, $from, $frame === null ? null : self::told($frame));
            $this->request = null;
        }
        return $line;
    }

    /** Gives the next command to the leader, and the operator waits for its answer. */
    public function give(): void
    {
        $this->given = true;
        $this->waiting = true;
        $asked = $this->accepted;
        $this->command($this->leader(), $asked, function (VoterChangeOutcome $outcome) use ($asked): void {
            if ($this->waiting && $this->accepted === $asked) {
                $this->answer = $outcome;
            }
        });
    }

    /** @param string $node Master whose process dies and starts again from its file, without links */
    public function restart(string $node): void
    {
        $this->network->restart($node);
        if ($node === 'a') {
            // Whoever asked A is not answered by its next process.
            $this->waiting = false;
        }
        foreach (array_keys($this->pipes) as $link) {
            if (str_contains($link, $node)) {
                unset($this->pipes[$link]);
            }
        }
        $this->start($node);
        $this->notice(...array_diff(array_keys($this->masters), [$node]));
    }

    /**
     * @param string $one Master at one end of a standing link
     * @param string $other Master at the other end; what was in flight between them is lost
     */
    public function cut(string $one, string $other): void
    {
        $this->pipes[self::link($one, $other)]->cut();
        unset($this->pipes[self::link($one, $other)]);
        $this->notice($one, $other);
    }

    /** A dies and comes back after an absence long enough for two elections, or as soon as both changes are accepted. */
    public function loseA(): void
    {
        $this->restart('a');
        unset($this->masters['a']);
        $this->repairAt = $this->now + self::ABSENCE;
        $this->repair = function (): void {
            $this->judgeSurvivors();
            $this->start('a');
            $this->join('a');
        };
    }

    /** @param string $node Master that gets every link it lacks */
    public function join(string $node): void
    {
        foreach (array_keys($this->masters) as $other) {
            if ($other !== $node && !isset($this->pipes[self::link($node, $other)])) {
                $this->connect($node, $other);
            }
        }
    }

    /**
     * @param string $one Master that dials
     * @param string $other Master that answers
     */
    public function connect(string $one, string $other): void
    {
        $this->pipes[self::link($one, $other)] = $this->network->link($one, $other, held: true);
        $this->network->run($one);
    }

    /** @return string The leader of the latest term: the one the operator can rely on */
    public function leader(): string
    {
        $leading = $this->leading();
        usort($leading, fn (string $one, string $other): int => $this->masters[$other]->term() <=> $this->masters[$one]->term());
        return $leading[0];
    }

    /** @return list<string> Masters that lead now */
    public function leading(): array
    {
        return array_keys(array_filter($this->masters, static fn (ClusterCoordinator $master): bool => $master->amLeader()));
    }

    /** @return array<string, ClusterCoordinator> Masters that run now */
    public function masters(): array
    {
        return $this->masters;
    }

    /**
     * @param string $node Master to look at
     * @return VoterSetState What it has on disk
     */
    public function saved(string $node): VoterSetState
    {
        return $this->state($node);
    }

    /**
     * Gives a command once more to the leader and returns what it says at once.
     *
     * @param int $command Number of the command, from zero
     * @return VoterChangeOutcome Answer of the leader
     */
    public function repeat(int $command): VoterChangeOutcome
    {
        $told = [];
        $this->command($this->leader(), $command, static function (VoterChangeOutcome $outcome) use (&$told): void {
            $told[] = $outcome;
        });
        Assert::assertCount(1, $told, 'A repeated command is answered inside its own call');
        return $told[0];
    }

    private function loseFileOfC(): void
    {
        unlink($this->file('c'));
        unset($this->files['c'], $this->disks['c'], $this->followed['c']);
        $this->restart('c');
        $this->join('c');
        $this->settle();
    }

    /** @param float $seconds Virtual time in which every master keeps its clock */
    private function turns(float $seconds): void
    {
        for ($left = (int)round($seconds / self::TURN); $left > 0; --$left) {
            $this->pass(self::TURN);
            if ($this->now >= $this->repairAt) {
                $this->repair();
            }
            foreach (array_keys($this->masters) as $node) {
                if (isset($this->masters[$node])) {
                    $this->turn($node);
                    $this->settle();
                }
            }
        }
    }

    private function command(string $leader, int $command, Closure $tell): void
    {
        [$method, $node, $number, $changeId] = $this->commands[$command];
        $this->step($leader, fn () => $this->network->within($leader, static fn () => self::control()->$method($node, $number, $changeId, $tell)),
            heard: "the command to {$changeId}");
    }

    private static function control(): VoterSetControl
    {
        return Hilos::$cluster->voterSetControl();
    }

    /**
     * Lets one master act, checks what the protocol promises and then lets the fault happen if this is its step.
     *
     * @param string $node Master that acts
     * @param ?Closure(): void $act What it does before its server takes a turn, or null when it only reads a frame
     * @param ?string $from Sender of that frame
     * @param ?string $heard What it was told, or null when that is neither about a record nor about a vote
     */
    private function step(string $node, ?Closure $act, ?string $from = null, ?string $heard = null): void
    {
        $act?->__invoke();
        $saved = $this->observe($node);
        if ($this->counting && ($saved !== null || ($heard !== null && $from !== null))) {
            $what = $node . ' hears ' . ($heard ?? 'other news') . ($from === null ? '' : " from {$from}")
                . ($saved === null ? '' : " and saves {$saved}");
            $other = $node === 'a' ? $from : $node;
            $peers = $other === null ? array_values(array_diff(array_keys($this->masters), ['a'])) : [$other];
            $this->points[] = ['step' => $what, 'peers' => $peers, 'given' => $this->given, 'accepted' => $this->accepted];
            if ($this->faultAfter === array_key_last($this->points)) {
                $this->faultAfter = null;
                $this->strike();
                return;
            }
        }
        // The event loop gives a role portion at once when one is due, so nothing waits for the next turn of the clock.
        if (isset($this->masters[$node]) && new ReflectionProperty(ClusterCoordinator::class, 'roleReady')->getValue($this->masters[$node])) {
            $this->tick($node, $this->now);
            $this->observe($node);
        }
    }

    /**
     * Lets the server of one master take its turn and checks what came of it.
     *
     * @return ?string What the master has saved, in words, or null when its file is the same
     */
    private function observe(string $node): ?string
    {
        $this->network->run($node);
        try {
            $saved = $this->look($node);
            $this->hearAnswer();
        } catch (AssertionFailedError $failure) {
            throw new AssertionFailedError($failure->getMessage() . "\n" . $this->story(), previous: $failure);
        }
        return $saved;
    }

    private function strike(): void
    {
        if ($this->fault === self::COMMAND_IS_REPEATED) {
            $expected = $this->waiting ? VoterChangeResult::InFlight : VoterChangeResult::Accepted;
            $command = $this->waiting ? $this->accepted : $this->accepted - 1;
            Assert::assertSame($expected, $this->repeat($command)->result, 'Answer to the repeated command');
            return;
        }
        if (str_starts_with($this->fault, self::LINK_IS_CUT)) {
            $peer = substr($this->fault, strlen(self::LINK_IS_CUT));
            $this->cut('a', $peer);
            $this->repairAt = $this->now + self::ABSENCE;
            $this->repair = fn () => $this->connect('a', $peer);
            return;
        }
        // The operator may have lost the last answer together with the leader, so the command is given again.
        $this->accepted = $this->waiting ? $this->accepted : max(0, $this->accepted - 1);
        if ($this->fault === self::LEADER_RESTARTS) {
            $this->restart('a');
            $this->join('a');
        } else {
            $this->loseA();
        }
    }

    /** The vote of a leader is taken only after it has left the lead to another master, so it leaves and comes back. */
    private function handOver(): void
    {
        $this->handOver = false;
        $leader = $this->leader();
        $this->step($leader, fn () => $this->network->within($leader, $this->network->server($leader)->prepareShutdown(...)));
        $this->settle();
        Assert::assertNotContains($leader, $this->leading(), 'The leader that leaves has given up the lead');
        Assert::assertNotSame([], $this->leading(), 'The successor it named leads');
        $this->restart($leader);
        $this->join($leader);
    }

    private function repair(): void
    {
        $repair = $this->repair;
        $this->repair = null;
        $this->repairAt = INF;
        if ($repair !== null) {
            $repair();
            $this->settle();
        }
    }

    private function start(string $node): void
    {
        $this->masters[$node] = $this->coordinator($node);
        ksort($this->masters);
        $this->look($node);
    }

    /** @param string ...$nodes Masters that see the end of a link */
    private function notice(string ...$nodes): void
    {
        array_map($this->observe(...), $nodes);
    }

    /** Checks the answer of the leader the moment it is given. */
    private function hearAnswer(): void
    {
        $answer = $this->answer;
        $this->answer = null;
        if ($answer === null) {
            return;
        }
        $this->waiting = false;
        if ($answer->refusal === VoterChangeRefusal::ActingLeader) {
            Assert::assertSame('d', $this->leader());
            $this->handOver = true;
            return;
        }
        if ($answer->result !== VoterChangeResult::Accepted) {
            $temporary = $answer->result === VoterChangeResult::Unknown || in_array($answer->refusal, self::TEMPORARY, true);
            Assert::assertTrue($temporary, "Answer {$answer->result->value} {$answer->refusal?->value}");
            return;
        }
        $record = $answer->record;
        $holders = array_filter($record->voters, fn (VoterPair $pair): bool => $this->disks[$pair->nodeId]->fileId === $pair->fileId
            && $this->disks[$pair->nodeId]->record->toArray() === $record->toArray());
        Assert::assertGreaterThanOrEqual($record->quorumSize(), count($holders), "Accepted without a majority");
        Assert::assertSame($this->commands[$this->accepted][3], $record->changeId);
        Assert::assertSame($this->accepted + 2, $record->number, "One change moves the number by one");
        $this->acceptedRecord = $record;
        ++$this->accepted;
    }

    /**
     * Checks what this master saved, whom it follows and how it leads.
     *
     * Orders are taken from the recognized leader in its term and from nobody else, so a term with one leader and a
     * term that never goes back are what keeps two leaders from directing work.
     *
     * @return ?string What it has saved since the last look, in words, or null when its file is the same
     */
    private function look(string $node): ?string
    {
        $file = $this->file($node);
        $content = is_file($file) ? file_get_contents($file) : null;
        $saved = null;
        if ($content !== null && $content !== ($this->files[$node] ?? null)) {
            $this->files[$node] = $content;
            $saved = $this->judge($node, VoterSetState::fromObject(json_decode($content, flags: JSON_THROW_ON_ERROR)));
        }
        $master = $this->masters[$node] ?? null;
        if ($master === null) {
            return $saved;
        }
        Assert::assertFalse($master->voterSetConflicted() || $master->voterSetFailed());
        $term = $master->term();
        $leader = $master->leaderId();
        if ($leader !== null) {
            $this->leaders[$term] ??= $leader;
            Assert::assertSame($this->leaders[$term], $leader, "{$node} takes orders of another leader in term {$term}");
            Assert::assertGreaterThanOrEqual($this->followed[$node] ?? 0, $term, "{$node} went back to a former leader");
            $this->followed[$node] = $term;
        }
        if ($master->amLeader()) {
            $this->judgeLeader($node, $master);
        }
        return $saved;
    }

    /** @return string What the new state says, in words */
    private function judge(string $node, VoterSetState $state): string
    {
        $before = $this->disks[$node] ?? null;
        $record = $state->record;
        $place = "set {$record->number} of term {$record->term}";
        $this->records[$place] ??= $record->toArray();
        Assert::assertSame($this->records[$place], $record->toArray(), "Two records are {$place}");
        if ($before !== null) {
            Assert::assertSame($before->fileId, $state->fileId);
            Assert::assertGreaterThanOrEqual($before->currentTerm, $state->currentTerm);
            Assert::assertGreaterThanOrEqual(self::version($before->record), self::version($record), "{$node} went back to an older record");
            if ($before->currentTerm === $state->currentTerm && $before->votedFor !== null) {
                Assert::assertEquals($before->votedFor, $state->votedFor, "{$node} changed its vote of term {$state->currentTerm}");
            }
        }
        $this->disks[$node] = $state;
        $this->held[$state->fileId] = self::version($record);
        $vote = $state->votedFor;
        if ($vote !== null && $vote->nodeId !== $node && $vote != $before?->votedFor) {
            Assert::assertSame($vote->nodeId, $this->request?->candidateId);
            Assert::assertGreaterThanOrEqual(self::version($record), self::version($this->request->record),
                "{$node} voted for a master with an older record");
            $own = new VoterPair($node, $state->fileId);
            Assert::assertTrue(in_array($vote, $this->request->record->voters) && in_array($own, $this->request->record->voters),
                "{$node} voted under a record that does not name both pairs");
        }
        return $place . ($vote === null ? '' : " and its vote for {$vote->nodeId} in term {$state->currentTerm}");
    }

    private function judgeLeader(string $node, ClusterCoordinator $master): void
    {
        $record = $master->voterRecord();
        Assert::assertSame($master->term(), $record->term, "The leader {$node} lives by a record of another term");
        if ($this->acceptedRecord !== null && $record->term > $this->acceptedRecord->term) {
            Assert::assertGreaterThanOrEqual($this->acceptedRecord->number, $record->number, "{$node} leads without an accepted change");
        }
        $confirmed = $master->confirmedVoterIds();
        foreach ($record->voters as $pair) {
            if (in_array($pair->nodeId, $confirmed, true)) {
                Assert::assertGreaterThanOrEqual(self::version($record), $this->held[$pair->fileId],
                    "{$node} counts a record that the file of voter {$pair->nodeId} has never held");
            }
        }
    }

    /** Those who are left have a leader by now exactly when the newest record among them has a live majority. */
    private function judgeSurvivors(): void
    {
        $records = array_map(fn (string $node): VoterSetRecord => $this->disks[$node]->record, array_keys($this->masters));
        usort($records, static fn (VoterSetRecord $one, VoterSetRecord $other): int => self::version($one) <=> self::version($other));
        $newest = array_last($records);
        $live = array_filter($newest->voters, fn (VoterPair $pair): bool => isset($this->masters[$pair->nodeId])
            && $this->disks[$pair->nodeId]->fileId === $pair->fileId);
        Assert::assertSame(count($live) >= $newest->quorumSize(), $this->leading() !== [], 'Whether the survivors have a leader');
    }

    /** @return ?string What the frame says about a record or a vote, or null when it is about something else */
    private static function told(PeerDTO $frame): ?string
    {
        return match (true) {
            $frame instanceof PeerVoterRecordDTO => 'the request to save the record',
            $frame instanceof PeerRequestVoteDTO => $frame->stage === VoteStage::Poll ? 'the poll' : 'the request for a vote',
            $frame instanceof PeerVoteReplyDTO => $frame->stage === VoteStage::Poll ? 'the answer to the poll' : 'the vote',
            $frame instanceof PeerRequestOutcomeDTO => $frame->reply instanceof PeerVoterRecordStatusDTO ? 'the answer about the record' : null,
            $frame instanceof PeerTopicChangeDTO && $frame->change instanceof MembershipChange
                && $frame->change->value instanceof MembershipVoting => 'the published record',
            default => null,
        };
    }

    /** @return array{int, int} Place of the record in the order of records */
    private static function version(VoterSetRecord $record): array
    {
        return [$record->term, $record->number];
    }

    private static function link(string $one, string $other): string
    {
        return $one < $other ? $one . $other : $other . $one;
    }

    private function file(string $node): string
    {
        return $this->directory . '/' . $node . '/' . VoterSetStore::FILE_NAME;
    }

    /** @return string Steps so far and the last frames, for a failed check */
    private function story(): string
    {
        return implode("\n", [...array_slice(array_column($this->points, 'step'), -15), '--', ...array_slice($this->network->journal(), -25)]);
    }
}

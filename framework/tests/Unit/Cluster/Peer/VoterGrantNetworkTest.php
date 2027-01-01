<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\Consensus\VoterSetStore;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Constants\CliCommands;
use Hilos\Constants\ExitCode;
use Hilos\Core\CLI\Commands\ClusterVoteGrantCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Hilos;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Socket;

/**
 * An operator gives a master a vote through the command port of any node (HIL-2792).
 *
 * Masters A, B and C vote and A leads in term 2, D is a master without a vote, and the worker keeps no voter
 * file and only knows who leads. Real peer servers and voter files over scripted links; every command enters
 * through a real {@see CommandClient}, and in the first case {@see ClusterVoteGrantCommand} itself sends it.
 * Time is virtual: it moves only when the test gives the masters a turn.
 */
final class VoterGrantNetworkTest extends TestCase
{
    use ScriptedVoterMasters;

    private const string GRANT_D = 'd00000000000000d';
    private const string GRANT_E = 'e00000000000000e';

    /** Virtual seconds after which masters without a leader have certainly elected another one */
    private const float ELECTION = 4.0;

    /** @var array<string, ScriptedPeerPipe> Latest link between two nodes, by the names of both ends in ascending order */
    private array $pipes = [];

    /** @var list<string> Masters whose clock the test keeps going */
    private array $running = [];

    /** Process-clock seconds of the last turn taken */
    private float $now = 0.0;

    /** @var list<array{CommandClient, Socket}> Open command socket pairs */
    private array $consoles = [];

    protected function setUp(): void
    {
        $this->openNetwork();
    }

    protected function tearDown(): void
    {
        foreach ($this->consoles as [$client, $console]) {
            $client->close();
            socket_close($console);
        }
        $this->closeNetwork();
    }

    public function testAVoteAskedForOnAWorkerIsGivenByTheLeaderAndSavedByAllFourMasters(): void
    {
        $this->leadWithCandidate();
        $kept = $this->state('a')->record;
        $exchanges = [];
        $command = $this->commandOn('worker', function (CommandRequestDTO $request, Closure $read) use (&$exchanges): CommandReplyDTO {
            if ($request->command === CliCommands::CLUSTER_VOTE_GRANT) {
                self::assertSame([], $read(), 'The answer waits for a majority of the new voter set');
                $this->pass(0.5);
            }
            $replies = $read();
            self::assertCount(1, $replies);
            $exchanges[] = [$request, $replies[0]];
            return $replies[0];
        });

        // The nodes log to the same output, so the result is looked for as a line of its own.
        $this->expectOutputRegex('/^Node d: vote granted\. Voter set 2: a, b, c, d \(majority 3\)$/m');
        self::assertSame(ExitCode::SUCCESS, $command->execute([], ['d']));

        $changeId = $exchanges[0][0]->payload['changeId'];
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), $changeId);
        self::assertEquals([
            [$this->statusRequest('d', null, $changeId), $this->answer('d', 'not_started', $kept, 2)],
            [$this->grantRequest('d', 1, $changeId), $this->answer('d', 'accepted', $written, 3)],
        ], $exchanges);
        $this->assertSavedByAll($written);
        foreach (['a', 'b', 'c', 'd'] as $node) {
            self::assertSame(3, $this->coordinator($node)->quorumSize(), "Threshold of {$node}");
            self::assertSame('a', $this->coordinator($node)->leaderId(), "Leader of {$node}");
        }
        self::assertTrue($this->coordinator('d')->hasVote());
    }

    public function testARepeatIsToldOfTheSameVoteAndChangesNothing(): void
    {
        $this->leadWithCandidate();
        $written = $this->giveVoteToD();

        $accepted = $this->answer('d', 'accepted', $written, 3);
        self::assertEquals($accepted, $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)), 'The same command again');
        self::assertEquals(
            $accepted,
            $this->ask('b', $this->grantRequest('d', 2, self::GRANT_D)),
            'The identifier is compared before the number',
        );
        self::assertEquals(
            $this->answer('d', 'already_voter', $written, 3),
            $this->ask('worker', $this->grantRequest('d', 2, self::GRANT_E)),
            'A new command for a master that has its vote',
        );
        self::assertEquals(
            $this->answer('a', 'already_voter', $written, 3),
            $this->ask('worker', $this->grantRequest('a', 2, self::GRANT_E)),
            'The leader has a vote too, though it holds no link to itself',
        );
        $this->pass(0.5);
        $this->assertSavedByAll($written);
    }

    public function testACandidateThatIsNotReadyOrMissesALinkIsRefusedWithTheVoterSetThatStays(): void
    {
        $this->lead();
        $this->addCandidate('d', 'a', 'b');
        $record = $this->state('a')->record;

        self::assertEquals(
            $this->refusal('Node worker: candidate_not_ready (voter set 1: a, b, c; majority 2). It must run as a master, have a working link'
                . ' to the leader and have saved this voter set. Check its role, link and log, then repeat the command.'),
            $this->ask('worker', $this->grantRequest('worker', 1, self::GRANT_E)),
        );
        self::assertEquals(
            $this->refusal('Node d: candidate_not_linked (voter set 1: a, b, c; majority 2). It has no link to c. Restore these links.'
                . ' The vote of a voter that is gone has to be removed first.'),
            $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)),
        );
        $this->pass(0.5);
        self::assertEquals($record, $this->state('a')->record);

        $this->connect('c', 'd');
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        self::assertSame('accepted', $read()[0]->payload['result'], 'The refused command had started nothing, so the same one goes through');
    }

    public function testASecondChangeIsRefusedWithoutAVoterSetWhileTheFirstOneIsOnItsWay(): void
    {
        $this->leadWithCandidate();
        $before = $this->state('a')->record;
        $inFlight = $this->answer('d', 'in_flight', null, null);
        $another = ': change_in_flight. Another change is on its way. Repeat the command after it ends.';

        // The candidate is being asked, and the voter set of before still stands.
        $this->pipe('a', 'd')->hold('d');
        $first = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        self::assertEquals($this->refusal('Node e' . $another), $this->ask('b', $this->grantRequest('e', 1, self::GRANT_E)));
        self::assertEquals($inFlight, $this->ask('b', $this->grantRequest('d', 1, self::GRANT_D)));
        self::assertEquals($inFlight, $this->ask('b', $this->statusRequest('d', 1, self::GRANT_D)));
        self::assertEquals($this->answer('e', 'not_started', $before, 2), $this->ask('b', $this->statusRequest('e', null, self::GRANT_E)));
        self::assertEquals($before, $this->state('a')->record);

        // The record is written, and the next leader could still cancel it.
        $this->pipe('a', 'd')->release('d');
        $this->network->run();
        self::assertSame(2, $this->state('a')->record->number, 'Precondition: the record of the change is on disk');
        self::assertEquals($this->refusal('Node e' . $another), $this->ask('b', $this->grantRequest('e', 2, self::GRANT_E)));
        self::assertEquals($this->refusal('Node e' . $another), $this->ask('b', $this->statusRequest('e', null, self::GRANT_E)));
        self::assertEquals($inFlight, $this->ask('b', $this->grantRequest('d', 1, self::GRANT_D)));
        self::assertEquals($inFlight, $this->ask('b', $this->statusRequest('d', 1, self::GRANT_D)));
        self::assertSame([], $first(), 'The first caller still waits for its own answer');

        $this->pass(0.5);
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertEquals([$this->answer('d', 'accepted', $written, 3)], $first());
    }

    public function testAnAnswerLostOnTheWayIsUnknownAndReadByTheSameIdentifier(): void
    {
        $this->leadWithCandidate();
        $this->pipe('a', 'worker')->hold('a');
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        $this->assertSavedByAll($written);
        self::assertSame([], $read());

        $this->pipe('a', 'worker')->cut();
        $this->network->run();
        $this->network->outlast('worker', 'a');
        $this->network->run();
        self::assertEquals([$this->answer('d', 'unknown', null, null)], $read());

        $this->connect('worker', 'a');
        self::assertEquals($this->answer('d', 'accepted', $written, 3), $this->ask('worker', $this->statusRequest('d', 1, self::GRANT_D)));
        $this->assertSavedByAll($written);
    }

    public function testANextLeaderThatHasTheRecordReportsTheChangeOfTheFormerOneAsAccepted(): void
    {
        $this->leadWithCandidate();
        foreach (['b', 'c'] as $node) {
            $this->connect('worker', $node);
        }
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        self::assertSame([2, 2, 2, 2], $this->savedNumbers(), 'Precondition: the record has reached the others with the state of A');
        self::assertSame([], $read(), 'Precondition: A has not asked anybody yet, so nothing is accepted');

        $this->loseA();
        self::assertEquals([$this->answer('d', 'unknown', null, null)], $read());
        $this->pass(self::ELECTION);

        $leader = $this->coordinator('b')->leaderId();
        self::assertNotNull($leader);
        $completed = new VoterSetRecord($this->coordinator($leader)->term(), 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertGreaterThan(2, $completed->term, 'The next leader has written the record in its own term');
        self::assertEquals($this->answer('d', 'accepted', $completed, 3), $this->ask('worker', $this->statusRequest('d', 1, self::GRANT_D)));
    }

    public function testANextLeaderWithoutTheRecordReportsTheChangeAsNotStartedAndARepeatAppliesItOnce(): void
    {
        $this->leadWithCandidate();
        foreach (['b', 'c'] as $node) {
            $this->connect('worker', $node);
        }
        $this->pipe('a', 'd')->hold('d');
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        foreach (['b', 'c', 'd'] as $node) {
            $this->pipe('a', $node)->hold('a');
        }
        $this->pipe('a', 'd')->release('d');
        $this->network->run();
        self::assertSame([2, 1, 1, 1], $this->savedNumbers(), 'Precondition: only A has the record of the change');

        $this->loseA();
        self::assertEquals([$this->answer('d', 'unknown', null, null)], $read());
        $this->pass(self::ELECTION);

        $leader = $this->coordinator('b')->leaderId();
        self::assertNotNull($leader);
        $term = $this->coordinator($leader)->term();
        $kept = new VoterSetRecord($term, 1, $this->pairs('a', 'b', 'c'), null);
        self::assertEquals($this->answer('d', 'not_started', $kept, 2), $this->ask('worker', $this->statusRequest('d', 1, self::GRANT_D)));

        $this->bringBack('a', 'b', 'c', 'd');
        $this->pass(0.5);
        self::assertEquals($kept, $this->state('a')->record, 'A gives up the record that only it had');
        $repeat = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        $written = new VoterSetRecord($term, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertEquals([$this->answer('d', 'accepted', $written, 3)], $repeat());
        self::assertEquals($this->answer('d', 'accepted', $written, 3), $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)));
        $this->assertSavedByAll($written);
    }

    public function testACommandFromAFormerNumberIsToldTheCurrentVoterSet(): void
    {
        $this->leadWithCandidate();
        $written = $this->giveVoteToD();

        self::assertEquals(
            $this->answer('e', 'stale_number', $written, 3),
            $this->ask('worker', $this->statusRequest('e', 1, self::GRANT_E)),
            'A reading answers with the voter set a new command starts from',
        );
        self::assertEquals($this->answer('e', 'not_started', $written, 3), $this->ask('worker', $this->statusRequest('e', null, self::GRANT_E)));
        self::assertEquals(
            $this->refusal('Node e: stale_number (voter set 2: a, b, c, d; majority 3). The voter set has changed since this command was given.'),
            $this->ask('worker', $this->grantRequest('e', 1, self::GRANT_E)),
        );
        $this->assertSavedByAll($written);
    }

    public function testAVoterWithoutALinkAndAVoterWithANewFileAreRefusedForDifferentReasons(): void
    {
        $this->lead();
        $record = $this->state('a')->record;
        $this->running = ['a', 'b'];
        $this->network->restart('c');
        $this->network->run();

        self::assertEquals(
            $this->refusal('Node c: voter_unavailable (voter set 1: a, b, c; majority 2). It is in the voter set, but the leader has no working'
                . ' voter link to it. Check its role, link and log.'),
            $this->ask('worker', $this->grantRequest('c', 1, self::GRANT_E)),
        );
        self::assertEquals(
            $this->refusal('Node d: no_majority (voter set 1: a, b, c; majority 2). Too few voters of the new set are linked to the leader.'),
            $this->ask('worker', $this->grantRequest('d', 1, self::GRANT_D)),
            'With C away A and B would be too few for a set of four',
        );

        $former = $this->pairs('c');
        unlink($this->directory . '/c/' . VoterSetStore::FILE_NAME);
        $this->bringBack('c', 'a', 'b');
        $this->pass(0.5);
        self::assertNotEquals($former, $this->pairs('c'), 'Precondition: C has a new voter file');
        self::assertEquals(
            $this->refusal('Node c: voter_file_replaced (voter set 1: a, b, c; majority 2). Its vote belongs to its former voter file.'
                . ' Remove that vote first, then repeat the command.'),
            $this->ask('worker', $this->grantRequest('c', 1, self::GRANT_E)),
        );
        self::assertEquals($record, $this->state('a')->record);
    }

    /** A, B and C follow A, which has its record confirmed in term 2, and the worker has a link to A alone. */
    private function lead(): void
    {
        foreach (self::INITIAL as $node) {
            $this->addMaster($node);
        }
        $record = new VoterSetRecord(1, 1, $this->pairs(...self::INITIAL), null);
        foreach (self::INITIAL as $node) {
            $this->save($node, $record, 1);
            $this->network->restart($node);
            $this->bindCommands($node);
        }
        $this->connect('a', 'b');
        $this->connect('a', 'c');
        $this->connect('b', 'c');
        $this->tick('a', 0.0);
        $this->tick('a', 1.0);
        $this->network->run();
        $this->now = hrtime(true) / 1e9;
        $this->running = self::INITIAL;
        $this->pass(0.5);
        self::assertTrue($this->coordinator('a')->amLeader());
        self::assertSame(self::INITIAL, $this->coordinator('a')->confirmedVoterIds());

        $this->network->addNode('worker', NodeRole::Slave, stateDirectory: $this->nodeDirectory('worker'));
        $server = $this->network->server('worker');
        $this->network->within('worker', static function () use ($server): void {
            $leadership = new MembershipLeadership();
            new ReflectionProperty(PeerServer::class, 'membershipLeadership')->setValue($server, $leadership);
            Hilos::$cluster->registerLeadership($leadership);
        });
        $this->bindCommands('worker');
        $this->connect('worker', 'a');
        self::assertNull($this->network->within('worker', static fn () => Hilos::$cluster->voterSetControl()));
    }

    /** As {@see lead()}, with D ready to get a vote: linked to every master, it has saved the record of the leader. */
    private function leadWithCandidate(): void
    {
        $this->lead();
        $this->addCandidate('d', ...self::INITIAL);
        self::assertEquals($this->state('a')->record, $this->state('d')->record);
        self::assertFalse($this->coordinator('d')->hasVote());
    }

    private function addCandidate(string $node, string ...$linked): void
    {
        $this->addMaster($node);
        $this->bindCommands($node);
        foreach ($linked as $other) {
            $this->connect($other, $node);
        }
        // A master that was never given a turn takes its leader for alive whatever the clock says.
        $this->tick($node, $this->now);
        $this->running[] = $node;
        $this->pass(0.5);
    }

    /** @return VoterSetRecord Accepted record that gives D its vote */
    private function giveVoteToD(): VoterSetRecord
    {
        $read = $this->send('worker', $this->grantRequest('d', 1, self::GRANT_D));
        $this->pass(0.5);
        $written = new VoterSetRecord(2, 2, $this->pairs('a', 'b', 'c', 'd'), self::GRANT_D);
        self::assertEquals([$this->answer('d', 'accepted', $written, 3)], $read());
        return $written;
    }

    /** The process of A dies with its links, and nobody waits for its session any longer. */
    private function loseA(): void
    {
        $this->running = array_values(array_diff($this->running, ['a']));
        $this->network->restart('a');
        $this->network->run();
        $this->network->outlast('worker', 'a');
        $this->network->run();
    }

    /** A node that died comes back from what its directory holds now. */
    private function bringBack(string $node, string ...$linked): void
    {
        $this->network->restart($node);
        $this->bindCommands($node);
        foreach ($linked as $other) {
            $this->connect($node, $other);
        }
        $this->tick($node, $this->now);
        $this->running[] = $node;
    }

    private function bindCommands(string $node): void
    {
        $this->network->within($node, $this->network->server($node)->bindLeaderCommands(...));
    }

    private function connect(string $dialer, string $acceptor): void
    {
        $ends = [$dialer, $acceptor];
        sort($ends);
        $this->pipes[implode('-', $ends)] = $this->network->link($dialer, $acceptor);
        $this->network->run();
    }

    private function pipe(string $one, string $other): ScriptedPeerPipe
    {
        return $this->pipes["{$one}-{$other}"];
    }

    /** @param float $seconds Virtual time in which every running master takes a turn each tenth of a second */
    private function pass(float $seconds): void
    {
        for ($left = (int)round($seconds * 10); $left > 0; --$left) {
            $this->now += 0.1;
            foreach ($this->running as $node) {
                $this->tick($node, $this->now);
                $this->network->run();
            }
        }
    }

    /** @return list<int> Numbers of the records A, B, C and D have on disk */
    private function savedNumbers(): array
    {
        return array_map(fn (string $node): int => $this->state($node)->record->number, ['a', 'b', 'c', 'd']);
    }

    private function assertSavedByAll(VoterSetRecord $record): void
    {
        foreach (['a', 'b', 'c', 'd'] as $node) {
            self::assertEquals($record, $this->state($node)->record, "Record of {$node}");
        }
    }

    /**
     * @param string $origin Node whose command port the operator's command talks to
     * @param Closure(CommandRequestDTO, Closure(): list<CommandReplyDTO>): CommandReplyDTO $exchange Takes a request that was
     *        sent and the reader of its replies, and gives the reply the command gets
     * @return ClusterVoteGrantCommand Operator's command with the port of that node in place of its TCP channel
     */
    private function commandOn(string $origin, Closure $exchange): ClusterVoteGrantCommand
    {
        $channel = function (string $name, array $payload) use ($origin, $exchange): CommandChannelResult {
            $request = new CommandRequestDTO('vote', $name, $payload);
            return CommandChannelResult::replied($exchange($request, $this->send($origin, $request)), $origin);
        };
        return new class ($channel) extends ClusterVoteGrantCommand {
            public function __construct(private readonly Closure $channel)
            {
            }

            protected function sendCommand(string $command, array $payload, ?float $waitSeconds = null): CommandChannelResult
            {
                return ($this->channel)($command, $payload);
            }
        };
    }

    private function grantRequest(string $nodeId, int $number, string $changeId): CommandRequestDTO
    {
        return $this->request(CliCommands::CLUSTER_VOTE_GRANT, $nodeId, $number, $changeId);
    }

    private function statusRequest(string $nodeId, ?int $number, string $changeId): CommandRequestDTO
    {
        return $this->request(ClusterCommandConstants::VOTE_STATUS_COMMAND, $nodeId, $number, $changeId);
    }

    private function request(string $command, string $nodeId, ?int $number, string $changeId): CommandRequestDTO
    {
        return new CommandRequestDTO('vote', $command, ['nodeId' => $nodeId, 'voterSetNumber' => $number, 'changeId' => $changeId]);
    }

    /**
     * @param string $nodeId Master the command names
     * @param string $result Expected result
     * @param ?VoterSetRecord $record Accepted voter set the reply carries, if any
     * @param ?int $quorumSize Its majority threshold
     * @return CommandReplyDTO Exact reply of the command port
     */
    private function answer(string $nodeId, string $result, ?VoterSetRecord $record, ?int $quorumSize): CommandReplyDTO
    {
        return CommandReplyDTO::ok('vote', [
            'nodeId' => $nodeId, 'result' => $result, 'voterSet' => $record?->toArray(), 'quorumSize' => $quorumSize,
        ]);
    }

    private function refusal(string $message): CommandReplyDTO
    {
        return CommandReplyDTO::error('vote', $message);
    }

    /**
     * @param string $origin Node taking the command
     * @param CommandRequestDTO $request Command that is answered without a turn of the masters
     * @return CommandReplyDTO Its single answer
     */
    private function ask(string $origin, CommandRequestDTO $request): CommandReplyDTO
    {
        $replies = $this->send($origin, $request)();
        self::assertCount(1, $replies);
        return $replies[0];
    }

    /**
     * Hands one request to the command port of a node and lets the network settle. The only place where a test
     * of this class meets the port, so what stands in front of the port can be put here.
     *
     * @param string $origin Node taking the command
     * @param CommandRequestDTO $request Command to send
     * @return Closure(): list<CommandReplyDTO> Reads every reply now available on the command socket
     */
    private function send(string $origin, CommandRequestDTO $request): Closure
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        [$socket, $console] = $pair;
        self::assertTrue(socket_set_nonblock($socket));
        self::assertTrue(socket_set_nonblock($console));
        $client = new CommandClient($socket, new CommandServer('127.0.0.1', 0));
        $this->consoles[] = [$client, $console];
        $line = $request->toJson() . "\n";
        self::assertSame(strlen($line), socket_write($console, $line));
        $this->network->within($origin, $client->read(...));
        $this->network->run();
        return function () use ($origin, $client, $console): array {
            $this->network->within($origin, $client->write(...));
            $bytes = '';
            // warning-suppressed: a nonblocking console may have no reply yet
            while (($chunk = @socket_read($console, 65_536)) !== false && $chunk !== '') {
                $bytes .= $chunk;
            }
            socket_clear_error($console);
            return array_map(CommandReplyDTO::fromJson(...), array_values(array_filter(explode("\n", $bytes))));
        };
    }
}

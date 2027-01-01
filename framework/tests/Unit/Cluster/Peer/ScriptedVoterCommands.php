<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\ClusterCommandConstants;
use Hilos\Cluster\Consensus\VoterSetRecord;
use Hilos\Cluster\NodeRole;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Topic\MembershipLeadership;
use Hilos\Constants\CliCommands;
use Hilos\Core\CLI\Commands\AbstractClusterVoteCommand;
use Hilos\Core\CLI\Commands\CommandChannelResult;
use Hilos\Hilos;
use Hilos\Socket\Client\CommandClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\CommandServer;
use ReflectionProperty;
use Socket;

/**
 * Vote commands at the command ports of a scripted network, each through a real {@see CommandClient}.
 *
 * Masters A, B and C vote and A leads in term 2. The worker keeps no voter file and only knows who leads. Time is
 * virtual: it moves only when the test gives the masters a turn.
 */
trait ScriptedVoterCommands
{
    use ScriptedVoterMasters;

    /** @var array<string, ScriptedPeerPipe> Latest link between two nodes, by the names of both ends in ascending order */
    private array $pipes = [];

    /** @var list<string> Masters whose clock the test keeps going */
    private array $running = [];

    /** Process-clock seconds of the last turn taken */
    private float $now = 0.0;

    /** @var list<array{CommandClient, Socket}> Open command socket pairs */
    private array $consoles = [];

    private function closeCommandPorts(): void
    {
        foreach ($this->consoles as [$client, $console]) {
            $client->close();
            socket_close($console);
        }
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

    /** @param list<string> $nodes Masters that must have exactly this record on disk */
    private function assertSavedBy(array $nodes, VoterSetRecord $record): void
    {
        foreach ($nodes as $node) {
            self::assertEquals($record, $this->state($node)->record, "Record of {$node}");
        }
    }

    private function grantRequest(string $nodeId, int $number, string $changeId): CommandRequestDTO
    {
        return $this->request(CliCommands::CLUSTER_VOTE_GRANT, $nodeId, $number, $changeId);
    }

    private function revokeRequest(string $nodeId, int $number, string $changeId): CommandRequestDTO
    {
        return $this->request(CliCommands::CLUSTER_VOTE_REVOKE, $nodeId, $number, $changeId);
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
     * @template TCommand of AbstractClusterVoteCommand
     * @param class-string<TCommand> $commandClass Operator's command that changes a vote
     * @param string $origin Node whose command port takes the place of its TCP channel
     * @param list<array{CommandRequestDTO, CommandReplyDTO}> $exchanges Gets every request of the command with its reply, in order
     * @return TCommand Command whose request for the change is answered after half a second of the masters' turns
     */
    private function commandOn(string $commandClass, string $origin, array &$exchanges): AbstractClusterVoteCommand
    {
        $command = $this->createPartialMock($commandClass, ['sendCommand']);
        $command->method('sendCommand')->willReturnCallback(
            function (string $name, array $payload) use ($origin, &$exchanges): CommandChannelResult {
                $request = new CommandRequestDTO('vote', $name, $payload);
                $read = $this->send($origin, $request);
                if ($name !== ClusterCommandConstants::VOTE_STATUS_COMMAND) {
                    self::assertSame([], $read(), 'The answer waits for a majority of the new voter set');
                    $this->pass(0.5);
                }
                $replies = $read();
                self::assertCount(1, $replies);
                $exchanges[] = [$request, $replies[0]];
                return CommandChannelResult::replied($replies[0], $origin);
            },
        );
        return $command;
    }

    /**
     * Hands one request to the command port of a node and lets the network settle. The only place where a test
     * with this trait meets the port, so what stands in front of the port can be put here.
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

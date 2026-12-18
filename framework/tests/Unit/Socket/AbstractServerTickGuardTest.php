<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\Core\EventLoop\EventLoop;
use Closure;
use Hilos\Cluster\Exception\ClusterException;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Daemon\ContainedFailureSink;
use Hilos\Core\Daemon\Master\MasterFailureUnit;
use Hilos\Core\Exception\InvalidJsonException;
use Hilos\Socket\Client\ClientInterface;
use Hilos\Socket\Server\AbstractServer;
use Hilos\Socket\SocketException;
use Hilos\Utils\ClientReadFailureLog;
use Hilos\Utils\Logger;
use PHPUnit\Framework\TestCase;
use Random\RandomException;
use RuntimeException;
use Throwable;

/**
 * What the server tick does with a client that fails (HIL-569).
 *
 * The master reads one client through two paths - the epoll callback and this tick -
 * and until now only the first of them contained a failure. A line that did not
 * decode, a frame with an opcode nobody knows or an HTTP request at a WebSocket port
 * left the tick uncaught and took the whole master process with it; which of the two
 * paths saw the bytes first was a race.
 *
 * The guard closes that: whatever a client throws ends as a closed connection and a
 * line in the journal, and the level tells the routine from the alarming by the
 * marker the failure carries. The one exception is a failure that is the node's own -
 * the refusal of the secure random source - which passes through untouched, because
 * the decision to stop belongs to the manager and not to a server (HIL-568).
 *
 * Since HIL-619 the tick also reports what it contained, to the sink the manager wires
 * in at registration. A server that was never handed one ticks exactly as it did before
 * there was anything to hand over.
 */
final class AbstractServerTickGuardTest extends TestCase
{
    /** Temporary main log file the assertions read the written line back from */
    private string $logFile = '';

    protected function setUp(): void
    {
        $this->logFile = (string)tempnam(sys_get_temp_dir(), 'hilos-tick-guard-log');
        Logger::setLogFile($this->logFile);
        ClientReadFailureLog::reset();
    }

    protected function tearDown(): void
    {
        Logger::resetLogFile();
        ClientReadFailureLog::reset();

        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    public function testInputThatCouldNotBeParsedClosesTheClientAndLeavesTheServerTicking(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $client = $server->seedClient(new InvalidJsonException('Payload does not decode as JSON: Syntax error'));

        $server->onTick();

        $this->assertTrue($client->closed);
        $this->assertSame([], $server->getClients());
    }

    public function testInputThatCouldNotBeParsedIsWrittenAsTheRoutineEventItIs(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $server->seedClient(new InvalidJsonException('Payload does not decode as JSON: Syntax error'));

        $server->onTick();

        $logged = $this->logged();
        $this->assertStringContainsString('WARNING:', $logged);
        $this->assertStringNotContainsString('ERROR:', $logged);
        $this->assertStringContainsString('Syntax error', $logged);
    }

    public function testAFailureCarryingNoMarkerIsWrittenAsAnErrorAndStillDropsTheClient(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $client = $server->seedClient(new RuntimeException('worker table is out of shape'));

        $server->onTick();

        $logged = $this->logged();
        $this->assertStringContainsString('ERROR:', $logged);
        $this->assertStringContainsString('worker table is out of shape', $logged);
        $this->assertTrue($client->closed);
        $this->assertSame([], $server->getClients());
    }

    public function testABrokenTransportIsWrittenAsTheRoutineEventItIs(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $client = $server->seedClient(new SocketException('Connection reset by peer'));

        $server->onTick();

        $logged = $this->logged();
        $this->assertStringContainsString('WARNING:', $logged);
        $this->assertStringNotContainsString('ERROR:', $logged);
        $this->assertStringContainsString('Connection reset by peer', $logged);
        $this->assertTrue($client->closed);
        $this->assertSame([], $server->getClients());
    }

    /**
     * The regression HIL-568 closed: a catch-all that also swallowed this refusal
     * would leave the node minting handshake secrets it cannot make unguessable.
     */
    public function testTheRefusalOfTheSecureRandomSourcePassesTheGuardUntouched(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $client = $server->seedClient(new RandomException('source of randomness unavailable'));

        try {
            $server->onTick();
            $this->fail('The tick must not contain a refusal that belongs to the node.');
        } catch (RandomException $exception) {
            $this->assertSame('source of randomness unavailable', $exception->getMessage());
        }

        $this->assertFalse($client->closed);
        $this->assertSame('', $this->logged());
    }

    /**
     * Since HIL-2551 the refusal reaches the tick wrapped: a write to a peer link that cannot
     * obtain entropy throws the cluster's own exception with the refusal as its cause. The
     * guard lets the original refusal through, exactly as when it comes bare.
     */
    public function testTheRefusalOfTheSecureRandomSourceWrappedByAPeerWritePassesTheGuardUnwrapped(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $refusal = new RandomException('source of randomness unavailable');
        $client = $server->seedClient(new ClusterException('Could not obtain entropy while writing to the peer link', previous: $refusal));

        try {
            $server->onTick();
            $this->fail('The tick must not contain a refusal that belongs to the node, even a wrapped one.');
        } catch (RandomException $exception) {
            $this->assertSame($refusal, $exception);
        }

        $this->assertFalse($client->closed);
        $this->assertSame('', $this->logged());
    }

    public function testTheLineNamesTheServerTheClassAndWhereItCameFrom(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $server->seedClient(new InvalidJsonException('Payload does not decode as JSON: Syntax error'));

        $server->onTick();

        $logged = $this->logged();
        $this->assertStringContainsString('Error in client tick for tick-guard-test', $logged);
        $this->assertStringContainsString(InvalidJsonException::class, $logged);
        $this->assertStringContainsString('AbstractServerTickGuardTest.php:', $logged);
    }

    /**
     * A port under a stream of the same refusal writes the first few of them and then
     * counts, so one misbehaving peer cannot push everything else out of the journal.
     */
    public function testAStreamOfTheSameRefusalStopsWritingAfterTheFirstFewLines(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        for ($seeded = 0; $seeded < ClientReadFailureLog::BURST_LINES + 2; $seeded++) {
            $server->seedClient(new InvalidJsonException('Payload does not decode as JSON: Syntax error'));
        }

        $server->onTick();

        $this->assertSame(
            ClientReadFailureLog::BURST_LINES,
            substr_count($this->logged(), 'Error in client tick for tick-guard-test'),
        );

        ClientReadFailureLog::flushClosedWindows(microtime(true) + ClientReadFailureLog::WINDOW_SECONDS);

        $this->assertStringContainsString('Suppressed 2 more ' . InvalidJsonException::class, $this->logged());
    }

    public function testTheContainedFailureIsHandedToTheSinkTheManagerWiredIn(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $sink = new AbstractServerTickGuardTestSink();
        $server->setContainedFailureSink($sink);
        $server->seedClient(new InvalidJsonException('Payload does not decode as JSON: Syntax error'));

        $server->onTick();

        $this->assertCount(1, $sink->reported);
        $this->assertSame(MasterFailureUnit::CONNECTION, $sink->reported[0]->unit);
        $this->assertSame('tick-guard-test', $sink->reported[0]->address);
        $this->assertInstanceOf(InvalidJsonException::class, $sink->reported[0]->failure);
    }

    /**
     * A connection that reads without failing is nobody's news: the sink hears about
     * what was contained, and there is a difference between quiet and empty.
     */
    public function testASinkHearsNothingWhenNothingWasContained(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $sink = new AbstractServerTickGuardTestSink();
        $server->setContainedFailureSink($sink);
        $server->seedClient(null);

        $server->onTick();

        $this->assertSame([], $sink->reported);
    }

    /**
     * The tick of a server nobody wired a sink into is the tick as it was: the report is
     * an addition to the guard and not a condition of it.
     */
    public function testAServerWithoutASinkContainsItsFailureExactlyAsBefore(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $client = $server->seedClient(new InvalidJsonException('Payload does not decode as JSON: Syntax error'));

        $server->onTick();

        $this->assertTrue($client->closed);
        $this->assertSame([], $server->getClients());
        $this->assertStringContainsString('Error in client tick for tick-guard-test', $this->logged());
    }

    public function testAClientThatReadsWithoutFailingIsKept(): void
    {
        $server = new AbstractServerTickGuardTestServer();
        $client = $server->seedClient(null);

        $server->onTick();

        $this->assertSame(1, $client->reads);
        $this->assertFalse($client->closed);
        $this->assertSame([$client], $server->getClients());
        $this->assertSame('', $this->logged());
    }

    /**
     * @return string Everything the tick wrote to the journal
     */
    private function logged(): string
    {
        return (string)file_get_contents($this->logFile);
    }
}

/**
 * A server that ticks the clients the test hands it and nothing else: it opens no
 * socket, so the accept path and its client factory are never reached.
 */
final class AbstractServerTickGuardTestServer extends AbstractServer
{
    public function __construct()
    {
        parent::__construct('127.0.0.1', 0);
    }

    /**
     * Puts a client in front of the tick as an accepted connection would.
     *
     * @param ?Throwable $failure Failure the client's read hands back, or null to read quietly
     * @return AbstractServerTickGuardTestClient Client the tick will see
     */
    public function seedClient(?Throwable $failure): AbstractServerTickGuardTestClient
    {
        $client = new AbstractServerTickGuardTestClient($failure);
        $this->addClient($client);

        return $client;
    }

    /**
     * @return string Server name the journal line names
     */
    public function getServerName(): string
    {
        return 'tick-guard-test';
    }

    protected function onStart(): void
    {
    }

    /**
     * @param resource $socket Client socket
     * @return ClientInterface Never returned; the test accepts no connection
     * @throws SocketException Always
     */
    protected function onCreateClient($socket): ClientInterface
    {
        throw new SocketException('the tick guard test accepts no connection');
    }
}

/**
 * A client whose read fails the way the test asked it to, and which remembers being
 * closed; nothing else about it is exercised.
 */
final class AbstractServerTickGuardTestClient implements ClientInterface
{
    /** @var bool True once the tick closed this client */
    public bool $closed = false;

    /** @var int Number of reads that ran to the end */
    public int $reads = 0;

    /**
     * @param ?Throwable $failure Failure the read hands back, or null to read quietly
     */
    public function __construct(private readonly ?Throwable $failure)
    {
    }

    /**
     * @param EventLoop $loop Test owner's loop
     * @param Closure(): void $wake Test owner's bounded portion
     */
    public function attachEventLoop(EventLoop $loop, Closure $wake): void
    {
    }

    /** Releases the test transport's loop binding, when it has one. */
    public function detachEventLoop(): void
    {
    }

    /**
     * @throws Throwable The failure this client was built with, when it was built with one
     */
    public function read(): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->reads++;
    }

    /**
     * @return null No socket behind this client
     */
    public function getSocket()
    {
        return null;
    }

    public function write(): void
    {
    }

    /**
     * @return bool Always false; the tick closes this client from its guard
     */
    public function shouldClose(): bool
    {
        return false;
    }

    public function markShouldClose(): void
    {
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function onTick(): void
    {
    }
}

/**
 * A sink that remembers what the tick handed it and does nothing else.
 */
final class AbstractServerTickGuardTestSink implements ContainedFailureSink
{
    /** @var list<ContainedFailure> Cards the tick reported, in order */
    public array $reported = [];

    /**
     * @param ContainedFailure $failure Failure the tick contained
     */
    public function reportContainedFailure(ContainedFailure $failure): void
    {
        $this->reported[] = $failure;
    }
}

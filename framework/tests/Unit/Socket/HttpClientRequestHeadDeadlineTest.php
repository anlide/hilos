<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Socket;

use Hilos\Constants\TimeConstants;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Socket\Client\HttpClient;
use Hilos\Socket\Transport\SocketTransportInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** Ordinary requests on a controlled transport and monotonic clock. */
final class HttpClientRequestHeadDeadlineTest extends TestCase
{
    private const string GET = "GET /status HTTP/1.1\r\nHost: localhost\r\n\r\n";

    private EventLoop $loop;
    private HttpClientDeadlineClock $client;
    private ?EnvAccessor $previousEnv;
    private string $incoming = '';
    private string $written = '';
    private int $writeLimit = PHP_INT_MAX;

    public function testTheDeadlineWakesAnEmptyConnectionWithItsOwnTick(): void
    {
        self::assertSame($this->deadlineIn(10_000), $this->timer()->getDeadline());

        $this->wakeFromTimer();
        self::assertSame($this->deadlineIn(10_000), $this->timer()->getDeadline(), 'An early wake preserves the deadline');
        self::assertFalse($this->client->shouldClose());

        $this->client->now += 10_000;
        $this->wakeFromTimer();

        self::assertNull($this->client->getSocket());
        self::assertSame('', $this->written);
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testRebindingKeepsTheOriginalDeadlineAndCancelsTheOldWake(): void
    {
        $oldTimer = $this->timer();
        $deadline = $oldTimer->getDeadline();
        $this->client->now += 2_000;
        $oldTimer->armAt(0.0);
        $this->loop->createReadyWork(function () use ($oldTimer): void {
            self::assertNull($oldTimer->getDeadline(), 'The old native timer has already fired');
            $this->bind();
        })->markReady();

        $this->loop->tick();
        $this->loop->tick();

        self::assertNotSame($oldTimer, $this->timer());
        self::assertSame($deadline, $this->timer()->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());
    }

    public function testAPartialHeadKeepsItsDeadlineAndTheReadClosesAtEquality(): void
    {
        $deadline = $this->timer()->getDeadline();
        $this->client->now += 9_999;
        $this->incoming = substr(self::GET, 0, -1);
        $this->client->read();
        self::assertSame($deadline, $this->timer()->getDeadline());
        self::assertFalse($this->client->shouldClose());

        ++$this->client->now;
        $this->incoming = substr(self::GET, -1);
        $this->client->read();

        self::assertTrue($this->client->shouldClose());
        self::assertSame('', $this->written);
    }

    public function testACompleteHeadCancelsTheDeadlineWhileWaitingForItsBody(): void
    {
        $this->client->now += 9_999;
        $this->incoming = "POST /status HTTP/1.1\r\nHost: localhost\r\nContent-Length: 2\r\n\r\n";
        $this->client->read();
        self::assertSame('', $this->written);
        self::assertNull($this->timer()->getDeadline());

        $this->client->now += 20_000;
        $this->client->read();
        self::assertFalse($this->client->shouldClose());
        $this->incoming = 'ok';
        $this->client->read();

        self::assertStringStartsWith('HTTP/1.1 200 OK', $this->written);
        self::assertSame($this->deadlineIn(10_000), $this->timer()->getDeadline());
        $this->loop->tick();
        $this->client->now += 10_000;
        $this->wakeFromTimer();
        self::assertNull($this->client->getSocket(), 'The empty keep-alive connection has its own deadline');
    }

    public function testFinalWriteReleasesACompleteBufferedHeadForTheNextPortion(): void
    {
        $this->writeLimit = 8;
        $this->incoming = self::GET . self::GET;
        $this->client->read();
        self::assertTrue($this->client->hasPendingWrite());
        self::assertNull($this->timer()->getDeadline());

        $this->client->now += 20_000;
        $this->client->read();
        self::assertFalse($this->client->shouldClose());
        $this->writeLimit = PHP_INT_MAX;
        $this->client->write();
        self::assertSame(1, substr_count($this->written, 'HTTP/1.1 200 OK'));
        self::assertNull($this->timer()->getDeadline());

        $this->client->now += 20_000;
        $this->loop->tick();

        self::assertSame(2, substr_count($this->written, 'HTTP/1.1 200 OK'));
        self::assertSame($this->deadlineIn(10_000), $this->timer()->getDeadline());
    }

    public function testFinalWriteStartsTheDeadlineForAnIncompleteBufferedHead(): void
    {
        $this->writeLimit = 8;
        $this->incoming = self::GET . substr(self::GET, 0, -1);
        $this->client->read();
        self::assertTrue($this->client->hasPendingWrite());
        self::assertNull($this->timer()->getDeadline());

        $this->client->now += 20_000;
        $this->writeLimit = PHP_INT_MAX;
        $this->client->write();
        self::assertSame(1, substr_count($this->written, 'HTTP/1.1 200 OK'));
        self::assertSame($this->deadlineIn(10_000), $this->timer()->getDeadline());
        $this->loop->tick();
        self::assertSame($this->deadlineIn(10_000), $this->timer()->getDeadline());
        self::assertFalse($this->loop->hasReadyWork());

        $this->client->now += 10_000;
        $this->wakeFromTimer();

        self::assertSame(1, substr_count($this->written, 'HTTP/1.1 200 OK'));
        self::assertNull($this->client->getSocket());
    }

    private function wakeFromTimer(): void
    {
        $this->timer()->armAt(0.0);
        $this->loop->tick();
        self::assertFalse($this->client->shouldClose(), 'The timer queues the guarded client portion');
        $this->loop->tick();
    }

    /** @param int $spanMs Milliseconds from the fixture's current moment */
    private function deadlineIn(int $spanMs): float
    {
        return ($this->client->now + $spanMs) / TimeConstants::MS_PER_SECOND;
    }

    private function timer(): EventLoopTimer
    {
        return new ReflectionProperty(HttpClient::class, 'requestHeadTimer')->getValue($this->client);
    }

    protected function setUp(): void
    {
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        $this->loop = new EventLoop();
        $transport = $this->createStub(SocketTransportInterface::class);
        $transport->method('read')->willReturnCallback(function (int $length): string {
            $bytes = substr($this->incoming, 0, $length);
            $this->incoming = substr($this->incoming, strlen($bytes));
            return $bytes;
        });
        $transport->method('write')->willReturnCallback(function (string $bytes): int {
            $acknowledged = substr($bytes, 0, $this->writeLimit);
            $this->written .= $acknowledged;
            return strlen($acknowledged);
        });
        $this->client = new HttpClientDeadlineClock($transport);
        $this->bind();
        $this->loop->tick();
    }

    private function bind(): void
    {
        $this->client->attachEventLoop($this->loop, function (): void {
            $this->client->read();
            $this->client->onTick();
            $this->client->write();
            if ($this->client->shouldClose()) {
                $this->client->close();
            }
        });
    }

    protected function tearDown(): void
    {
        $this->client->close();
        $this->loop->close();
        Hilos::$env = $this->previousEnv;
    }
}

/** Manual clock with the native loop's monotonic origin. */
final class HttpClientDeadlineClock extends HttpClient
{
    public int $now;

    /** @param SocketTransportInterface $transport Controlled reader and writer */
    public function __construct(SocketTransportInterface $transport)
    {
        $this->now = intdiv(hrtime(true), TimeConstants::NS_PER_MILLISECOND);
        parent::__construct(new stdClass(), $transport);
    }

    /** Models a client whose tick handles its own work. */
    public function onTick(): void
    {
    }

    protected function requestHeadNowMs(): int
    {
        return $this->now;
    }
}

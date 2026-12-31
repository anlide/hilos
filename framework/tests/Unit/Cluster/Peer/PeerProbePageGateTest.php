<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Cluster\Peer;

use Closure;
use Hilos\Cluster\Peer\PeerServer;
use Hilos\Cluster\Peer\Session\PeerNodeSession;
use Hilos\Cluster\Peer\Session\PeerSessionEndReason;
use Hilos\Cluster\Probe\ProbePageGate;
use Hilos\Cluster\Probe\ProbePageReleaseOutcome;
use Hilos\Constants\CliCommands;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Daemon\BrowserDeliveryTarget;
use Hilos\Core\Daemon\PendingPageIndex;
use Hilos\Core\EventLoop\EventLoop;
use Hilos\Core\EventLoop\EventLoopTimer;
use Hilos\Core\Http\RequestQueryParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Hilos;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Socket\Server\WebSocketServer;
use Hilos\Socket\WebSocket\Delivery\DeliveryCleanup;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Socket;

final class PeerProbePageGateTest extends TestCase
{
    private const string MASTER = 'browser-master';
    private const string SOURCE = 'source-node';
    private const string TOKEN = 'stock-run';
    private const string OTHER_TOKEN = 'another-run';
    private const string PAGE = 'adminProductStock';
    private const string DELIVERY_ID = '29';
    private const int SOURCE_ID = 1;

    private ScriptedPeerNetwork $network;
    private PeerServer $peer;
    private PeerNodeSession $session;
    private PageProbeTestWebSocketServer $browser;
    private EventLoop $loop;
    private ProbePageGate $gate;
    private PendingPageIndex $pages;
    private ?SignalRouter $previousRouter;
    private float $now;
    private string $hash;
    private bool $current = true;
    private int $resumes = 0;

    /** @var list<array{WebSocketClient, Socket}> Local fixture sockets */
    private array $tabs = [];

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->network = new ScriptedPeerNetwork();
        $this->network->addNode(self::MASTER);
        $this->network->addNode(self::SOURCE);
        $this->peer = $this->network->server(self::MASTER);
        $this->network->link(self::MASTER, self::SOURCE);
        $this->network->run();
        $session = $this->peer->pageDeliverySession(self::SOURCE);
        self::assertNotNull($session);
        $this->session = $session;

        $this->browser = new PageProbeTestWebSocketServer('127.0.0.1', 0);
        $this->now = hrtime(true) / TimeConstants::NS_PER_MILLISECOND / TimeConstants::MS_PER_SECOND;
        $this->hash = hash('sha256', 'test-browser-session');
        $this->loop = new EventLoop();
        $this->pages = new PendingPageIndex(static fn () => null, static function (): void {}, new DeliveryCleanup());
        $this->gate = new ProbePageGate(
            $this->browser->uniqueSessionTarget(...),
            $this->peer->pageDeliverySession(...),
            fn (): float => $this->now,
        );
        $this->browser->setPageProbeTargetRelease($this->gate->retireTarget(...));
        $this->gate->bind($this->loop);
    }

    protected function tearDown(): void
    {
        try {
            $this->gate->bind(null);
            $this->loop->close();
            foreach ($this->tabs as [$client, $socket]) {
                $this->browser->removeClient($client);
                $client->close();
                socket_close($socket);
            }
            $this->network->close();
        } finally {
            Hilos::$sr = $this->previousRouter;
        }
    }

    public function testMalformedAndUnavailableRequestsLeaveTheSlotEmpty(): void
    {
        self::assertFalse($this->arm()->isOk(), 'No indexed tab');
        $closing = $this->connect('closing');
        $closing->markShouldClose();
        self::assertFalse($this->arm()->isOk(), 'A closing tab cannot be selected');
        $this->browser->removeClient($closing);
        $tab = $this->connect('');
        self::assertFalse($this->arm()->isOk(), 'The tab has no key');
        $tab->acceptKey = 'tab';
        self::assertFalse($this->arm([CommandConstants::FIELD_NODE_ID => self::MASTER])->isOk(), 'The source must be remote');
        self::assertFalse($this->arm([CommandConstants::FIELD_NODE_ID => 'missing'])->isOk());
        foreach ([
            [ProbePageGate::FIELD_OPERATION => null],
            [ProbePageGate::FIELD_TOKEN => 'two words'],
            [ProbePageGate::FIELD_SESSION_TOKEN_HASH => strtoupper($this->hash)],
            [ProbePageGate::FIELD_SESSION_TOKEN_HASH => 42],
            [ProbePageGate::FIELD_PAGE => ''],
            [ProbePageGate::FIELD_KIND => SignalTypeConstants::PAGE_UNSUBSCRIBE],
            [CommandConstants::FIELD_NODE_ID => []],
            ['unexpected' => 'argument'],
        ] as $invalid) {
            self::assertFalse($this->arm($invalid)->isOk());
        }
        self::assertFalse($this->request([ProbePageGate::FIELD_OPERATION => 'arm', ProbePageGate::FIELD_TOKEN => self::TOKEN])->isOk());
        self::assertFalse($this->command('status')->isOk());

        $this->gate->bind(null);
        self::assertFalse($this->arm()->isOk());
        $this->gate->bind($this->loop);
        self::assertSame('armed', $this->arm()->payload[ProbePageGate::FIELD_PHASE]);
    }

    public function testOccupiedSlotAndCompletionBelongToTheirToken(): void
    {
        $tab = $this->connect('tab');
        $armed = $this->arm()->payload;
        self::assertFalse($this->arm()->isOk());
        self::assertFalse($this->arm([ProbePageGate::FIELD_TOKEN => self::OTHER_TOKEN])->isOk());
        foreach (['status', 'release', 'cancel'] as $operation) {
            self::assertFalse($this->command($operation, self::OTHER_TOKEN)->isOk());
        }
        self::assertFalse($this->request([
            ProbePageGate::FIELD_OPERATION => 'cancel', ProbePageGate::FIELD_TOKEN => self::TOKEN, 'unexpected' => 'argument',
        ])->isOk());
        self::assertFalse($this->command('release')->isOk(), 'An armed slot has no send to release');
        self::assertSame($armed, $this->command('status')->payload);

        self::assertTrue($this->capture($this->target($tab)));
        $released = $this->command('release')->payload;
        self::assertFalse($this->arm([ProbePageGate::FIELD_SESSION_TOKEN_HASH => str_repeat('0', strlen($this->hash))])->isOk());
        self::assertSame($released, $this->command('status')->payload);
        self::assertFalse($this->command('cancel', self::OTHER_TOKEN)->isOk());
        self::assertTrue($this->arm([ProbePageGate::FIELD_TOKEN => self::OTHER_TOKEN])->isOk());
        self::assertFalse($this->command('status')->isOk());
    }

    public function testArmPinsOneIndexedAddressAndFiltersTheAttempt(): void
    {
        $tab = $this->connect('tab');
        $extra = $this->connect('extra');
        self::assertFalse($this->arm()->isOk(), 'Two tabs are ambiguous');
        $this->browser->removeClient($extra);
        $this->setSessionHash($tab, str_repeat('0', strlen($this->hash)));
        self::assertFalse($this->arm()->isOk(), 'The indexed hash no longer belongs to the tab');
        $this->setSessionHash($tab, $this->hash);
        self::assertTrue($this->arm([ProbePageGate::FIELD_KIND => SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION])->isOk());
        $this->gate->retireSource($this->pages, self::SOURCE_ID);

        $otherTab = $this->connect('later');
        $target = $this->target($tab);
        $update = SignalTypeConstants::PAGE_UPDATE_SUBSCRIPTION;
        $otherSession = new PeerNodeSession($this->peer, self::SOURCE, 'replacement', 'new-start', static function (): void {});
        self::assertFalse($this->capture($this->target($otherTab), kind: $update));
        self::assertFalse($this->capture($target, kind: $update, page: 'other-page'));
        self::assertFalse($this->capture($target, kind: $update, session: $otherSession));
        self::assertFalse($this->capture($target));
        self::assertTrue($this->capture($target, kind: $update));
        $this->gate->retireSource($this->pages, self::SOURCE_ID + 1);
        self::assertFalse($this->capture($target, kind: $update, deliveryId: '30'));
        self::assertSame([
            ProbePageGate::FIELD_PHASE => 'held',
            ProbePageGate::FIELD_TOKEN => self::TOKEN,
            ProbePageGate::FIELD_PAGE => self::PAGE,
            ProbePageGate::FIELD_KIND => $update,
            CommandConstants::FIELD_NODE_ID => self::SOURCE,
            ProbePageGate::FIELD_DELIVERY_ID => self::DELIVERY_ID,
        ], $this->command('status')->payload);
        $this->gate->retireSource($this->pages, self::SOURCE_ID);
        $retired = $this->command('release')->payload;
        self::assertSame('retired', $retired[ProbePageGate::FIELD_PHASE]);
        self::assertSame(self::DELIVERY_ID, $retired[ProbePageGate::FIELD_DELIVERY_ID]);
        self::assertNull($this->slotTimer());
        self::assertSame(0, $this->resumes);
    }

    public function testReleaseRunsTheContinuationOnceAndRetainsOnlyItsReport(): void
    {
        $target = $this->target($this->connect('tab'));
        self::assertTrue($this->arm()->isOk());
        self::assertTrue($this->capture($target, resume: function (): ProbePageReleaseOutcome {
            ++$this->resumes;
            self::assertFalse($this->command('release')->isOk());
            return ProbePageReleaseOutcome::Transferred;
        }));
        $released = $this->command('release')->payload;
        self::assertSame('released', $released[ProbePageGate::FIELD_PHASE]);
        self::assertSame(self::DELIVERY_ID, $released[ProbePageGate::FIELD_DELIVERY_ID]);
        self::assertSame($released, $this->command('release')->payload);
        self::assertSame(1, $this->resumes);
        self::assertNull($this->slotTimer());

        self::assertTrue($this->arm([ProbePageGate::FIELD_TOKEN => self::OTHER_TOKEN])->isOk());
        self::assertTrue($this->capture($target));
        $this->current = false;
        self::assertSame('retired', $this->command('release', self::OTHER_TOKEN)->payload[ProbePageGate::FIELD_PHASE]);
        self::assertSame(1, $this->resumes);
    }

    public function testCancelClearsAnArmAndResumesOnlyAnAttemptThatIsStillCurrent(): void
    {
        $target = $this->target($this->connect('tab'));
        $receipt = [ProbePageGate::FIELD_PHASE => 'canceled', ProbePageGate::FIELD_TOKEN => self::TOKEN];
        self::assertTrue($this->arm()->isOk());
        self::assertSame($receipt, $this->command('cancel')->payload);
        self::assertSame($receipt, $this->command('cancel')->payload);
        self::assertFalse($this->capture($target));

        self::assertTrue($this->arm()->isOk());
        self::assertTrue($this->capture($target));
        self::assertSame($receipt, $this->command('cancel')->payload);
        self::assertSame($receipt, $this->command('cancel')->payload);
        self::assertSame(1, $this->resumes);
        self::assertFalse($this->command('status')->isOk());

        self::assertTrue($this->arm()->isOk());
        self::assertTrue($this->capture($target));
        $this->current = false;
        self::assertSame($receipt, $this->command('cancel')->payload);
        self::assertSame(1, $this->resumes);
    }

    public function testDeadlineRunsFromArmAndAnOldTimerCannotTouchTheNextSlot(): void
    {
        $target = $this->target($this->connect('tab'));
        self::assertTrue($this->arm()->isOk());
        $timer = $this->slotTimer();
        self::assertNotNull($timer);
        self::assertSame($this->now + 120.0, $timer->getDeadline());
        $onTimer = new ReflectionProperty(EventLoopTimer::class, 'callback');
        $oldCallback = $onTimer->getValue($timer);

        $this->now += 119.0;
        self::assertTrue($this->capture($target));
        self::assertSame('held', $this->command('status')->payload[ProbePageGate::FIELD_PHASE]);
        $this->now += 1.0;
        $oldCallback();
        self::assertSame('expired', $this->command('release')->payload[ProbePageGate::FIELD_PHASE]);
        self::assertSame(1, $this->resumes);
        self::assertNull($this->slotTimer());
        self::assertNull($timer->getDeadline());

        self::assertTrue($this->arm()->isOk());
        $oldCallback();
        self::assertSame('armed', $this->command('status')->payload[ProbePageGate::FIELD_PHASE]);
        $this->now += 120.0;
        self::assertFalse($this->capture($target), 'A due arm cannot capture before its timer callback runs');
        self::assertSame('expired', $this->command('status')->payload[ProbePageGate::FIELD_PHASE]);
        self::assertSame(1, $this->resumes);
    }

    public function testExactAddressAndPeerRetirementAndDetachFreeTheSlot(): void
    {
        $tab = $this->connect('tab');
        self::assertTrue($this->arm()->isOk());
        self::assertTrue($this->capture($this->target($tab)));
        $tab->acceptKey = 'replacement-tab-key';
        self::assertSame('retired', $this->command('status')->payload[ProbePageGate::FIELD_PHASE]);
        self::assertSame(0, $this->resumes);

        new ReflectionProperty(PeerServer::class, 'probePageGate')->setValue($this->peer, $this->gate);
        self::assertTrue($this->arm()->isOk());
        self::assertTrue($this->capture($this->target($tab)));
        $this->gate->retireSession(new PeerNodeSession($this->peer, self::SOURCE, 'other-session', 'other-start', static function (): void {}));
        self::assertSame('held', $this->command('status')->payload[ProbePageGate::FIELD_PHASE]);
        $this->network->within(self::MASTER, fn () => $this->session->session->end(PeerSessionEndReason::NewStart));
        self::assertNull($this->slotTimer(), 'Ending the chosen logical session clears its timer immediately');
        self::assertSame('retired', $this->command('release')->payload[ProbePageGate::FIELD_PHASE]);
        self::assertSame(0, $this->resumes);

        $this->network->restart(self::SOURCE);
        $this->network->link(self::MASTER, self::SOURCE);
        $this->network->run();
        $session = $this->peer->pageDeliverySession(self::SOURCE);
        self::assertNotNull($session);
        $this->session = $session;
        self::assertTrue($this->arm()->isOk());
        self::assertTrue($this->capture($this->target($tab)));
        $this->network->within(self::MASTER, $this->peer->detachEventLoop(...));
        self::assertFalse($this->command('status')->isOk());
        self::assertNull($this->slotTimer());
        self::assertSame(0, $this->resumes);
        $this->gate->bind($this->loop);
        self::assertSame('armed', $this->arm()->payload[ProbePageGate::FIELD_PHASE]);
    }

    /** @param array<string, mixed> $overrides Fields changed for this arm attempt */
    private function arm(array $overrides = []): CommandReplyDTO
    {
        return $this->request($overrides + [
            ProbePageGate::FIELD_OPERATION => 'arm',
            ProbePageGate::FIELD_TOKEN => self::TOKEN,
            ProbePageGate::FIELD_SESSION_TOKEN_HASH => $this->hash,
            ProbePageGate::FIELD_PAGE => self::PAGE,
            ProbePageGate::FIELD_KIND => SignalTypeConstants::PAGE_SUBSCRIBE,
            CommandConstants::FIELD_NODE_ID => self::SOURCE,
        ]);
    }

    private function command(string $operation, string $token = self::TOKEN): CommandReplyDTO
    {
        return $this->request([ProbePageGate::FIELD_OPERATION => $operation, ProbePageGate::FIELD_TOKEN => $token]);
    }

    /** @param array<string, mixed> $payload Local command payload */
    private function request(array $payload): CommandReplyDTO
    {
        return $this->gate->answer(new CommandRequestDTO('page-gate', CliCommands::CLUSTER_TEST_PAGE_GATE, $payload));
    }

    /** @param ?Closure(): ProbePageReleaseOutcome $resume Replacement continuation for the reentry check */
    private function capture(
        BrowserDeliveryTarget $target,
        string $kind = SignalTypeConstants::PAGE_SUBSCRIBE,
        string $page = self::PAGE,
        ?PeerNodeSession $session = null,
        string $deliveryId = self::DELIVERY_ID,
        ?Closure $resume = null,
    ): bool {
        return $this->gate->captures(
            $target, $session ?? $this->session, $page, $kind, $deliveryId, $this->pages, self::SOURCE_ID, fn (): bool => $this->current,
            $resume ?? function (): ProbePageReleaseOutcome {
                ++$this->resumes;
                return ProbePageReleaseOutcome::Transferred;
            },
        );
    }

    private function connect(string $key): WebSocketClient
    {
        $pair = [];
        self::assertTrue(socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair));
        $client = $this->browser->connect($pair[0], $key, $this->hash);
        $this->tabs[] = [$client, $pair[1]];
        return $client;
    }

    private function setSessionHash(WebSocketClient $client, string $hash): void
    {
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($client, $hash);
    }

    private function target(WebSocketClient $tab): BrowserDeliveryTarget
    {
        $target = $this->browser->clientTarget($tab->acceptKey);
        self::assertNotNull($target);
        return $target;
    }

    private function slotTimer(): ?EventLoopTimer
    {
        return new ReflectionProperty(ProbePageGate::class, 'timer')->getValue($this->gate);
    }
}

/** Registers already identified fixture tabs through the server's ordinary index. */
final class PageProbeTestWebSocketServer extends WebSocketServer
{
    public function connect(Socket $socket, string $key, string $hash): WebSocketClient
    {
        $client = $this->onCreateClient($socket);
        $client->acceptKey = $key;
        new ReflectionProperty(WebSocketClient::class, 'sessionTokenHashValue')->setValue($client, $hash);
        $this->addClient($client);
        return $client;
    }

    protected function onStart(): void
    {
    }

    protected function onCreateClient($socket): WebSocketClient
    {
        return new class ($socket) extends WebSocketClient {
            protected function onHandshake(
                array $headers,
                string $acceptKey,
                array $cookies,
                ?string $clientIp,
                RequestQueryParams $queryParams,
            ): void {
            }
        };
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Generator;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosDaemonAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\Exception\MissingPageRouteParamException;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\DaemonSection\ClusterDaemonPictureMirror;
use Hilos\DaemonSection\DaemonPictureLease;
use Hilos\Hilos;
use Hilos\Pages\Daemon\AbstractHilosDaemonNodeOverviewPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonNodePage;
use Hilos\Pages\Daemon\AbstractHilosDaemonPage;
use Hilos\Pages\Daemon\AbstractHilosDaemonWorkersPage;
use Hilos\Runtime\RtRowReader;
use Hilos\Runtime\RtRowWriter;
use Hilos\Runtime\Snapshot\RtWork;
use Hilos\Runtime\State\Collection\HilosConnections;
use Hilos\Runtime\State\Item\HilosConnection;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketCloseSignalDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only answered Daemon pages count viewers; closes and roster loss release them. */
final class DaemonPageViewerTest extends TestCase
{
    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;
    private ?RtContext $previousRt = null;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousRt = Hilos::$rt;
        Hilos::$sr = new SignalRouter();
        Hilos::$browser = null;
        Hilos::$rt = null;
        ClusterDaemonPictureMirror::forgetPicture();
    }

    protected function tearDown(): void
    {
        foreach (ClusterDaemonPictureMirror::viewerKeys() as $key) {
            ClusterDaemonPictureMirror::removeViewer($key);
        }
        Hilos::$sr = $this->previousRouter;
        Hilos::$browser = $this->previousBrowser;
        Hilos::$rt = $this->previousRt;
        parent::tearDown();
    }

    public function testAnAnsweredOverviewAddsOneViewerAndUnsubscribeRemovesIt(): void
    {
        $page = new DaemonViewerOverviewPage(new DaemonViewerPageAgent());
        $page->onSubscribe('ak-1', new PageRouteParams([]));
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, Hilos::$sr?->getNextQueuedSignal()?->signalName->getName());
        self::assertSame(['ak-1'], ClusterDaemonPictureMirror::viewerKeys());
        $page->onSubscribe('ak-1', new PageRouteParams([]));
        self::assertSame(1, ClusterDaemonPictureMirror::viewerCount());
        $page->onUnsubscribe('ak-1');
        self::assertSame(0, ClusterDaemonPictureMirror::viewerCount());
    }

    /** @param class-string<AbstractHilosDaemonNodePage> $pageClass Refused node leaf */
    #[DataProvider('nodePages')]
    public function testARefusedNodeAddressDoesNotCountAsAViewer(string $pageClass): void
    {
        $page = new $pageClass(new DaemonViewerPageAgent());
        try {
            $page->onSubscribe('ak-refused', new PageRouteParams([]));
            self::fail('The missing node address must be refused');
        } catch (MissingPageRouteParamException) {
            self::assertSame(0, ClusterDaemonPictureMirror::viewerCount());
            self::assertNull(Hilos::$sr?->getNextQueuedSignal());
        }
    }

    public function testRemoteViewerStaysUntilExplicitCloseAndLocalRosterLossRemovesIt(): void
    {
        Hilos::$rt = new DaemonViewerRtContext();
        Hilos::$rt->configure();
        $agent = new DaemonViewerProbeAgent();
        $lease = new DaemonPictureLease(HilosSignalConstants::DAEMON_PICTURE_WATCH, 'Waiting for the first full picture');
        $tick = static function (float $now) use ($lease, $agent): void {
            $lease->watchIfDue(
                $now,
                ClusterDaemonPictureMirror::viewerKeys(),
                ClusterDaemonPictureMirror::removeViewer(...),
                false,
                $agent->sendToAgent(...),
                self::fail(...),
            );
        };

        ClusterDaemonPictureMirror::addViewer('remote');
        $tick(1.0);
        self::assertSame(['remote'], ClusterDaemonPictureMirror::viewerKeys());
        $agent->onSignalConnectionClose(new WebSocketCloseSignalDTO('remote'), 'websocket', 'connection_close');
        self::assertSame([], ClusterDaemonPictureMirror::viewerKeys());
        $tick(1.1);
        self::assertSame(1, Hilos::$sr?->getNextQueuedSignal()?->data?->data?->viewers);
        self::assertSame(0, Hilos::$sr?->getNextQueuedSignal()?->data?->data?->viewers);

        Hilos::$rt->connectionsSource()?->add(DaemonViewerConnection::create('local', null));
        ClusterDaemonPictureMirror::addViewer('local');
        $tick(1.2);
        self::assertSame(1, Hilos::$sr?->getNextQueuedSignal()?->data?->data?->viewers);
        Hilos::$rt->connectionsSource()?->remove('local');
        $tick(1.3);
        self::assertSame([], ClusterDaemonPictureMirror::viewerKeys());
        self::assertSame(0, Hilos::$sr?->getNextQueuedSignal()?->data?->data?->viewers);
    }

    /** @return array<string, array{class-string<AbstractHilosDaemonNodePage>}> Node leaves sharing the viewer hooks */
    public static function nodePages(): array
    {
        return [
            'workers' => [DaemonViewerWorkersPage::class],
            'node overview' => [DaemonViewerNodeOverviewPage::class],
        ];
    }
}

final class DaemonViewerOverviewPage extends AbstractHilosDaemonPage
{
}

final class DaemonViewerWorkersPage extends AbstractHilosDaemonWorkersPage
{
}

final class DaemonViewerNodeOverviewPage extends AbstractHilosDaemonNodeOverviewPage
{
}

final class DaemonViewerPageAgent implements PageAgentInterface
{
    public function getId(): string
    {
        return 'daemon-viewer-test';
    }

    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, $this->getId());
    }
}

final class DaemonViewerProbeAgent extends AbstractHilosDaemonAgent
{
}

final class DaemonViewerConnection extends HilosConnection
{
    /**
     * @return Generator<int, RtWork, int, void> No project fields
     */
    protected function initOwn(): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $row */
    protected function hydrateOwn(RtRowReader $row): Generator
    {
        yield new RtWork();
    }

    /** @return array<string, mixed> */
    protected function exportOwn(RtRowWriter $out): Generator
    {
        yield new RtWork();
    }

    /** @param RtRowReader $diff */
    protected function applyOwnDiff(RtRowReader $diff): Generator
    {
        yield new RtWork();
    }
}

/** @extends HilosConnections<DaemonViewerConnection> */
final class DaemonViewerConnections extends HilosConnections
{
    public const string STATE_CLASS = DaemonViewerConnection::class;
}

final class DaemonViewerRtContext extends RtContext
{
    public const string connections = 'daemonViewerConnections';

    public function configure(): void
    {
        $this->_stateCollections[self::connections] = DaemonViewerConnections::init();
    }
}

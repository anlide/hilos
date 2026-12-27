<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\ConnectionIdentity;
use Hilos\Core\Daemon\PageHandoffIdentity;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\Config\PageAgentIndexRoute;
use Hilos\Core\Page\Config\PageAgentIndexSource;
use Hilos\Core\Page\DTO\PageMovedSignalData;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\Exception\PageForbiddenException;
use Hilos\Core\Page\Exception\PageInternalErrorException;
use Hilos\Core\Page\Exception\PageMovedException;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\Exception\PageResourceNotFoundException;
use Hilos\Core\Page\Exception\PageUnauthorizedException;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalData;
use Hilos\Core\Router\SignalName;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalType;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Socket\WebSocket\DTO\DeliveryCompleteSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUnsubscribeSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageUpdateSubscriptionSignalDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/ConnectionRosterReconcilerTest.php';
require_once __DIR__ . '/PageSignalRouterPendingFrameTest.php';

/** Completion follows the real final subscribe/update handler, including parked and refused frames. */
final class PageSignalRouterDeliveryTest extends TestCase
{
    private ?SignalRouter $previousRouter;
    private DeliveryPageFactory $factory;
    private PageSignalRouter $router;
    private DeliveryPageBrowser $browser;

    protected function setUp(): void
    {
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
        $this->browser = new DeliveryPageBrowser();
        Hilos::$browser = $this->browser;
        $this->factory = new DeliveryPageFactory(new PendingFrameTestAgent());
        $this->router = new PageSignalRouter($this->factory, new ActionRouteConfig());
        Hilos::$sr->subscribeToPage('delivery', new WebSocketPageSubscribeSignalDTO('socket', 'delivery'));
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
        Hilos::resetBrowser();
    }

    /** @return iterable<string, array{bool}> The two subscription doors */
    public static function doors(): iterable
    {
        yield 'subscribe' => [false];
        yield 'update' => [true];
    }

    #[DataProvider('doors')]
    public function testCompletionFollowsPreliminaryResponseFacetsAndAfterHook(bool $update): void
    {
        $this->dispatch($update);
        $signals = $this->drain();
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response', 'hilos_delivery_complete'],
            array_map(static fn(SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        $this->assertCompletion($signals[4], 'token');
        self::assertSame([], Hilos::$sr->takeReportedTableWindows('socket'));
    }

    #[DataProvider('doors')]
    public function testIdentityWaitDoesNotCompleteBeforeTheHandlerResumes(bool $update): void
    {
        $this->browser->identity = ConnectionIdentity::pending();
        $this->dispatch($update);
        self::assertSame([], $this->drain());
        $this->router->releasePendingFrames();
        self::assertSame([], $this->drain());
        $this->browser->identity = ConnectionIdentity::resolved(null);
        $this->router->releasePendingFrames();
        $signals = $this->drain();
        self::assertCount(5, $signals);
        $this->assertCompletion($signals[4], 'token');
        $this->router->releasePendingFrames();
        self::assertSame([], $this->drain());
    }

    /** @return iterable<string, array{bool, Throwable, int}> Refusals and failures on both doors */
    public static function failures(): iterable
    {
        foreach ([false, true] as $update) {
            foreach ([new PageUnauthorizedException(), new PageForbiddenException(), new PageResourceNotFoundException(),
                new PageInternalErrorException(), new RuntimeException('private engine failure')] as $index => $failure) {
                yield ($update ? 'update' : 'subscribe') . '-' . $index => [$update, $failure, [401, 403, 404, 500, 500][$index]];
            }
        }
    }

    #[DataProvider('failures')]
    public function testRefusalOrExceptionCompletesAfterTheError(bool $update, Throwable $failure, int $status): void
    {
        $this->factory->page()->failure = $failure;
        $this->dispatch($update);
        $signals = $this->drain();
        self::assertCount(2, $signals);
        self::assertSame('subscription_page_error', $signals[0]->signalName->getName());
        self::assertSame($status, $signals[0]->data->data->httpCode);
        $this->assertCompletion($signals[1], 'token');
    }

    #[DataProvider('doors')]
    public function testGuardRefusalCompletesWithoutCallingThePage(bool $update): void
    {
        $this->browser->refuse = true;
        $this->dispatch($update);
        $signals = $this->drain();
        self::assertCount(2, $signals);
        self::assertSame(403, $signals[0]->data->data->httpCode);
        self::assertSame(0, $this->factory->page()->calls);
        $this->assertCompletion($signals[1], 'token');
    }

    #[DataProvider('doors')]
    public function testAnExceptionAfterResponseStillCompletesAfterAllQueuedOutput(bool $update): void
    {
        $this->factory->page()->failAfter = true;
        $this->dispatch($update);
        $signals = $this->drain();
        self::assertSame(['own_state', 'page_response', 'table_facet_counts', 'after_response',
            'subscription_page_error', 'hilos_delivery_complete'],
            array_map(static fn(SignalDTO $signal): string => $signal->signalName->getName(), $signals));
        $this->assertCompletion($signals[5], 'token');
    }

    #[DataProvider('doors')]
    public function testResolveFailureCompletesAnExecutedFrame(bool $update): void
    {
        $this->dispatch($update, 'missing');
        $signals = $this->drain();
        self::assertCount($update ? 1 : 2, $signals);
        $this->assertCompletion($signals[array_key_last($signals)], 'token', 'missing');
    }

    public function testUnnamedSubscribeCompletesUsingTheSignalAddressWithoutCallingThePage(): void
    {
        $this->router->dispatchPageSubscribe(
            new WebSocketPageSubscribeSignalDTO('socket', '', deliveryId: 'token'), SignalSource::WEBSOCKET, 'delivery',
        );
        $signals = $this->drain();
        self::assertCount(1, $signals);
        self::assertSame(0, $this->factory->page()->calls);
        $this->assertCompletion($signals[0], 'token');
    }

    public function testUnnamedUpdateCompletesUsingItsDtoAddressWithoutCallingThePage(): void
    {
        $this->router->dispatchPageUpdateSubscription(
            new WebSocketPageUpdateSubscriptionSignalDTO('socket', 'delivery', deliveryId: 'token'), SignalSource::WEBSOCKET, '',
        );
        $signals = $this->drain();
        self::assertCount(1, $signals);
        self::assertSame(0, $this->factory->page()->calls);
        $this->assertCompletion($signals[0], 'token');
    }

    public function testAnUpdateAfterLeavingThePageCompletesWithoutJudgingIt(): void
    {
        Hilos::$sr->unsubscribeFromPage('delivery', new WebSocketPageUnsubscribeSignalDTO('socket'));
        $this->dispatch(true);
        $signals = $this->drain();
        self::assertCount(1, $signals);
        self::assertSame(0, $this->factory->page()->calls);
        $this->assertCompletion($signals[0], 'token');
    }

    #[DataProvider('doors')]
    public function testUntrackedRequestsNeverCreateCompletion(bool $update): void
    {
        $this->dispatch($update, token: null);
        self::assertCount(4, $this->drain());
    }

    public function testSyntheticResendDoesNotReuseTheLastBrowserToken(): void
    {
        $this->dispatch(false);
        $this->drain();
        $this->router->resendPage('delivery', 'socket', []);
        self::assertCount(4, $this->drain());
    }

    public function testUpdateRefusalCarriesTheOpeningTokenAndAdmittedIdentity(): void
    {
        $previousRt = Hilos::$rt;
        $runtime = new RosterRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        try {
            $runtime->connectionsSource()->add(RosterConnection::create('socket', 42));
            $this->browser->identity = ConnectionIdentity::resolved(42);
            Hilos::$sr->subscribeToPage(
                DeliveryPage::PAGE,
                new WebSocketPageSubscribeSignalDTO('socket', DeliveryPage::PAGE, deliveryId: 'opening:1'),
            );
            $subscription = Hilos::$sr->pageSubscription('socket');
            self::assertNotNull($subscription);
            $admittedIdentity = PageHandoffIdentity::current('socket');
            self::assertNotNull($admittedIdentity);
            $subscription->admittedIdentity = $admittedIdentity;

            $this->factory->page()->failure = new PageForbiddenException();
            $this->dispatch(true, token: 'update:2');

            $signals = $this->drain();
            self::assertCount(2, $signals);
            self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $signals[0]->signalName->getName());
            self::assertSame('opening:1', $signals[0]->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
            self::assertSame(DeliveryPage::PAGE, $signals[0]->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null);
            self::assertEquals($admittedIdentity, PageHandoffIdentity::fromMeta($signals[0]->meta));
            $this->assertCompletion($signals[1], 'update:2');
        } finally {
            Hilos::$rt = $previousRt;
        }
    }

    /** @return iterable<string, array{bool}> Ordinary socketDeliveryId and identity-routed deliveryId openings */
    public static function inPlaceUpdateOpenings(): iterable
    {
        yield 'ordinary opening' => [false];
        yield 'identity-routed opening' => [true];
    }

    #[DataProvider('inPlaceUpdateOpenings')]
    public function testUpdateRefusalAfterInPlaceParamUpdateKeepsOpeningAuthorityAndDeliveryFailure(bool $identityRouted): void
    {
        $this->withIdentifiedOpening($identityRouted, function (PageHandoffIdentity $admittedIdentity) use ($identityRouted): void {
            $original = Hilos::$sr->pageSubscription('socket');
            self::assertNotNull($original);
            self::assertSame($identityRouted ? 'opening:1' : null, $original->deliveryId);
            self::assertSame('opening:1', $original->socketDeliveryId);

            $page = $this->factory->page();
            $page->failure = new PageResourceNotFoundException('missing');
            $page->onUpdate = static function (string $acceptKey, PageRouteParams $params) use ($page): void {
                try {
                    $page->onSubscribe($acceptKey, $params);
                } catch (PageResourceNotFoundException $refusal) {
                    Hilos::$sr->updatePageSubscription(
                        DeliveryPage::PAGE,
                        new WebSocketPageUpdateSubscriptionSignalDTO($acceptKey, DeliveryPage::PAGE, $params->toArray()),
                    );
                    throw $refusal;
                }
            };

            $this->router->dispatchPageUpdateSubscription(
                new WebSocketPageUpdateSubscriptionSignalDTO('socket', DeliveryPage::PAGE, ['id' => 'missing'], deliveryId: 'update:2'),
                SignalSource::WEBSOCKET,
                DeliveryPage::PAGE,
            );

            $updated = Hilos::$sr->pageSubscription('socket');
            self::assertNotNull($updated);
            self::assertNotSame($original, $updated);
            self::assertSame(['id' => 'missing'], $updated->params);
            self::assertTrue(Hilos::$sr->hasPageDeliveryFailure('socket'));

            $signals = $this->drain();
            self::assertCount(2, $signals);
            self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $signals[0]->signalName->getName());
            self::assertSame(404, $signals[0]->data->data->httpCode);
            self::assertSame('opening:1', $signals[0]->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
            self::assertSame(DeliveryPage::PAGE, $signals[0]->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null);
            self::assertEquals($admittedIdentity, PageHandoffIdentity::fromMeta($signals[0]->meta));
            $this->assertCompletion($signals[1], 'update:2');
        });
    }

    public function testUpdateMoveAfterInPlaceParamUpdateKeepsOpeningAuthority(): void
    {
        $this->withIdentifiedOpening(true, function (PageHandoffIdentity $admittedIdentity): void {
            $this->factory->page()->onUpdate = static function (string $acceptKey, PageRouteParams $params): void {
                Hilos::$sr->updatePageSubscription(
                    DeliveryPage::PAGE,
                    new WebSocketPageUpdateSubscriptionSignalDTO($acceptKey, DeliveryPage::PAGE, $params->toArray()),
                );
                throw new PageMovedException('other', ['id' => '2']);
            };

            $this->router->dispatchPageUpdateSubscription(
                new WebSocketPageUpdateSubscriptionSignalDTO('socket', DeliveryPage::PAGE, ['id' => '1'], deliveryId: 'update:2'),
                SignalSource::WEBSOCKET,
                DeliveryPage::PAGE,
            );

            self::assertFalse(Hilos::$sr->hasPageDeliveryFailure('socket'));
            $signals = $this->drain();
            self::assertCount(2, $signals);
            self::assertSame(SignalConstants::PAGE_MOVED, $signals[0]->signalName->getName());
            self::assertInstanceOf(PageMovedSignalData::class, $signals[0]->data->data);
            self::assertSame('other', $signals[0]->data->data->targetPage);
            self::assertSame(['id' => '2'], $signals[0]->data->data->targetParams);
            self::assertSame('opening:1', $signals[0]->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
            self::assertSame(DeliveryPage::PAGE, $signals[0]->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null);
            self::assertEquals($admittedIdentity, PageHandoffIdentity::fromMeta($signals[0]->meta));
            $this->assertCompletion($signals[1], 'update:2');
        });
    }

    public function testUpdateRefusalAfterOrdinaryServingBindKeepsOpeningAuthorityAndIdentity(): void
    {
        $this->withIdentifiedOpening(false, function (PageHandoffIdentity $admittedIdentity): void {
            $this->factory->page()->onUpdate = static function (string $acceptKey): void {
                Hilos::$sr->bindPageAgent($acceptKey, DeliveryPage::PAGE, 'delivery_agent', null);
                throw new PageForbiddenException();
            };

            $this->dispatch(true, token: 'update:2');

            self::assertTrue(Hilos::$sr->hasPageDeliveryFailure('socket'));
            $signals = $this->drain();
            self::assertCount(2, $signals);
            self::assertSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $signals[0]->signalName->getName());
            self::assertSame(403, $signals[0]->data->data->httpCode);
            self::assertSame('opening:1', $signals[0]->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID] ?? null);
            self::assertSame(DeliveryPage::PAGE, $signals[0]->meta[WebSocketPageSubscribeSignalDTO::PAGE] ?? null);
            self::assertEquals($admittedIdentity, PageHandoffIdentity::fromMeta($signals[0]->meta));
            $this->assertCompletion($signals[1], 'update:2');
        });
    }

    /** @return iterable<string, array{string}> Ways the original opening can end or be superseded mid-update */
    public static function supersededOpeningMutations(): iterable
    {
        yield 'reopened same page' => ['reopened'];
        yield 'reopened same page without token' => ['reopened_tokenless'];
        yield 'unsubscribed' => ['unsubscribed'];
        yield 'navigated to another page' => ['other_page'];
        yield 'rebound to another serving agent' => ['rebound_other_agent'];
        yield 'admitted identity diverged' => ['diverged_identity'];
    }

    #[DataProvider('supersededOpeningMutations')]
    public function testUpdateRefusalDoesNotAdoptSupersededOrEndedOpening(string $mutation): void
    {
        $this->withIdentifiedOpening(false, function (PageHandoffIdentity $admittedIdentity, RosterRtContext $runtime) use ($mutation): void {
            if ($mutation === 'rebound_other_agent') {
                Hilos::$sr->bindPageAgent('socket', DeliveryPage::PAGE, 'agent_a', null);
                $bound = Hilos::$sr->pageSubscription('socket');
                self::assertNotNull($bound);
                $bound->admittedIdentity = $admittedIdentity;
            }

            $browser = $this->browser;
            $this->factory->page()->onUpdate = static function (string $acceptKey, PageRouteParams $params) use (
                $mutation, $admittedIdentity, $runtime, $browser,
            ): void {
                switch ($mutation) {
                    case 'reopened':
                        Hilos::$sr->subscribeToPage(
                            DeliveryPage::PAGE,
                            new WebSocketPageSubscribeSignalDTO($acceptKey, DeliveryPage::PAGE, deliveryId: 'opening:2'),
                        );
                        break;
                    case 'reopened_tokenless':
                        Hilos::$sr->subscribeToPage(
                            DeliveryPage::PAGE,
                            new WebSocketPageSubscribeSignalDTO($acceptKey, DeliveryPage::PAGE),
                        );
                        break;
                    case 'unsubscribed':
                        Hilos::$sr->unsubscribeFromPage(DeliveryPage::PAGE, new WebSocketPageUnsubscribeSignalDTO($acceptKey));
                        break;
                    case 'other_page':
                        Hilos::$sr->subscribeToPage(
                            'other',
                            new WebSocketPageSubscribeSignalDTO($acceptKey, 'other', deliveryId: 'opening:2'),
                        );
                        break;
                    case 'rebound_other_agent':
                        Hilos::$sr->bindPageAgent($acceptKey, DeliveryPage::PAGE, 'agent_b', null);
                        break;
                    case 'diverged_identity':
                        Hilos::$sr->updatePageSubscription(
                            DeliveryPage::PAGE,
                            new WebSocketPageUpdateSubscriptionSignalDTO($acceptKey, DeliveryPage::PAGE, $params->toArray()),
                        );
                        $runtime->connectionsSource()->add(RosterConnection::create($acceptKey, 99));
                        $browser->identity = ConnectionIdentity::resolved(99);
                        $updated = Hilos::$sr->pageSubscription($acceptKey);
                        self::assertNotNull($updated);
                        $updated->admittedIdentity = new PageHandoffIdentity($admittedIdentity->collectionKey, 99, null);
                        break;
                }
                throw new PageResourceNotFoundException('stale');
            };

            $this->dispatch(true, token: 'update:2');

            self::assertFalse(Hilos::$sr->hasPageDeliveryFailure('socket'));
            $signals = $this->drain();
            self::assertCount(1, $signals);
            $this->assertCompletion($signals[0], 'update:2');
            if ($mutation === 'reopened') {
                self::assertSame('opening:2', Hilos::$sr->pageSubscription('socket')?->openingToken());
            }
        });
    }

    /**
     * Runs one test body against an active identified opening on either an ordinary or identity-routed router.
     *
     * @param bool $identityRouted Whether the page uses a connection-identity route so deliveryId is stamped
     * @param Closure(PageHandoffIdentity, RosterRtContext): void $body Test assertions to execute
     */
    private function withIdentifiedOpening(bool $identityRouted, Closure $body): void
    {
        $previousRt = Hilos::$rt;
        $previousSr = Hilos::$sr;
        $runtime = new RosterRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        if ($identityRouted) {
            Hilos::$sr = new class () extends SignalRouter {
                public function pageAgentIndexRoute(string $page): ?PageAgentIndexRoute
                {
                    return $page === DeliveryPage::PAGE
                        ? new PageAgentIndexRoute(PageAgentIndexSource::SESSION_USER, null, 'fallback')
                        : null;
                }
            };
        }
        try {
            $runtime->connectionsSource()->add(RosterConnection::create('socket', 42));
            $this->browser->identity = ConnectionIdentity::resolved(42);
            Hilos::$sr->subscribeToPage(
                DeliveryPage::PAGE,
                new WebSocketPageSubscribeSignalDTO('socket', DeliveryPage::PAGE, deliveryId: 'opening:1'),
            );
            $subscription = Hilos::$sr->pageSubscription('socket');
            self::assertNotNull($subscription);
            $admittedIdentity = PageHandoffIdentity::current('socket');
            self::assertNotNull($admittedIdentity);
            $subscription->admittedIdentity = $admittedIdentity;

            $body($admittedIdentity, $runtime);
        } finally {
            Hilos::$rt = $previousRt;
            Hilos::$sr = $previousSr;
        }
    }

    private function dispatch(bool $update, string $page = 'delivery', ?string $token = 'token'): void
    {
        if ($update) {
            $this->router->dispatchPageUpdateSubscription(
                new WebSocketPageUpdateSubscriptionSignalDTO('socket', $page, deliveryId: $token), SignalSource::WEBSOCKET, $page,
            );
        } else {
            $this->router->dispatchPageSubscribe(
                new WebSocketPageSubscribeSignalDTO('socket', $page, deliveryId: $token), SignalSource::WEBSOCKET, $page,
            );
        }
    }

    /** @return list<SignalDTO> Real queued response frames */
    private function drain(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }
        return $signals;
    }

    private function assertCompletion(SignalDTO $signal, string $token, string $page = 'delivery'): void
    {
        self::assertSame(SignalTypeConstants::WS_USER, $signal->signalType->getType());
        self::assertSame(SignalConstants::DELIVERY_COMPLETE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame('socket', $signal->data->targetAcceptKey);
        self::assertInstanceOf(DeliveryCompleteSignalData::class, $signal->data->data);
        self::assertSame($page, $signal->data->data->page);
        self::assertSame($token, $signal->data->data->deliveryId);
    }
}

/** A real final AbstractPage subscription with preliminary and after-response output. */
final class DeliveryPage extends AbstractPage
{
    public const string PAGE = 'delivery';
    public const PageAccessLevel ACCESS_LEVEL = PageAccessLevel::PUBLIC;
    public ?Throwable $failure = null;
    public bool $failAfter = false;
    public int $calls = 0;

    /** @var ?Closure(string, PageRouteParams): void Optional custom update handler */
    public ?Closure $onUpdate = null;

    public function onUpdateSubscription(string $acceptKey, PageRouteParams $params): void
    {
        if ($this->onUpdate !== null) {
            ($this->onUpdate)($acceptKey, $params);
            return;
        }
        $this->onSubscribe($acceptKey, $params);
    }

    protected function onSubscribeBeforeResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->calls++;
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->sendToUser('own_state', $acceptKey, new SignalData());
    }

    protected function onSubscribeAfterResponse(string $acceptKey, PageRouteParams $params): void
    {
        $this->sendToUser('after_response', $acceptKey, new SignalData());
        if ($this->failAfter) {
            throw new RuntimeException('after-response failure');
        }
    }
}

/** @extends AbstractPageFactory<PendingFrameTestAgent> */
final class DeliveryPageFactory extends AbstractPageFactory
{
    public function page(): DeliveryPage
    {
        return $this->getPage(DeliveryPage::PAGE);
    }

    public function hasPage(string $pageName): bool
    {
        return $pageName === DeliveryPage::PAGE;
    }

    protected function createPage(string $pageName): AbstractPage
    {
        if (!$this->hasPage($pageName)) {
            throw new PageNotFoundException($pageName);
        }
        return new DeliveryPage($this->agent);
    }
}

/** Identity and facets are controlled; the subscription response itself is produced by AbstractPage. */
final class DeliveryPageBrowser extends BrowserContext
{
    public ConnectionIdentity $identity;
    public bool $refuse = false;

    public function __construct()
    {
        parent::__construct();
        $this->identity = ConnectionIdentity::resolved(null);
    }

    public function assertSubscriptionAccess(string $page, string $acceptKey, PageRouteParams $params): void
    {
        if ($this->refuse) {
            throw new PageForbiddenException();
        }
    }

    public function sendSnapshotFacetCounts(string $page, string $acceptKey, PagePayload $snapshot): void
    {
        Hilos::$sr->queueSignal(
            new SignalSource(SignalSource::AGENT), new SignalType(SignalTypeConstants::WS_USER),
            new SignalName('table_facet_counts'), new WebSocketSignalData(new SignalData(), targetAcceptKey: $acceptKey),
        );
    }

    protected function resolveConnectionIdentity(string $acceptKey): ConnectionIdentity
    {
        return $this->identity;
    }
}

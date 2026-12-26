<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Auth\Throttle\AuthThrottleSettings;
use Hilos\Auth\Throttle\DTO\ThrottleCheckSignalData;
use Hilos\Auth\Throttle\DTO\ThrottleVerdictSignalData;
use Hilos\Auth\Throttle\ThrottleIdentity;
use Hilos\Auth\Throttle\ThrottleScope;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Core\Analytics\AnalyticsCollector;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\DTO\AnalyticsJournalAppendSignalData;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Feature\Definition\AuthThrottleFeature;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\AbstractPageFactory;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\Exception\ActionRateLimitedException;
use Hilos\Core\Page\Exception\PageNotFoundException;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\ActionReplyDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalSourceInterface;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogConstants;
use Hilos\Database\Settings\Validation\NonNegativeIntegerRule;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos as HilosFacade;
use Hilos\Runtime\State\Item\AuthAttempt as StateAuthAttempt;
use Hilos\Runtime\View\Collection\AuthAttempts;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Status\DTO\StatusSubscribeActionDTO;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Unit tests for the deferred-action pool the throttle guard parks into (HIL-420).
 *
 * What is pinned here is that waiting costs the connection its turn and nothing else: a
 * throttled action does not reach its handler before a verdict, reaches it unchanged once
 * every key allowed it, and is refused with a retry-after the moment any key does not. The
 * two ways a wait can end badly are pinned too, because both are silent failures otherwise
 * - a verdict that never arrives must run the action rather than strand it, and a block
 * already visible in this worker's replica must refuse without a signal at all. Past the
 * grace a silent agent is given, though, the missing verdict refuses instead (HIL-1280).
 */
final class PageSignalRouterThrottlePoolTest extends TestCase
{
    private const string ACCEPT_KEY = 'ak-throttle-1';

    private const string CLIENT_IP = '203.0.113.7';

    private const string SESSION_IDENTITY = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';

    private const string AGENT_ID = 'unit-throttle-host';

    private const int RETRY_AFTER = 120;

    private const string ATTEMPT_KEY = '2e91b450bc2f4d43a45253805d49692e';

    private ?AnalyticsCollector $previousCollector = null;

    private ?SignalRouter $previousSignalRouter = null;

    private ?EnvAccessor $previousEnv = null;

    private ?RtContext $previousRt = null;

    private ?SettingsAccessor $previousSetting = null;

    protected function setUp(): void
    {
        $this->previousCollector = HilosFacade::$ac;
        $this->previousSignalRouter = HilosFacade::$sr;
        $this->previousEnv = HilosFacade::$env;
        $this->previousRt = HilosFacade::$rt;
        $this->previousSetting = HilosFacade::$setting;
        HilosFacade::$sr = new SignalRouter();
        HilosFacade::$env = new EnvAccessor(EnvCatalogStub::class);
        // No settings at all: the grace a silent agent is given is the catalog default.
        HilosFacade::$setting = null;
    }

    protected function tearDown(): void
    {
        RtTruthSourceRegistry::unregister(StateAuthAttempt::RT_COLLECTION, self::AGENT_ID);
        ExecutionContext::clear();
        putenv(EnvConstants::HILOS_AUTH_THROTTLE_VERDICT_TIMEOUT_MS->name);
        putenv(EnvConstants::HILOS_AUTH_THROTTLE_ENABLED->name);
        HilosFacade::$rt = $this->previousRt;
        HilosFacade::$setting = $this->previousSetting;
        HilosFacade::$env = $this->previousEnv;
        HilosFacade::$sr = $this->previousSignalRouter;
        HilosFacade::$ac = $this->previousCollector;
        HilosFacade::resetBrowser();

        parent::tearDown();
    }

    public function testAThrottledActionAsksAboutEveryKeyAndRunsForNone(): void
    {
        $page = $this->dispatchThrottledAction();

        $this->assertFalse($page->handled);
        $this->assertNull($page->actionException);

        $checks = $this->queuedChecks();
        $this->assertCount(2, $checks);
        $this->assertSame(
            [ThrottleScope::IP, ThrottleScope::SESSION],
            array_map(static fn(ThrottleCheckSignalData $check): string => $check->scope, $checks),
        );
        $this->assertSame([self::CLIENT_IP, self::SESSION_IDENTITY], array_map(
            static fn(ThrottleCheckSignalData $check): string => $check->identity,
            $checks,
        ));
        $this->assertSame($checks[0]->requestKey, $checks[1]->requestKey);
    }

    public function testOptedInPayloadAddsANormalizedEmailCheckAndWaitsForAllThreeVerdicts(): void
    {
        $page = $this->dispatchAction(HilosSignalConstants::STATUS_SUBSCRIBE, payload: ['email' => ' Reader@Example.TEST ']);
        $checks = $this->queuedChecks();

        $this->assertFalse($page->handled);
        $this->assertCount(3, $checks);
        $this->assertSame([ThrottleScope::IP, ThrottleScope::SESSION, ThrottleScope::EMAIL], array_column($checks, 'scope'));
        $this->assertSame(
            [self::CLIENT_IP, self::SESSION_IDENTITY, ThrottleIdentity::forEmail('reader@example.test')],
            array_column($checks, 'identity'),
        );
        foreach ($checks as $check) {
            $this->assertSame($checks[0]->requestKey, $check->requestKey);
            $this->assertSame(self::ACCEPT_KEY, $check->acceptKey);
            $this->assertSame(HilosSignalConstants::STATUS_SUBSCRIBE, $check->action);
        }

        foreach ($checks as $index => $check) {
            $this->deliverVerdict($page->router, new ThrottleVerdictSignalData($check->requestKey, true));
            $this->assertSame($index === 2, $page->handled);
        }
        $this->assertInstanceOf(StatusSubscribeActionDTO::class, $page->handledDto);
        $this->assertSame('reader@example.test', $page->handledDto->email);
        $this->assertNull($page->actionException);
    }

    /** @return iterable<string, array{int}> Position of the refusing scope */
    public static function refusalPositions(): iterable
    {
        yield 'IP' => [0];
        yield 'session' => [1];
        yield 'email' => [2];
    }

    #[DataProvider('refusalPositions')]
    public function testAnyOfThreeRefusalsPreventsDispatchEvenWhenOtherVerdictsAllow(int $refusing): void
    {
        $page = $this->dispatchAction(HilosSignalConstants::STATUS_SUBSCRIBE, payload: ['email' => 'reader@example.test']);
        $checks = $this->queuedChecks();
        $this->assertCount(3, $checks);

        foreach ($checks as $index => $check) {
            $this->deliverVerdict(
                $page->router,
                new ThrottleVerdictSignalData($check->requestKey, $index !== $refusing, self::RETRY_AFTER),
            );
        }
        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->actionException);
        $this->assertSame(self::RETRY_AFTER, $page->actionException->retryAfter);
    }

    public function testSeparateVerdictNamesIsolatePoolsEvenWithTheSameRequestKey(): void
    {
        $auth = $this->dispatchAction(HilosSignalConstants::STATUS_SUBSCRIBE, payload: ['email' => 'reader@example.test']);
        $authChecks = $this->queuedChecks();
        $status = $this->dispatchAction(
            HilosSignalConstants::STATUS_SUBSCRIBE,
            payload: ['email' => 'reader@example.test'],
            verdictSignal: HilosSignalConstants::STATUS_THROTTLE_VERDICT,
        );
        $statusChecks = $this->queuedChecks();
        $this->assertCount(3, $authChecks);
        $this->assertCount(3, $statusChecks);
        $this->assertSame($authChecks[0]->requestKey, $statusChecks[0]->requestKey);
        $allow = new AgentSignalData(new ThrottleVerdictSignalData($authChecks[0]->requestKey, true));
        $deny = new AgentSignalData(new ThrottleVerdictSignalData($authChecks[0]->requestKey, false, self::RETRY_AFTER));

        // Cross-delivery must neither spend an allow nor settle the other pool with a deny.
        $auth->router->dispatchAgentSignal($deny, SignalSource::AGENT, HilosSignalConstants::STATUS_THROTTLE_VERDICT);
        $status->router->dispatchAgentSignal($deny, SignalSource::AGENT, HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT);
        $this->assertNull($auth->actionException);
        $this->assertNull($status->actionException);
        foreach ($authChecks as $index => $check) {
            $auth->router->dispatchAgentSignal($allow, SignalSource::AGENT, HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT);
            $this->assertSame($index === 2, $auth->handled);
            $this->assertFalse($status->handled);
        }

        $status->router->dispatchAgentSignal($deny, SignalSource::AGENT, HilosSignalConstants::STATUS_THROTTLE_VERDICT);
        $this->assertInstanceOf(ActionRateLimitedException::class, $status->actionException);
        $this->assertSame(self::RETRY_AFTER, $status->actionException->retryAfter);
        foreach ($statusChecks as $check) {
            $status->router->dispatchAgentSignal($allow, SignalSource::AGENT, HilosSignalConstants::STATUS_THROTTLE_VERDICT);
        }
        $this->assertFalse($status->handled);
        $this->assertNull($auth->actionException);
    }

    /** @return iterable<string, array{bool}> Silence inside and beyond the outage grace */
    public static function statusGrace(): iterable
    {
        yield 'inside grace' => [false];
        yield 'beyond grace' => [true];
    }

    #[DataProvider('statusGrace')]
    public function testConfiguredStatusVerdictKeepsTheExistingGraceAndIgnoresLateVerdicts(bool $zeroGrace): void
    {
        putenv(EnvConstants::HILOS_AUTH_THROTTLE_VERDICT_TIMEOUT_MS->name . '=1');
        if ($zeroGrace) {
            HilosFacade::$setting = new SettingsAccessor(ThrottlePoolTestZeroGraceCatalog::class);
        }
        $page = $this->dispatchAction(
            ThrottlePoolTestPage::THROTTLED_ACTION,
            verdictSignal: HilosSignalConstants::STATUS_THROTTLE_VERDICT,
        );
        $key = $this->queuedChecks()[0]->requestKey;
        usleep(5000);
        $page->router->releaseExpiredDeferredActions();
        $this->assertSame(!$zeroGrace, $page->handled);
        if ($zeroGrace) {
            $this->assertInstanceOf(ActionRateLimitedException::class, $page->actionException);
            $this->assertSame(1, $page->actionException->retryAfter);
        } else {
            $this->assertNull($page->actionException);
        }
        $page->router->dispatchAgentSignal(
            new AgentSignalData(new ThrottleVerdictSignalData($key, $zeroGrace, self::RETRY_AFTER)),
            SignalSource::AGENT,
            HilosSignalConstants::STATUS_THROTTLE_VERDICT,
        );
        $this->assertSame(!$zeroGrace, $page->handled);
    }

    public function testRawEmailOnAnActionWithoutTheInterfaceDoesNotOptItIn(): void
    {
        $page = $this->dispatchAction(ThrottlePoolTestPage::THROTTLED_ACTION, payload: ['email' => 'reader@example.test']);

        $this->assertFalse($page->handled);
        $this->assertSame([ThrottleScope::IP, ThrottleScope::SESSION], array_column($this->queuedChecks(), 'scope'));
    }

    public function testAnEmailBlockInTheReplicaRefusesWithoutRequestingAnyVerdict(): void
    {
        $this->blockKey(ThrottleScope::EMAIL, ThrottleIdentity::forEmail('reader@example.test'), HilosSignalConstants::STATUS_SUBSCRIBE);
        $page = $this->dispatchAction(HilosSignalConstants::STATUS_SUBSCRIBE, payload: ['email' => 'READER@example.test']);

        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->actionException);
        $this->assertSame([], $this->queuedChecks());
    }

    public function testTheActionRunsOnlyOnceEveryKeyHasAllowedIt(): void
    {
        $page = $this->dispatchThrottledAction();
        $router = $page->router;
        $requestKey = $this->queuedChecks()[0]->requestKey;

        $this->deliverVerdict($router, new ThrottleVerdictSignalData($requestKey, true));
        $this->assertFalse($page->handled);

        $this->deliverVerdict($router, new ThrottleVerdictSignalData($requestKey, true));
        $this->assertTrue($page->handled);
        $this->assertNull($page->actionException);
    }

    public function testOneRefusalAnswersTheCallerAndSkipsTheHandler(): void
    {
        $page = $this->dispatchThrottledAction();
        $requestKey = $this->queuedChecks()[0]->requestKey;

        $this->deliverVerdict(
            $page->router,
            new ThrottleVerdictSignalData($requestKey, false, self::RETRY_AFTER),
        );

        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->actionException);
        $this->assertSame(ActionRateLimitedException::ERROR_CODE, $page->actionException->errorCode);
        $this->assertSame(self::RETRY_AFTER, $page->actionException->retryAfter);
    }

    public function testAllowedActionKeepsItsAttemptKeyAfterAllThrottleVerdicts(): void
    {
        HilosFacade::$ac = new AnalyticsCollector();
        HilosFacade::$browser = new IdentityTestBrowser(42, false);
        $page = $this->dispatchThrottledAction(userActionKey: self::ATTEMPT_KEY);
        $checks = $this->queuedChecks();
        $this->assertCount(2, $checks);

        $this->deliverVerdict($page->router, new ThrottleVerdictSignalData($checks[0]->requestKey, true));
        $this->assertFalse($page->handled);
        HilosFacade::$ac->flush();
        $this->assertNull(HilosFacade::$sr->getNextQueuedSignal());

        $this->deliverVerdict($page->router, new ThrottleVerdictSignalData($checks[1]->requestKey, true));
        $this->assertTrue($page->handled);
        $this->assertNull($page->actionException);
        HilosFacade::$ac->flush();

        $signal = HilosFacade::$sr->getNextQueuedSignal();
        $this->assertInstanceOf(AgentSignalData::class, $signal?->data);
        $this->assertInstanceOf(AnalyticsJournalAppendSignalData::class, $signal->data->data);
        $this->assertCount(1, $signal->data->data->lines);
        $record = json_decode($signal->data->data->lines[0], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(AnalyticsJournalRecord::TYPE_PERSON_EVENT, $record[AnalyticsJournalRecord::KEY_TYPE]);
        $this->assertSame(AnalyticsPersonEvent::ACTION, $record[AnalyticsJournalRecord::KEY_EVENT_KIND]);
        $this->assertSame(self::ATTEMPT_KEY, $record['actionKey'] ?? null);
        $this->assertNull(HilosFacade::$sr->getNextQueuedSignal());
    }

    public function testThrottleRefusalDoesNotRecordAPersonalAction(): void
    {
        HilosFacade::$ac = new AnalyticsCollector();
        HilosFacade::$browser = new IdentityTestBrowser(42, false);
        $page = $this->dispatchThrottledAction(requestId: 'req-analytics', userActionKey: self::ATTEMPT_KEY);
        $checks = $this->queuedChecks();
        $this->assertCount(2, $checks);

        $this->deliverVerdict($page->router, new ThrottleVerdictSignalData($checks[0]->requestKey, false, self::RETRY_AFTER));
        $this->deliverVerdict($page->router, new ThrottleVerdictSignalData($checks[1]->requestKey, true));

        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->trackedFailure);
        $this->assertSame(ActionRateLimitedException::ERROR_CODE, $page->trackedFailure->errorCode);
        $this->assertSame(self::RETRY_AFTER, $page->trackedFailure->retryAfter);
        HilosFacade::$ac->flush();
        $this->assertNull(HilosFacade::$sr->getNextQueuedSignal());
    }

    public function testATrackedCallerIsToldHowLongToWait(): void
    {
        $page = $this->dispatchThrottledAction(requestId: 'req-1');
        $requestKey = $this->queuedChecks()[0]->requestKey;

        $this->deliverVerdict(
            $page->router,
            new ThrottleVerdictSignalData($requestKey, false, self::RETRY_AFTER),
        );

        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->trackedFailure);
        $this->assertSame(ActionRateLimitedException::ERROR_CODE, $page->trackedFailure->errorCode);
        $this->assertSame(self::RETRY_AFTER, $page->trackedFailure->retryAfter);
        // The fixture page keeps the PUBLIC access level of AbstractPage, so the dispatcher
        // withholds the admin-only detail - the gate that decides it lives right here, at
        // the call, and nothing else in the suite reaches it (HIL-779).
        $this->assertFalse($page->trackedDetailAllowed);
    }

    public function testAVerdictThatNeverArrivesRunsTheActionRatherThanStrandingIt(): void
    {
        putenv(EnvConstants::HILOS_AUTH_THROTTLE_VERDICT_TIMEOUT_MS->name . '=1');
        $page = $this->dispatchThrottledAction();
        $this->assertFalse($page->handled);

        usleep(5000);
        $page->router->releaseExpiredDeferredActions();

        $this->assertTrue($page->handled);
        $this->assertNull($page->actionException);
    }

    public function testASilenceLongerThanTheGraceRefusesTheAction(): void
    {
        putenv(EnvConstants::HILOS_AUTH_THROTTLE_VERDICT_TIMEOUT_MS->name . '=1');
        HilosFacade::$setting = new SettingsAccessor(ThrottlePoolTestZeroGraceCatalog::class);
        $page = $this->dispatchThrottledAction();

        usleep(5000);
        $page->router->releaseExpiredDeferredActions();

        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->actionException);
        $this->assertSame(ActionRateLimitedException::ERROR_CODE, $page->actionException->errorCode);
        $this->assertSame(1, $page->actionException->retryAfter);
    }

    public function testABlockAlreadyInForceRefusesWithoutAskingTheAgent(): void
    {
        $this->blockKey(ThrottleScope::SESSION, self::SESSION_IDENTITY);

        $page = $this->dispatchThrottledAction();

        $this->assertFalse($page->handled);
        $this->assertInstanceOf(ActionRateLimitedException::class, $page->actionException);
        $this->assertSame([], $this->queuedChecks());
    }

    public function testAnActionThePageDidNotThrottleIsNotParked(): void
    {
        $page = $this->dispatchAction(ThrottlePoolTestPage::OPEN_ACTION);

        $this->assertTrue($page->handled);
        $this->assertSame([], $this->queuedChecks());
    }

    public function testASwitchedOffLayerRunsTheActionAndQueuesNothing(): void
    {
        putenv(EnvConstants::HILOS_AUTH_THROTTLE_ENABLED->name . '=false');

        $page = $this->dispatchThrottledAction();

        $this->assertTrue($page->handled);
        $this->assertNull($page->actionException);
        $this->assertSame([], $this->queuedChecks());
    }

    /**
     * Dispatches the throttled action and returns the page it was routed to.
     *
     * @param ?string $requestId Client-minted request id, or null for an untracked action
     * @param ?string $userActionKey Source attempt key, or null when none was assigned
     * @return ThrottlePoolTestPage Page the action was routed to
     * @throws PageNotFoundException When the fixture page cannot be resolved
     */
    private function dispatchThrottledAction(?string $requestId = null, ?string $userActionKey = null): ThrottlePoolTestPage
    {
        return $this->dispatchAction(ThrottlePoolTestPage::THROTTLED_ACTION, $requestId, userActionKey: $userActionKey);
    }

    /**
     * Dispatches one action through a fresh router and returns the page it was routed to.
     *
     * @param string $action Action name to dispatch
     * @param ?string $requestId Client-minted request id, or null for an untracked action
     * @param array<string, mixed> $payload Payload to parse before asking for verdicts
     * @param string $verdictSignal Parking agent's own answer name
     * @param ?string $userActionKey Source attempt key, or null when none was assigned
     * @return ThrottlePoolTestPage Page the action was routed to
     * @throws PageNotFoundException When the fixture page cannot be resolved
     */
    private function dispatchAction(
        string $action,
        ?string $requestId = null,
        array $payload = [],
        string $verdictSignal = HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT,
        ?string $userActionKey = null,
    ): ThrottlePoolTestPage {
        $factory = new ThrottlePoolTestPageFactory(new ThrottlePoolTestAgent());
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig([
                ThrottlePoolTestPage::THROTTLED_ACTION => ThrottlePoolTestPage::PAGE,
                ThrottlePoolTestPage::OPEN_ACTION => ThrottlePoolTestPage::PAGE,
                HilosSignalConstants::STATUS_SUBSCRIBE => ThrottlePoolTestPage::PAGE,
            ]),
            throttleVerdictSignal: $verdictSignal,
        );

        $router->dispatchAction(
            new WebSocketActionSignalDTO(
                acceptKey: self::ACCEPT_KEY,
                action: $action,
                data: $payload,
                requestId: $requestId,
                clientIp: self::CLIENT_IP,
                sessionIdentity: self::SESSION_IDENTITY,
            ),
            SignalSource::WEBSOCKET,
            $userActionKey,
        );

        $page = $factory->getPage(ThrottlePoolTestPage::PAGE);
        $this->assertInstanceOf(ThrottlePoolTestPage::class, $page);
        $page->router = $router;

        return $page;
    }

    /**
     * Hands one verdict to the router the way a routed agent signal would.
     *
     * @param PageSignalRouter $router Router holding the parked action
     * @param ThrottleVerdictSignalData $verdict Verdict to deliver
     */
    private function deliverVerdict(PageSignalRouter $router, ThrottleVerdictSignalData $verdict): void
    {
        $router->dispatchAgentSignal(
            new AgentSignalData($verdict),
            SignalSource::AGENT,
            HilosSignalConstants::HILOS_AUTH_THROTTLE_VERDICT,
        );
    }

    /**
     * Drains the signal queue and returns the verdict requests it holds.
     *
     * @return list<ThrottleCheckSignalData> Checks queued for the throttle agent, in order
     */
    private function queuedChecks(): array
    {
        $checks = [];
        while (($signal = HilosFacade::$sr?->getNextQueuedSignal()) instanceof SignalDTO) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_AUTH_THROTTLE_CHECK) {
                continue;
            }

            $payload = $signal->data instanceof AgentSignalData ? $signal->data->data : null;
            if ($payload instanceof ThrottleCheckSignalData) {
                $checks[] = $payload;
            }
        }

        return $checks;
    }

    /**
     * Mounts the counters and puts one key under a block this worker can already see.
     *
     * @param string $scope Throttle scope to block
     * @param string $identity Identity to block
     * @param string $action Guarded action to block
     */
    private function blockKey(string $scope, string $identity, string $action = ThrottlePoolTestPage::THROTTLED_ACTION): void
    {
        $rt = new ThrottlePoolTestRtContext();
        $rt->mountFeatureRuntime([new AuthThrottleFeature()]);
        HilosFacade::$rt = $rt;

        RtTruthSourceRegistry::register(StateAuthAttempt::RT_COLLECTION, TruthSourceKeys::all(), self::AGENT_ID);
        ExecutionContext::setCurrentAgentId(self::AGENT_ID);

        $attempts = $rt->hilosAuthAttempts;
        $this->assertInstanceOf(AuthAttempts::class, $attempts);
        $attempts->actions->open($scope, $identity, $action);
        $attempts[StateAuthAttempt::keyFor($scope, $identity, $action)]
            ?->actions->block(1, microtime(true) + self::RETRY_AFTER, microtime(true));
    }
}

final class ThrottlePoolTestPage extends AbstractPage
{
    public const string PAGE = 'throttle_pool';

    public const string THROTTLED_ACTION = 'sign_in';

    public const string OPEN_ACTION = 'read_something';

    public const array THROTTLED_ACTIONS = [self::THROTTLED_ACTION, HilosSignalConstants::STATUS_SUBSCRIBE];

    public bool $handled = false;

    public ?ActionPayloadDTO $handledDto = null;

    public ?Throwable $actionException = null;

    public ?Throwable $trackedFailure = null;

    public ?bool $trackedDetailAllowed = null;

    /** Router that dispatched into this page, so a test can drive its pool. */
    public ?PageSignalRouter $router = null;

    /**
     * Records that the handler ran.
     *
     * @param string $acceptKey WebSocket accept key (unused)
     * @param string $action Action name (unused)
     * @param ActionPayloadDTO $dto Parsed payload captured after the throttle wait
     * @return ?ActionReplyDTO Always null; the fixture only records that it ran
     */
    public function onAction(string $acceptKey, string $action, ActionPayloadDTO $dto): ?ActionReplyDTO
    {
        $this->handled = true;
        $this->handledDto = $dto;

        return null;
    }

    /**
     * Captures the untracked failure so a test can assert the refusal.
     *
     * @param string $acceptKey WebSocket accept key (unused)
     * @param string $action Action name (unused)
     * @param ActionPayloadDTO $dto Action payload (unused)
     * @param Throwable $e Action failure exposed to the client
     */
    public function onActionException(string $acceptKey, string $action, ActionPayloadDTO $dto, Throwable $e): void
    {
        $this->actionException = $e;
    }

    /**
     * Captures the tracked failure ack instead of queuing it to a connection.
     *
     * @param string $acceptKey WebSocket accept key (unused)
     * @param string $action Action name (unused)
     * @param string $requestId Client-minted request id (unused)
     * @param Throwable $e Failure the ack would have been built from
     * @param bool $detailAllowed Whether the dispatcher proved the caller is an administrator
     */
    public function sendActionFailure(
        string $acceptKey,
        string $action,
        string $requestId,
        Throwable $e,
        bool $detailAllowed,
    ): void {
        $this->trackedFailure = $e;
        $this->trackedDetailAllowed = $detailAllowed;
    }
}

/**
 * Page factory fixture exposing the throttled test page.
 *
 * @extends AbstractPageFactory<ThrottlePoolTestAgent>
 */
final class ThrottlePoolTestPageFactory extends AbstractPageFactory
{
    /**
     * @param string $action Action being parsed
     * @param array<string, mixed> $data Wire payload
     * @return ActionPayloadDTO Opted-in DTO for subscribe, existing passthrough for the old cases
     */
    public function createActionPayloadDTO(string $action, array $data): ActionPayloadDTO
    {
        return $action === HilosSignalConstants::STATUS_SUBSCRIBE
            ? StatusSubscribeActionDTO::fromArray($data)
            : parent::createActionPayloadDTO($action, $data);
    }

    /**
     * Creates the throttled test page.
     *
     * @param string $pageName Page name
     * @return AbstractPage Test page instance
     * @throws PageNotFoundException When an unexpected page is requested
     */
    protected function createPage(string $pageName): AbstractPage
    {
        if ($pageName === ThrottlePoolTestPage::PAGE) {
            return new ThrottlePoolTestPage($this->agent);
        }

        throw new PageNotFoundException($pageName);
    }

    /**
     * Reports whether the throttled test page is available.
     *
     * @param string $pageName Page name
     * @return bool True for the throttled test page
     */
    public function hasPage(string $pageName): bool
    {
        return $pageName === ThrottlePoolTestPage::PAGE;
    }
}

final class ThrottlePoolTestAgent implements PageAgentInterface
{
    /**
     * Returns the fixture agent id.
     *
     * @return string Agent id
     */
    public function getId(): string
    {
        return 'unit-throttle-page-agent';
    }

    /**
     * Returns the fixture signal source, which is also the verdict's return address.
     *
     * @return SignalSourceInterface Signal source
     */
    public function getAgentSignalSource(): SignalSourceInterface
    {
        return new SignalSource(SignalSource::AGENT, 'throttle_pool_agent');
    }
}

/**
 * Runtime context fixture that mounts only what a declared feature asks for.
 */
final class ThrottlePoolTestRtContext extends RtContext
{
    /**
     * Declares no project runtime of its own; the feature mount is the whole fixture.
     */
    public function configure(): void
    {
    }
}

/** Settings catalog fixture that gives a silent throttle agent no grace at all. */
final class ThrottlePoolTestZeroGraceCatalog implements CatalogProviderInterface
{
    /**
     * @return array<string, array<string, mixed>> The grace key alone, defaulting to zero
     */
    public static function getCatalog(): array
    {
        return [
            AuthThrottleSettings::OUTAGE_GRACE_SECONDS_KEY => [
                SettingsCatalogConstants::CATALOG_ENTRY_TYPE => SettingsCatalogConstants::TYPE_INTEGER,
                SettingsCatalogConstants::CATALOG_ENTRY_DEFAULT_VALUE => 0,
                SettingsCatalogConstants::CATALOG_ENTRY_RULE => NonNegativeIntegerRule::class,
            ],
        ];
    }
}

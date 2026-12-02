<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Demo\Chat\Hilos;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\TruthSource\TruthSourceGrant;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Hilos as HilosFacade;
use Hilos\Runtime\State\Item\AdminViewModeRuntime;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\TruthSource\RtTruthSourceRegistry;
use ReflectionMethod;
use ReflectionProperty;

/** Gives a browser case its own runtime rows and restores the claims for the affected keys. */
final class ChatPageRuntime
{
    private ?RtContext $runtime = null;
    private ?BrowserContext $browser = null;
    private ?SignalRouter $router = null;

    /** @var class-string<HilosFacade>|null */
    private ?string $appClass = null;

    /** @var array<string, array<string, TruthSourceGrant>> Incoming RT claims before parent setup */
    private readonly array $runtimeClaims;

    /** @var array<string, array<string, TruthSourceGrant>> Incoming DB claims before parent setup */
    private readonly array $databaseClaims;

    private readonly ?string $writer;

    private ?string $connectionWriter = null;

    public function __construct()
    {
        $this->runtimeClaims = new ReflectionProperty(RtTruthSourceRegistry::class, 'sources')->getValue();
        $this->databaseClaims = new ReflectionProperty(TruthSourceRegistry::class, 'sources')->getValue();
        $this->writer = ExecutionContext::currentAgentId();
    }

    /**
     * @param string $agent Connection writer for the isolated runtime
     * @param SignalRouter $router Case-local browser router
     * @param string $parentWriter Writer of the parent fixture's ORM rows
     * @param bool $adminView Whether the case uses the daemon's admin-view writer
     */
    public function open(string $agent, SignalRouter $router, string $parentWriter, bool $adminView = true): void
    {
        $this->runtime = Hilos::$rt;
        $this->browser = Hilos::$browser;
        $this->router = Hilos::$sr;
        $this->appClass = Hilos::appClass();
        $this->connectionWriter = $agent;
        ExecutionContext::setCurrentAgentId($parentWriter);
        $property = new ReflectionProperty(RtTruthSourceRegistry::class, 'sources');
        $sources = $property->getValue();
        unset($sources[ChatRtContext::connections]);
        if ($adminView) {
            unset($sources[AdminViewModeRuntime::RT_ITEM]);
        }
        $property->setValue(null, $sources);

        $runtime = new ChatRtContext();
        $runtime->mountFeatureRuntime(new ReflectionMethod(Hilos::class, 'featureDefinitions')->invoke(null));
        $runtime->configure();
        $runtime->bindStateCollectionNames();
        Hilos::$rt = $runtime;
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), $agent);
        if ($adminView) {
            RtTruthSourceRegistry::registerDaemon(AdminViewModeRuntime::RT_ITEM);
        }
        Hilos::initBrowser();
        Hilos::initSignalRouter($router);
    }

    /**
     * @param string $acceptKey Case connection identity
     * @param ?int $userId Signed-in person, or null for a guest
     * @param ?string $token Session token, when connected to a session
     * @param ?int $sessionId Session row, when connected to a session
     */
    public function registerConnection(string $acceptKey, ?int $userId, ?string $token = null, ?int $sessionId = null): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: $this->connectionWriter),
            static fn () => Hilos::$rt->connections->actions->register($acceptKey, $userId, $token, $sessionId),
        );
    }

    /** @param bool $enabled Daemon-owned admin-view switch value */
    public function setAdminView(bool $enabled): void
    {
        ExecutionContext::run(new ExecutionFrame(agentId: RtTruthSourceRegistry::DAEMON_SOURCE_ID), static function () use ($enabled): void {
            Hilos::$rt->hilosAdminViewModeRuntime->actions->set($enabled);
        });
    }

    /** Returns the surrounding contexts and grants after the parent finishes its handler. */
    public function close(): void
    {
        FixtureCleanup::run(
            function (): void {
                if ($this->appClass !== null) {
                    Hilos::$browser = $this->browser;
                    Hilos::$sr = $this->router;
                    Hilos::$rt = $this->runtime;
                    new ReflectionProperty(HilosFacade::class, 'appClass')->setValue(null, $this->appClass);
                }
            },
            fn () => new ReflectionProperty(TruthSourceRegistry::class, 'sources')->setValue(null, $this->databaseClaims),
            fn () => new ReflectionProperty(RtTruthSourceRegistry::class, 'sources')->setValue(null, $this->runtimeClaims),
            fn () => ExecutionContext::setCurrentAgentId($this->writer),
        );
    }
}

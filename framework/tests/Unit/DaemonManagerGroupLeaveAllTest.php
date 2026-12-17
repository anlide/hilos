<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Group\DTO\GroupLeaveAllSignalData;
use Hilos\Core\Group\GroupMembership;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;
use PHPUnit\Framework\TestCase;

final class DaemonManagerGroupLeaveAllTest extends TestCase
{
    private const string OWNER = 'group-cutoff-owner';
    private const string FIRST = 'first-tab';
    private const string SECOND = 'second-tab';
    private const string GROUP = 'hilos_notifications:7';
    private const string PAGE = 'profile';

    private GroupSocketFixture $socket;
    private ?SignalRouter $previousRouter;
    private ?RtContext $previousRt;
    private ?EnvAccessor $previousEnv;

    protected function setUp(): void
    {
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousEnv = Hilos::$env;
        Hilos::$env = new EnvAccessor();
        Hilos::$sr = new SignalRouter();
        $runtime = new BindUserGroupsRtContext();
        $runtime->configure();
        Hilos::$rt = $runtime;
        $this->socket = new GroupSocketFixture();
        RtTruthSourceRegistry::register(BindUserGroupsRtContext::connections, TruthSourceKeys::all(), self::OWNER);
        ExecutionContext::setCurrentAgentId(self::OWNER);
        foreach ([self::FIRST, self::SECOND] as $key) {
            $this->socket->open($key);
            $runtime->connectionsRegistry()->actions->register($key, null);
            GroupMembership::join($key, self::GROUP, new SignalSource(SignalSource::WORKER));
        }
        $this->socket->drain();
    }

    protected function tearDown(): void
    {
        $this->socket->close();
        RtTruthSourceRegistry::unregisterAgent(self::OWNER);
        ExecutionContext::setCurrentAgentId(null);
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        Hilos::$env = $this->previousEnv;
    }

    public function testTheCutoffEndsOnlyTheOriginalTabsGroupsAndKeepsItsPage(): void
    {
        $router = $this->socket->router;
        $router->subscribeToPage(self::PAGE, new WebSocketPageSubscribeSignalDTO(self::FIRST, self::PAGE));
        self::assertSame(self::GROUP, $router->groupSubscriptionName(self::FIRST, self::GROUP));

        $this->socket->cutoff(new GroupLeaveAllSignalData([self::FIRST], throughMembershipGeneration: 0));

        self::assertNull($router->groupSubscriptionName(self::FIRST, self::GROUP));
        self::assertSame(self::GROUP, $router->groupSubscriptionName(self::SECOND, self::GROUP));
        self::assertSame(self::PAGE, $router->pageSubscription(self::FIRST)?->page);
    }

    public function testAnAddressedOldCutoffAndItsRepeatKeepMembershipOfANewerGeneration(): void
    {
        Hilos::$rt->connectionsRegistry()[self::FIRST]->actions->bindUser(null, resetMemberships: true);
        GroupMembership::join(self::FIRST, self::GROUP, new SignalSource(SignalSource::WORKER));
        $this->socket->drain();
        $cutoff = new GroupLeaveAllSignalData([self::FIRST], throughMembershipGeneration: 0);
        $this->socket->cutoff($cutoff);
        $this->socket->cutoff($cutoff);

        self::assertSame(self::GROUP, $this->socket->router->groupSubscriptionName(self::FIRST, self::GROUP));
        self::assertSame(1, $this->socket->router->groupMembershipGeneration(self::FIRST, self::GROUP));
        self::assertSame(self::GROUP, $this->socket->router->groupSubscriptionName(self::SECOND, self::GROUP));
    }
}

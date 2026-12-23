<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\Agent\AbstractUserAgent;

/**
 * The page answer of the profile wire tests, in its strict form: the first signal the subscription
 * queues is the page response, addressed to the subscriber.
 */
trait ProfilePageWireAnswer
{
    /**
     * @param WireContractCase $case Expected page answer
     * @param class-string<Hilos> $app Test project serving the page
     * @param int $userId Person behind the subscribing connection
     * @param string $acceptKey Subscribing connection
     * @param callable(PageAgentInterface): AbstractPage $page The subscribed page, built on the page agent
     * @param ?AbstractUserAgent $personAgent The person's own agent serving the page, or null for a shared one
     */
    private function assertProfilePageAnswer(
        WireContractCase $case,
        string $app,
        int $userId,
        string $acceptKey,
        callable $page,
        ?AbstractUserAgent $personAgent = null,
    ): void {
        Hilos::$sr = new TestProjectSignalRouter($app);
        $app::initBrowser(new IdentityTestBrowser($userId, false));
        $page($personAgent ?? $this->sharedPageAgent())->onSubscribe($acceptKey, new PageRouteParams([]));

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        $case->assertSent(WireContractServer::addressed($signal, $acceptKey));
    }

    /** @return PageAgentInterface Agent serving the page for everybody, with no rows of its own */
    private function sharedPageAgent(): PageAgentInterface
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('profile-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        return $agent;
    }
}

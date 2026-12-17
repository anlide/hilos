<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Tests\Fixtures\TestProjectSignalRouter;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A framework page's answer to an administrator's subscription, proved against its sample. The pages
 * are registered on a fixture facade the subclass names; the subclass keeps the provider, so each
 * sample address stays written in its own test file.
 */
abstract class PageAnswerWireContractTestCase extends TestCase
{
    /** Connection the administrator subscribes on. */
    private const string ACCEPT_KEY = 'page-reader';

    /** Agent the page is served by. */
    private const string AGENT_ID = 'page-agent';

    private ?SignalRouter $previousRouter;
    private ?BrowserContext $previousBrowser;
    private ?RtContext $previousRt;

    /** @var class-string<Hilos> Facade bound before the test */
    private string $previousFacade;

    /** @return iterable<string, array{string, string, array<string, string>}> Sample, page key and subscription params */
    abstract public static function pages(): iterable;

    /**
     * @param string $sample Sample address of the page's full response
     * @param string $page Page registered in the fixture facade
     * @param array<string, string> $params Route params of the admin subscription
     */
    #[DataProvider('pages')]
    public function testSendsThePageAnswerOfItsWireContractSample(string $sample, string $page, array $params): void
    {
        WireContract::read($sample)->prove([
            'admin' => function (WireContractCase $case) use ($page, $params): void {
                $case->assertSent(WireContractServer::frame($this->pageAnswerFrame($page, new PageRouteParams($params))));
            },
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $facade = $this->facade();
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousRt = Hilos::$rt;
        $this->previousFacade = Hilos::appClass();
        Hilos::$sr = new TestProjectSignalRouter($facade);
        Hilos::$rt = null;
        $facade::initBrowser(new IdentityTestBrowser(1, true));
    }

    protected function tearDown(): void
    {
        Hilos::$sr = $this->previousRouter;
        Hilos::$rt = $this->previousRt;
        $this->previousFacade::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }

        parent::tearDown();
    }

    /** @return class-string<Hilos> Fixture facade whose PAGES map each page key to its test page class */
    abstract protected function facade(): string;

    /**
     * @param string $page Page registered in the fixture facade
     * @param PageRouteParams $params Route params of the admin subscription
     * @return SignalDTO The queued response addressed to the subscriber
     */
    private function pageAnswerFrame(string $page, PageRouteParams $params): SignalDTO
    {
        $pageClass = $this->facade()::PAGES[$page];
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(self::AGENT_ID);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, $pageClass::SUBSCRIPTION_AGENT_TYPE));

        new $pageClass($agent)->onSubscribe(self::ACCEPT_KEY, $params);

        return WireContractServer::pageResponse(self::ACCEPT_KEY, $page);
    }
}

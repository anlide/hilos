<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Tests\Fixtures\ChatDatabaseReader;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\AboutPage;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Copyright\PageCopyright;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Testing\IntegrationTest;
use Hilos\Testing\RollbackIntegrationTestCase;

abstract class AboutPageIntegrationEnvironment extends RollbackIntegrationTestCase
{
    private ?ChatDatabaseReader $databaseReader = null;

    protected function prepareIntegrationEnvironment(): void
    {
        $this->databaseReader = new ChatDatabaseReader();
        $this->databaseReader->open();
    }

    protected function releaseIntegrationEnvironment(): void
    {
        $this->databaseReader?->restore();
    }
}

#[IntegrationTest]
final class AboutPageTest extends AboutPageIntegrationEnvironment
{
    private const string ACCEPT_KEY = 'about-page-accept';

    public function testThePublicPageAnswersWithItsCopyrightDates(): void
    {
        $previousRouter = Hilos::$sr;
        $router = new SignalRouter();
        Hilos::$sr = $router;
        try {
            $router->subscribeToPage(AboutPage::PAGE, new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, AboutPage::PAGE));
            new AboutPage(new ChatAgent())->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
        } finally {
            Hilos::$sr = $previousRouter;
        }

        $signal = $router->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
        $wire = $signal->data->data->toArray();
        self::assertSame(AboutPage::PAGE, $wire[PageResponseSignalData::page]);
        self::assertSame([
            'holder' => 'Hilos Chat',
            'notice' => 'year',
            'createdOn' => '2026-06-14',
            'modifiedOn' => '2026-10-20',
        ], $wire[PageResponseSignalData::payload][PagePayload::data][PageCopyright::WIRE_KEY]);
        self::assertNull($router->getNextQueuedSignal());
    }
}

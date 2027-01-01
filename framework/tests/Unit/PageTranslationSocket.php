<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Daemon\BrowserDeliveryAdmission;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\Client\WebSocketClient;
use Hilos\Socket\WebSocket\Delivery\DeliveryQueue;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContractServer;
use PHPUnit\Framework\Assert;
use ReflectionProperty;

require_once __DIR__ . '/HilosConnectionsViewTest.php';

/** The real socket reader and address admission, stopping at the queue's outgoing JSON. */
final class PageTranslationSocket extends WebSocketClientTestProbe
{
    /** @param string $acceptKey Connection whose real page subscriptions the test drives */
    public function connectTab(string $acceptKey): void
    {
        $this->acceptKey = $acceptKey;
        $this->handshakeCompleted = true;
    }

    /**
     * @param string $page Requested page
     * @param array<string, string> $params Route values
     * @return SignalDTO Restored request with the socket's opening token
     */
    public function subscribe(string $page, array $params = []): SignalDTO
    {
        $this->acceptJson(json_encode([
            'type' => SignalTypeConstants::PAGE_SUBSCRIBE, 'page' => $page, 'params' => (object)$params,
        ], JSON_THROW_ON_ERROR));
        $signal = self::take(SignalTypeConstants::PAGE_SUBSCRIBE, $page);
        Assert::assertInstanceOf(WebSocketPageSubscribeSignalDTO::class, $signal->data);
        Assert::assertSame($this->acceptKey, $signal->data->acceptKey);
        Assert::assertSame($page, $signal->data->page);
        Assert::assertSame($params, $signal->data->params);
        Assert::assertNotNull($signal->data->deliveryId);
        Assert::assertSame($this->pageOpeningId($page), $signal->data->deliveryId);

        return $signal;
    }

    /**
     * @param string $type Expected envelope type
     * @param string $name Expected signal name
     * @return SignalDTO Admitted signal after the worker roundtrip
     */
    public static function take(string $type, string $name): SignalDTO
    {
        $queued = Hilos::$sr->getNextQueuedSignal();
        Assert::assertNotNull($queued);
        Assert::assertTrue(Hilos::$sr->isSignalApplicable($queued));
        $signal = SignalDTO::fromArray($queued->toArray());
        Assert::assertSame($type, $signal->signalType->getType());
        Assert::assertSame($name, $signal->signalName->getName());
        Assert::assertSame($queued->signalSource->getSource(), $signal->signalSource->getSource());
        Assert::assertSame($queued->signalSource->getType(), $signal->signalSource->getType());
        Assert::assertSame($queued->signalSource->getIndex(), $signal->signalSource->getIndex());
        Assert::assertSame($queued->meta, $signal->meta);
        Assert::assertEquals($queued->data->toArray(), $signal->data->toArray());

        return $signal;
    }

    /**
     * @param SignalDTO $signal Restored worker response
     * @param string $page Address that was judged
     * @return string The one admitted frame, with its opening supplied by the socket
     */
    public function deliver(SignalDTO $signal, string $page): string
    {
        Assert::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        Assert::assertSame($this->acceptKey, $signal->data->targetAcceptKey);
        $opening = $this->pageOpeningId($page);
        Assert::assertNotNull($opening);
        Assert::assertSame($opening, $signal->meta[WebSocketPageSubscribeSignalDTO::DELIVERY_ID]);
        Assert::assertSame($page, $signal->meta[WebSocketPageSubscribeSignalDTO::PAGE]);
        $frame = new WireContractServer()->prepareSignalFrame($signal);
        Assert::assertNotNull($frame);
        Assert::assertSame(WireContractServer::frame($signal), $frame->json);
        Assert::assertSame($opening, $frame->pageDeliveryId);
        Assert::assertSame(BrowserDeliveryAdmission::Accepted, $this->admitDeliveryFrame($frame));
        Assert::assertSame(WireContractServer::frame($signal), $frame->json);

        return $this->drainPage($page, $opening);
    }

    /**
     * @param string $page Page of the admitted frame
     * @param string $opening Subscription token held by the socket
     * @return string The one JSON message released by the socket queue
     */
    public function drainPage(string $page, string $opening): string
    {
        $this->completeDelivery($page, $opening);
        $queue = new ReflectionProperty(WebSocketClient::class, 'deliveryQueue')->getValue($this);
        Assert::assertInstanceOf(DeliveryQueue::class, $queue);
        $texts = $queue->drainPortion($this->deliveryNowMs(), 10, force: true, pageDeliveryId: $opening);
        Assert::assertCount(1, $texts);

        return $texts[0];
    }

    /**
     * @param PageSignalRouter $router Real page handler for a move or a refusal
     * @param string $page Original address
     * @param array<string, string> $params Original params
     * @param string $signalName Expected terminal answer
     * @param class-string $payloadClass Expected inner DTO
     * @return string Response on the second opening under the second decision
     */
    public function refresh(PageSignalRouter $router, string $page, array $params, string $signalName, string $payloadClass): string
    {
        $facade = new ReflectionProperty(Hilos::class, 'appClass');
        $previous = Hilos::appClass();
        $runtime = Hilos::$rt;
        try {
            $facade->setValue(null, PageTranslationTestHilos::class);
            Hilos::$rt = new class extends RtContext {
                /** Mount the session connection fixture as the project's only runtime collection. */
                public function configure(): void
                {
                    $this->_stateCollections['tabs'] = SessionViewStates::init();
                    $this->setRepresent('tabs', SessionViewConnections::class);
                }
            };
            Hilos::$rt->configure();
            $row = SessionViewConnection::create($this->acceptKey, null);
            $row->applyDiff(['translationRevision' => 2, 'translationGeneration' => $row->membershipGeneration]);
            Hilos::$rt->sessionConnectionsSource()->add($row);

            $first = $this->subscribe($page, $params);
            $request = $this->subscribe($page, $params);
            Assert::assertNotSame($first->data->deliveryId, $request->data->deliveryId);
            Hilos::$sr->subscribeToPage($page, $request->data);
            $router->resendPage($page, $this->acceptKey, $params);
            $answer = self::take(SignalTypeConstants::WS_USER, $signalName);
            Assert::assertInstanceOf(WebSocketSignalData::class, $answer->data);
            Assert::assertInstanceOf($payloadClass, $answer->data->data);
            Assert::assertSame(2, $answer->data->data->translationRevision);
            Assert::assertNull(Hilos::$sr->getNextQueuedSignal());

            return $this->deliver($answer, $page);
        } finally {
            $facade->setValue(null, $previous);
            Hilos::$rt = $runtime;
        }
    }
}

/** The unit-test pages need only an accepted decision, without a language reference. */
abstract class PageTranslationTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::I18N];
}

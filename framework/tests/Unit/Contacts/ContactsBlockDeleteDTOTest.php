<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit\Contacts;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosPageConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Contacts\DTO\ContactsBlockDeleteSignalData;
use Hilos\Contacts\Library\ContactsLibraryAgent;
use Hilos\Core\Action\ActionRefusal;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Action\HandoverAskInterface;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Exception\InvalidFormatException;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactsBlockDeleteActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

/** Strict browser input, worker transport and wire contract for contact block deletion. */
final class ContactsBlockDeleteDTOTest extends TestCase
{
    private const string ACCEPT_KEY = 'contacts-block-delete-admin';
    private const string REQUEST_ID = '1';

    private ?SignalRouter $previousRouter = null;
    private ?BrowserContext $previousBrowser = null;
    /** @var class-string<Hilos> */
    private string $previousAppClass = Hilos::class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        $this->previousBrowser = Hilos::$browser;
        $this->previousAppClass = Hilos::appClass();
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousAppClass);
        Hilos::$sr = $this->previousRouter;
        $this->previousAppClass::initBrowser($this->previousBrowser);
        if ($this->previousBrowser === null) {
            Hilos::resetBrowser();
        }
        parent::tearDown();
    }

    public function testRawAndWrappedActionPreserveTargetAndConfirmationSnapshot(): void
    {
        $payload = [
            HilosContactsBlockDeleteActionDTO::id => 7,
            HilosContactsBlockDeleteActionDTO::expectedTitle => 'General',
            HilosContactsBlockDeleteActionDTO::expectedContactCount => 2,
        ];
        foreach ([$payload, ['data' => $payload, 'requestId' => 'outside']] as $input) {
            $dto = HilosContactsBlockDeleteActionDTO::fromArray($input);
            self::assertSame($payload, $dto->toArray());
            self::assertSame(HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE, $dto->getAction());
            self::assertSame($payload, HilosContactsBlockDeleteActionDTO::fromJson($dto->toJson())->toArray());
        }
        self::assertSame([], HilosContactsBlockDeleteActionDTO::SECRET_FIELDS);

        $emptyBlock = [
            HilosContactsBlockDeleteActionDTO::id => 1,
            HilosContactsBlockDeleteActionDTO::expectedTitle => '  Support Desk  ',
            HilosContactsBlockDeleteActionDTO::expectedContactCount => 0,
        ];
        self::assertSame($emptyBlock, HilosContactsBlockDeleteActionDTO::fromArray($emptyBlock)->toArray());
    }

    /** @return iterable<string, array{array<string, mixed>}> Missing, mistyped and out-of-range browser inputs */
    public static function invalidActions(): iterable
    {
        $valid = ['id' => 7, 'expectedTitle' => 'General', 'expectedContactCount' => 2];
        foreach (array_keys($valid) as $key) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];
        }
        foreach ([null, '7', 7.0, true, false, 0, -1, [], new stdClass()] as $index => $value) {
            yield 'id ' . $index => [array_replace($valid, ['id' => $value])];
        }
        foreach ([null, 1, 1.5, true, false, '', " \t\n ", "\xFF", [], new stdClass()] as $index => $value) {
            yield 'expectedTitle ' . $index => [array_replace($valid, ['expectedTitle' => $value])];
        }
        foreach ([null, '2', 2.0, true, false, -1, [], new stdClass()] as $index => $value) {
            yield 'expectedContactCount ' . $index => [array_replace($valid, ['expectedContactCount' => $value])];
        }
        foreach ([null, 'bad', 1, 1.5, false, true, new stdClass()] as $index => $value) {
            yield 'wrapper ' . $index => [array_replace($valid, ['data' => $value])];
        }
        yield 'empty wrapper' => [array_replace($valid, ['data' => []])];
    }

    /** @param array<string, mixed> $payload Invalid browser body */
    #[DataProvider('invalidActions')]
    public function testActionRejectsMissingMistypedAndInvalidInput(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        HilosContactsBlockDeleteActionDTO::fromArray($payload);
    }

    public function testInternalRoundtripCarriesCorrelationAndExplicitNulls(): void
    {
        foreach ([null, 'request-1', str_repeat('я', 128)] as $requestId) {
            foreach ([null, 'Block "General" deleted.'] as $message) {
                $payload = self::askPayload($requestId, $message);
                $dto = ContactsBlockDeleteSignalData::fromArray($payload);
                self::assertInstanceOf(HandoverAskInterface::class, $dto);
                self::assertSame($payload, $dto->toArray());
                self::assertSame($payload, ContactsBlockDeleteSignalData::fromJson($dto->toJson())->toArray());
            }
        }
        self::assertSame(HilosContactsBlockDeleteActionDTO::id, ContactsBlockDeleteSignalData::id);
        self::assertSame(HilosContactsBlockDeleteActionDTO::expectedTitle, ContactsBlockDeleteSignalData::expectedTitle);
        self::assertSame(
            HilosContactsBlockDeleteActionDTO::expectedContactCount,
            ContactsBlockDeleteSignalData::expectedContactCount,
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> Incomplete and invalid transport frames */
    public static function invalidAsks(): iterable
    {
        $valid = self::askPayload(null, null);
        foreach ($valid as $key => $_value) {
            $missing = $valid;
            unset($missing[$key]);
            yield 'missing ' . $key => [$missing];
            $invalid = match ($key) {
                'id' => ['7', 7.0, true, false, 0, -1, []],
                'expectedContactCount' => ['2', 2.0, true, false, -1, []],
                default => [1, 1.5, true, false, []],
            };
            foreach ($invalid as $index => $value) {
                yield $key . ' ' . $index => [array_replace($valid, [$key => $value])];
            }
            if (!in_array($key, ['requestId', 'successMessage'], true)) {
                yield 'null ' . $key => [array_replace($valid, [$key => null])];
            }
        }
        foreach (['expectedTitle', 'replySignal', 'acceptKey', 'action'] as $key) {
            yield 'empty ' . $key => [array_replace($valid, [$key => '  '])];
        }
        yield 'invalid UTF-8 title' => [array_replace($valid, ['expectedTitle' => "\xFF"])];
        yield 'long correlation' => [array_replace($valid, ['requestId' => str_repeat('я', 129)])];
        yield 'invalid UTF-8 correlation' => [array_replace($valid, ['requestId' => "\xFF"])];
    }

    /** @param array<string, mixed> $payload Invalid internal body */
    #[DataProvider('invalidAsks')]
    public function testInternalAskRejectsMissingMistypedAndInvalidTransport(array $payload): void
    {
        $this->expectException(InvalidFormatException::class);
        ContactsBlockDeleteSignalData::fromArray($payload);
    }

    public function testBlockDeleteWireContract(): void
    {
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsBlockDeleteWireTestHilos::class);
        Hilos::$sr = new ContactsBlockDeleteWireTestRouter();
        ContactsBlockDeleteWireTestHilos::initBrowser(new IdentityTestBrowser(1, true));

        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn('contacts-wire-agent');
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));

        $factory = new HilosPageFactory($agent, ContactsBlockDeleteWireTestHilos::class);
        $router = new PageSignalRouter(
            $factory,
            new ActionRouteConfig(ContactsBlockDeleteWireTestHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsBlockDeleteWireTestHilos::getPageSignalRoutes()),
        );
        $action = HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE;

        WireContract::read('action/hilos_contacts_block_delete.json')->prove([
            'request' => function (WireContractCase $case) use ($action, $factory): void {
                $client = WebSocketClientTestProbe::createSocketless();
                $client->acceptKey = self::ACCEPT_KEY;
                $client->acceptedActions = [$action];
                $client->acceptJson($case->json());

                $signal = Hilos::$sr->getNextQueuedSignal();
                self::assertNotNull($signal);
                self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
                self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                self::assertSame(self::ACCEPT_KEY, $signal->data->acceptKey);
                self::assertSame($action, $signal->data->action);
                self::assertSame(self::REQUEST_ID, $signal->data->requestId);

                $dto = $factory->createActionPayloadDTO($signal->data->action, $signal->data->data);
                self::assertInstanceOf(HilosContactsBlockDeleteActionDTO::class, $dto);
                self::assertSame(1, $dto->id);
                self::assertSame('General', $dto->expectedTitle);
                self::assertSame(2, $dto->expectedContactCount);
                self::assertNull(Hilos::$sr->getNextQueuedSignal());
            },
            'reply' => function (WireContractCase $case) use ($action, $router): void {
                $ask = $this->dispatchAndCaptureAsk($router, $action);
                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to($ask, null)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    $ask->replySignal,
                );
                $case->assertSent($this->replyFrame());
            },
            'refused' => function (WireContractCase $case) use ($action, $router): void {
                $ask = $this->dispatchAndCaptureAsk($router, $action);
                $refusal = ActionRefusal::fromThrowable(new ValidationException(
                    'The contact block or its contacts changed. Close this window and confirm again.',
                ));
                $router->dispatchAgentSignal(
                    new AgentSignalData(HandoverAnswerSignalData::to($ask, $refusal)),
                    HilosAgentType::HILOS_CONTACTS_LIBRARY,
                    $ask->replySignal,
                );
                $case->assertSent($this->replyFrame());
            },
        ]);
    }

    /**
     * @param PageSignalRouter $router Gatekeeper page router
     * @param string $action Delete action name
     * @return ContactsBlockDeleteSignalData Captured internal ask
     */
    private function dispatchAndCaptureAsk(PageSignalRouter $router, string $action): ContactsBlockDeleteSignalData
    {
        $router->dispatchAction(
            new WebSocketActionSignalDTO(
                self::ACCEPT_KEY,
                $action,
                [
                    HilosContactsBlockDeleteActionDTO::id => 1,
                    HilosContactsBlockDeleteActionDTO::expectedTitle => 'General',
                    HilosContactsBlockDeleteActionDTO::expectedContactCount => 2,
                ],
                self::REQUEST_ID,
            ),
            'websocket',
        );

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(HilosSignalConstants::CONTACTS_BLOCK_DELETE, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);
        $ask = $signal->data->data;
        self::assertInstanceOf(ContactsBlockDeleteSignalData::class, $ask);
        self::assertSame(1, $ask->id);
        self::assertSame('General', $ask->expectedTitle);
        self::assertSame(2, $ask->expectedContactCount);
        self::assertSame(self::ACCEPT_KEY, $ask->acceptKey);
        self::assertSame(self::REQUEST_ID, $ask->requestId);
        self::assertSame($action, $ask->action);
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE, $ask->replySignal);
        self::assertSame('Block "General" deleted.', $ask->successMessage);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'No browser ack before the contacts writer answers.');

        return $ask;
    }

    /** @return string Serialized action reply frame for the initiating administrator */
    private function replyFrame(): string
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return WireContractServer::frame($signal);
    }

    /**
     * @param ?string $requestId Correlation or explicit null
     * @param ?string $message Success sentence or explicit null
     * @return array<string, mixed> Complete internal frame
     */
    private static function askPayload(?string $requestId, ?string $message): array
    {
        return [
            'id' => 7,
            'expectedTitle' => 'General',
            'expectedContactCount' => 2,
            'replySignal' => HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE,
            'acceptKey' => 'connection',
            'requestId' => $requestId,
            'action' => HilosSignalConstants::HILOS_CONTACTS_BLOCK_DELETE,
            'successMessage' => $message,
        ];
    }
}

final class ContactsBlockDeleteWireTestPage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsBlockDeleteWireTestAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

abstract class ContactsBlockDeleteWireTestHilos extends Hilos
{
    public const array AGENTS = [
        HilosAgentType::HILOS_INDEX => [AgentRegistryKey::WORKER => ContactsBlockDeleteWireTestAgent::class],
        HilosAgentType::HILOS_CONTACTS_LIBRARY => [AgentRegistryKey::WORKER => ContactsLibraryAgent::class],
    ];

    public const array PAGES = [
        HilosPageConstants::HILOS_CONTACTS => ContactsBlockDeleteWireTestPage::class,
    ];
}

final class ContactsBlockDeleteWireTestRouter extends SignalRouter
{
    /** @return class-string<Hilos> */
    protected function hilosClass(): string
    {
        return ContactsBlockDeleteWireTestHilos::class;
    }
}

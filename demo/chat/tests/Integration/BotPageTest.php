<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\LibraryAgent;
use Demo\Chat\Browser\Data\BotStatusBrowserData;
use Demo\Chat\Browser\List\BotProfileBrowserList;
use Demo\Chat\Constants\ChatSignalConstants;
use Demo\Chat\Constants\PageConstants;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Database\Object\Item\Bot;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\BotPage;
use Demo\Chat\Pages\DTO\BotPageSubscribeParams;
use Demo\Chat\Runtime\State\Item\BotAgentStatus as StateBotAgentStatus;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Constants\HttpConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\DTO\PageSubscriptionErrorSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncUpdatedSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\TruthSource\RtTruthSourceRegistry;

/**
 * The bot card answers one page response: the profile, both as the page entity and
 * as the first portion of the `botProfile` list, and the lifecycle status the
 * browser snapshot already holds for that bot. Later writes to that bot reach the open card
 * as deltas of the same list.
 */
final class BotPageTest extends IntegrationTestCase
{
    private const string ACCEPT_KEY = 'bot-page-guest';

    private const string CONNECTIONS_OWNER = 'bot-page-connections';

    private ?LibraryAgent $library = null;

    /** @var list<int> Bots this case created, removed with it */
    private array $botIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->installProjectTriggers();
        Hilos::initBrowser();
        Hilos::initSignalRouter(new SignalRouter());
        $this->library = new LibraryAgent();
        $this->startAgent($this->library);
        $this->holdConnections();
        ExecutionContext::setCurrentAgentId(null);
        $this->botIds = [];
    }

    protected function tearDown(): void
    {
        $this->releaseGuest();
        RtTruthSourceRegistry::unregisterAgent(self::CONNECTIONS_OWNER);
        ExecutionContext::setCurrentAgentId(null);
        foreach ($this->botIds as $botId) {
            if (isset(Hilos::$db->bots[$botId])) {
                Hilos::$db->bots[$botId]->actions->delete();
            }
        }
        if ($this->library !== null) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->library->getId()));
            TruthSourceRegistry::unregisterAgent($this->library->getId());
        }
        Hilos::$sr = null;
        parent::tearDown();
    }

    public function testExistingIdAnswersWithTheProfileAndTheCurrentStatus(): void
    {
        $botId = $this->createBot('Present bot', true);
        $this->createBot('Neighbour bot', true);
        $this->writeStatus($botId, StateBotAgentStatus::STATUS_JOINED);
        $before = Hilos::$rt->botAgentStatuses[(string)$botId]->toArray();

        $response = $this->pageResponse($this->subscribe($botId));

        self::assertSame($this->profileOf($botId), $response->payload->entities[BotPage::ENTITY_SLOT]);
        self::assertSame($this->profileItemsOf($botId), $this->profileItems($response));
        self::assertSame(
            $response->payload->entities[BotPage::ENTITY_SLOT],
            $this->profileItems($response)[0][PagePayload::slots][ChatDbContext::bots],
        );
        self::assertSame($before, $response->payload->data[BotStatusBrowserData::DATA]);
        self::assertSame($before, Hilos::$rt->botAgentStatuses[(string)$botId]->toArray());
    }

    public function testExistingIdAnswersTheFrameOfItsWireContractSample(): void
    {
        WireContract::read('page/bot.json', dirname(__DIR__) . '/wire-contracts')->prove([
            'existing' => function (WireContractCase $case): void {
                $botId = $this->createBot('Present bot', true);
                $this->createBot('Neighbour bot', true);
                $this->writeStatus($botId, StateBotAgentStatus::STATUS_JOINED);

                $case->assertSent(WireContractServer::frame($this->pageResponseSignal($this->subscribe($botId))));
            },
        ]);
    }

    public function testNoStatusRowArrivesEmptyAndDoesNotStartTheBot(): void
    {
        $botId = $this->createBareBot('Quiet bot');

        $signals = $this->subscribe($botId);
        $response = $this->pageResponse($signals);

        self::assertSame($this->profileOf($botId), $response->payload->entities[BotPage::ENTITY_SLOT]);
        self::assertFalse($response->payload->entities[BotPage::ENTITY_SLOT][Bot::active]);
        self::assertSame($this->profileItemsOf($botId), $this->profileItems($response));
        $listed = $this->profileItems($response)[0][PagePayload::slots][ChatDbContext::bots];
        self::assertSame($response->payload->entities[BotPage::ENTITY_SLOT], $listed);
        self::assertFalse($listed[Bot::active]);
        $nullable = [Bot::description, Bot::style, Bot::topics, Bot::personality];
        self::assertSame($nullable, array_keys(array_intersect_key($listed, array_flip($nullable))));
        self::assertSame([], $response->payload->data[BotStatusBrowserData::DATA]);
        self::assertNull(Hilos::$rt->botAgentStatuses[(string)$botId]);
        self::assertFalse(Hilos::$db->bots[$botId]->active);
        self::assertNotContains(
            ChatSignalConstants::BOT_AGENT_START,
            array_map(static fn (SignalDTO $signal): string => $signal->signalName->getName(), $signals),
        );
    }

    public function testJoinedAndLeftStayOnThisBotAndTheReaderDoesNotRewriteThem(): void
    {
        $botId = $this->createBot('Joined bot', true);
        $otherBotId = $this->createBot('Other bot', true);
        $this->writeStatus($otherBotId, StateBotAgentStatus::STATUS_JOINED);
        $otherBefore = Hilos::$rt->botAgentStatuses[(string)$otherBotId]->toArray();

        $this->writeStatus($botId, StateBotAgentStatus::STATUS_JOINED);
        $joinedBefore = Hilos::$rt->botAgentStatuses[(string)$botId]->toArray();
        $joined = $this->pageResponse($this->subscribe($botId));
        self::assertSame($joinedBefore, $joined->payload->data[BotStatusBrowserData::DATA]);
        self::assertSame(StateBotAgentStatus::STATUS_JOINED, $joined->payload->data[BotStatusBrowserData::DATA][StateBotAgentStatus::status]);
        self::assertSame($botId, $joined->payload->data[BotStatusBrowserData::DATA][StateBotAgentStatus::botId]);
        self::assertSame($joinedBefore, Hilos::$rt->botAgentStatuses[(string)$botId]->toArray());

        $this->writeStatus($botId, StateBotAgentStatus::STATUS_LEFT);
        $leftBefore = Hilos::$rt->botAgentStatuses[(string)$botId]->toArray();
        $left = $this->pageResponse($this->subscribe($botId));
        self::assertSame($leftBefore, $left->payload->data[BotStatusBrowserData::DATA]);
        self::assertSame(StateBotAgentStatus::STATUS_LEFT, $left->payload->data[BotStatusBrowserData::DATA][StateBotAgentStatus::status]);
        self::assertSame($botId, $left->payload->data[BotStatusBrowserData::DATA][StateBotAgentStatus::botId]);
        self::assertSame($leftBefore, Hilos::$rt->botAgentStatuses[(string)$botId]->toArray());
        self::assertSame($otherBefore, Hilos::$rt->botAgentStatuses[(string)$otherBotId]->toArray());
    }

    public function testRenamingAndDeactivatingTheOpenBotReachesTheCardAsABotProfileDelta(): void
    {
        $botId = $this->createBot('Before rename', true);
        $this->pageResponse($this->subscribe($botId));

        Hilos::$db->bots[$botId]->actions->update(name: 'After rename', active: false);
        $delta = $this->pageResponse($this->flushBotSync($botId));

        self::assertSame($this->profileItemsOf($botId), $this->profileItems($delta));
        $profile = $this->profileItems($delta)[0][PagePayload::slots][ChatDbContext::bots];
        self::assertSame('After rename', $profile[Bot::name]);
        self::assertFalse($profile[Bot::active]);
    }

    public function testClearingTheOpenBotsTextsSendsEveryClearedKeyExplicitly(): void
    {
        $botId = $this->createBot('Cleared bot', true);
        $this->pageResponse($this->subscribe($botId));

        Hilos::$db->bots[$botId]->actions->update(description: '', style: '', topics: '', personality: '');
        $delta = $this->pageResponse($this->flushBotSync($botId));

        self::assertSame($this->profileItemsOf($botId), $this->profileItems($delta));
        $profile = $this->profileItems($delta)[0][PagePayload::slots][ChatDbContext::bots];
        foreach ([Bot::description, Bot::style, Bot::topics, Bot::personality] as $cleared) {
            self::assertArrayHasKey($cleared, $profile);
            self::assertSame('', $profile[$cleared]);
        }
        self::assertSame('Cleared bot', $profile[Bot::name]);
        self::assertTrue($profile[Bot::active]);
    }

    public function testAnotherBotsChangeDoesNotOpenItsProfileOnTheCard(): void
    {
        $botId = $this->createBot('Open bot', true);
        $otherBotId = $this->createBot('Other bot', true);
        $this->pageResponse($this->subscribe($botId));

        Hilos::$db->bots[$otherBotId]->actions->update(name: 'Other renamed', active: false);
        $signals = $this->flushBotSync($otherBotId);

        foreach ($signals as $signal) {
            $frame = json_encode($signal->data->toArray(), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('Other renamed', $frame);
            self::assertStringNotContainsString('Other bot', $frame);
            if ($signal->signalName->getName() !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
            $payload = $signal->data->data->payload;
            self::assertSame([], $payload->entities);
            self::assertSame([], $payload->data);
            foreach ($payload->lists as $list) {
                foreach ($list[PagePayload::items] ?? [] as $item) {
                    self::assertNotSame($otherBotId, $item[PagePayload::itemKey]);
                    self::assertNotSame($otherBotId, $item[PagePayload::slots][ChatDbContext::bots][Bot::id]);
                }
                if (array_key_exists(PagePayload::deleted, $list)) {
                    self::assertSame([$otherBotId], $list[PagePayload::deleted]);
                }
            }
        }
    }

    public function testMissingAndInvalidIdsAre400AndAnUnknownIdIs404(): void
    {
        $missing = $this->refusal($this->subscribeRaw([]));
        self::assertSame(HttpConstants::HTTP_BAD_REQUEST, $missing->httpCode);
        self::assertSame(BotPage::PAGE, $missing->page);

        $invalid = $this->refusal($this->subscribeRaw([BotPageSubscribeParams::BOT_ID => '0']));
        self::assertSame(HttpConstants::HTTP_BAD_REQUEST, $invalid->httpCode);

        $malformed = $this->refusal($this->subscribeRaw([BotPageSubscribeParams::BOT_ID => 'abc']));
        self::assertSame(HttpConstants::HTTP_BAD_REQUEST, $malformed->httpCode);

        $goneId = $this->createBot('Gone bot', true);
        Hilos::$db->bots[$goneId]->actions->delete();
        $this->botIds = array_values(array_diff($this->botIds, [$goneId]));
        $unknown = $this->refusal($this->subscribeRaw([BotPageSubscribeParams::BOT_ID => (string)$goneId]));
        self::assertSame(HttpConstants::HTTP_NOT_FOUND, $unknown->httpCode);
        self::assertSame(BotPage::PAGE, $unknown->page);
    }

    public function testRtSourcesNameTheStatusWithoutReadsRt(): void
    {
        self::assertNotNull(Hilos::$browser);
        self::assertContains(
            ChatRtContext::botAgentStatuses,
            Hilos::$browser->rtSourceKeysOfPage(PageConstants::BOT),
        );
        self::assertNotContains(ChatRtContext::botAgentStatuses, BotPage::READS_RT);
    }

    private function holdConnections(): void
    {
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::CONNECTIONS_OWNER);
        $previous = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId(self::CONNECTIONS_OWNER);
        try {
            Hilos::$rt->connections[self::ACCEPT_KEY]?->actions->unregister();
            Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null);
        } finally {
            ExecutionContext::setCurrentAgentId($previous);
        }
    }

    private function releaseGuest(): void
    {
        $previous = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId(self::CONNECTIONS_OWNER);
        try {
            Hilos::$rt->connections[self::ACCEPT_KEY]?->actions->unregister();
        } finally {
            ExecutionContext::setCurrentAgentId($previous);
        }
    }

    /**
     * @param string $name Display name stored on the profile
     * @param bool $active Whether the bot is active
     * @return int Created bot id
     */
    private function createBot(string $name, bool $active): int
    {
        $bot = Hilos::$db->bots->actions->create($name, 'Described for the card', 'plain', 'testing', 'patient', $active);
        self::assertIsInt($bot->id);
        $this->botIds[] = $bot->id;

        return $bot->id;
    }

    /**
     * @param string $name Display name, the only profile field it is given
     * @return int Created inactive bot id, its description, style, topics, and personality never given
     */
    private function createBareBot(string $name): int
    {
        $bot = Hilos::$db->bots->actions->create($name, active: false);
        self::assertIsInt($bot->id);
        $this->botIds[] = $bot->id;

        return $bot->id;
    }

    /**
     * @param int $botId Bot the row belongs to
     * @param string $status Lifecycle marker
     */
    private function writeStatus(int $botId, string $status): void
    {
        $ownerId = 'bot:' . $botId;
        RtTruthSourceRegistry::register(
            ChatRtContext::botAgentStatuses,
            TruthSourceKeys::listed((string)$botId),
            $ownerId,
        );
        $previous = ExecutionContext::currentAgentId();
        ExecutionContext::setCurrentAgentId($ownerId);
        try {
            $statusRow = Hilos::$rt->botAgentStatuses->actions->ensure($botId);
            if ($status === StateBotAgentStatus::STATUS_JOINED) {
                $statusRow->actions->markJoined();
            } else {
                $statusRow->actions->markLeft();
            }
        } finally {
            RtTruthSourceRegistry::unregisterAgent($ownerId);
            ExecutionContext::setCurrentAgentId($previous);
        }
    }

    /**
     * @param int $botId Bot whose card is opened
     * @return list<SignalDTO> Signals the subscribe queued
     */
    private function subscribe(int $botId): array
    {
        return $this->subscribeRaw([BotPageSubscribeParams::BOT_ID => (string)$botId]);
    }

    /**
     * @param array<string, string> $params Route params of the subscribe frame
     * @return list<SignalDTO> Signals the subscribe queued
     */
    private function subscribeRaw(array $params): array
    {
        $this->takeQueuedSignals();
        $subscription = new WebSocketPageSubscribeSignalDTO(self::ACCEPT_KEY, BotPage::PAGE, $params);
        Hilos::$sr->subscribeToPage(BotPage::PAGE, $subscription);
        $this->router()->dispatchPageSubscribe($subscription, SignalSource::WEBSOCKET, BotPage::PAGE);

        return $this->takeQueuedSignals();
    }

    /**
     * Takes the DB sync the bot's update queued and passes it through the browser the way the
     * daemon does, so the open card receives whatever the browser fans out for it.
     *
     * @param int $botId Bot whose update was just written
     * @return list<SignalDTO> Signals the browser flush queued
     */
    private function flushBotSync(int $botId): array
    {
        $sync = null;
        foreach ($this->takeQueuedSignals() as $signal) {
            if (
                $signal->data instanceof DbSyncUpdatedSignalData
                && $signal->data->collectionKey === ChatDbContext::bots
                && $signal->data->idString === (string)$botId
            ) {
                $sync = $signal->data;
            }
        }
        self::assertInstanceOf(DbSyncUpdatedSignalData::class, $sync);

        $browser = Hilos::$browser ?? self::fail('The browser was not initialized');
        $browser->record(SourceChange::dbUpdated(
            $sync->collectionKey,
            $sync->idString,
            $sync->row,
            previous: $sync->previous,
        ));
        $browser->flushToSignalRouter();

        return $this->takeQueuedSignals();
    }

    /**
     * @return PageSignalRouter Router serving the demo's pages from the library
     */
    private function router(): PageSignalRouter
    {
        $library = $this->library ?? self::fail('The library agent was not started');

        return new PageSignalRouter(new HilosPageFactory($library, Hilos::class), new ActionRouteConfig());
    }

    /** @return list<SignalDTO> Signals taken off the queue, in delivery order */
    private function takeQueuedSignals(): array
    {
        $signals = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            $signals[] = $signal;
        }

        return $signals;
    }

    /**
     * @param list<SignalDTO> $signals Signals one subscribe queued
     * @return PageResponseSignalData The one page response among them
     */
    private function pageResponse(array $signals): PageResponseSignalData
    {
        $data = $this->pageResponseSignal($signals)->data;
        self::assertInstanceOf(WebSocketSignalData::class, $data);
        self::assertInstanceOf(PageResponseSignalData::class, $data->data);

        return $data->data;
    }

    /**
     * @param list<SignalDTO> $signals Signals one subscribe queued
     * @return SignalDTO The one page response among them, as the server queued it for the socket
     */
    private function pageResponseSignal(array $signals): SignalDTO
    {
        $response = null;
        foreach ($signals as $signal) {
            $name = $signal->signalName->getName();
            self::assertNotSame(ChatSignalConstants::BOT_AGENT_START, $name);
            self::assertNotSame(SignalConstants::SUBSCRIPTION_PAGE_ERROR, $name);
            if ($name !== SignalTypeConstants::PAGE_RESPONSE) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
            self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
            self::assertSame(BotPage::PAGE, $signal->data->data->pageKey);
            self::assertNull($response);
            $response = $signal;
        }
        self::assertInstanceOf(SignalDTO::class, $response);

        return $response;
    }

    /**
     * @param list<SignalDTO> $signals Signals one subscribe queued
     * @return PageSubscriptionErrorSignalData The refusal, with no page response beside it
     */
    private function refusal(array $signals): PageSubscriptionErrorSignalData
    {
        $error = null;
        foreach ($signals as $signal) {
            $name = $signal->signalName->getName();
            self::assertNotSame(SignalTypeConstants::PAGE_RESPONSE, $name);
            if ($name !== SignalConstants::SUBSCRIPTION_PAGE_ERROR) {
                continue;
            }
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $signal->data->data);
            self::assertNull($error);
            $error = $signal->data->data;
        }
        self::assertInstanceOf(PageSubscriptionErrorSignalData::class, $error);

        return $error;
    }

    /**
     * @param PageResponseSignalData $response The one page response of a subscribe
     * @return list<array<string, mixed>> Items of the `botProfile` list it carries
     */
    private function profileItems(PageResponseSignalData $response): array
    {
        return $response->payload->lists[BotProfileBrowserList::LIST][PagePayload::items];
    }

    /**
     * @param int $botId Bot whose profile the card carries
     * @return list<array<string, mixed>> The one `botProfile` item the card expects, keyed by that bot
     */
    private function profileItemsOf(int $botId): array
    {
        return [[
            PagePayload::itemKey => $botId,
            PagePayload::slots => [ChatDbContext::bots => $this->profileOf($botId)],
        ]];
    }

    /**
     * @param int $botId Bot whose profile the card carries
     * @return array<string, mixed> Profile fields of the page entity slot
     */
    private function profileOf(int $botId): array
    {
        self::assertArrayHasKey($botId, Hilos::$db->bots);
        $bot = Hilos::$db->bots[$botId];

        return [
            Bot::id => $bot->id,
            Bot::name => $bot->name,
            Bot::description => $bot->description,
            Bot::style => $bot->style,
            Bot::topics => $bot->topics,
            Bot::personality => $bot->personality,
            Bot::active => $bot->active,
        ];
    }
}

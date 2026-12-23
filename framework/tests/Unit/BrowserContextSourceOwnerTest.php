<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Browser\Config\BrowserListConfigKey;
use Hilos\Core\Browser\Config\BrowserListFieldKey;
use Hilos\Core\Browser\Config\BrowserPageBindings;
use Hilos\Core\Browser\Config\BrowserPageConfig;
use Hilos\Core\Browser\Config\BrowserSourceConfig;
use Hilos\Core\Browser\Config\BrowserSourceKey;
use Hilos\Core\Browser\Config\BrowserSourceType;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Browser\Context\BrowserSourceOwner;
use Hilos\Core\Browser\Context\BrowserSourceOwnerLocator;
use Hilos\Core\Daemon\ContainedFailure;
use Hilos\Core\Exception\LogicException;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageResender;
use Hilos\Core\Page\PageResendOutcome;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\PageSubscription;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Entity\Collection\EntityCollection;
use Hilos\Database\Entity\Item\Entity;
use Hilos\Database\Object\Item\Object_;
use Hilos\Database\Object\Objects;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Database\View\Item\DbItem;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use PHPUnit\Framework\TestCase;

/**
 * The agent serving a page is asked for its own source rows before the database is (HIL-2699).
 *
 * The list is the shape of a person's page: an anchor row for each device, the person joined to it by the
 * person's own key, and the person's sign-in keys joined by a foreign key. Devices 1 and 2 are Ada's (5),
 * device 3 is Grace's (6). Every case starts from a worker holding none of the rows, so a read of a
 * collection reaches the fake table and is counted there; what an owner hands over is worded differently
 * from what the table holds, so a row says where it came from.
 */
final class BrowserContextSourceOwnerTest extends TestCase
{
    /** @var string Connection of the tab most cases look at */
    private const string TAB = 'ak-tab';

    /** @var string Connection of a second tab */
    private const string OTHER_TAB = 'ak-other-tab';

    /** @var string Agent type the subscription mirror names */
    private const string AGENT_TYPE = 'source_owner_agent';

    /** @var array<string, mixed> Ada as the table holds her */
    private const array ADA_OF_THE_TABLE = ['id' => 5, 'name' => 'Ada'];

    /** @var array<string, mixed> Ada as her owner holds her */
    private const array ADA_OF_THE_OWNER = ['id' => 5, 'name' => 'Ada, held'];

    /** @var list<array<string, mixed>> Ada's active keys as the table holds them */
    private const array KEYS_OF_THE_TABLE = [['id' => 50, 'label' => 'phone']];

    /** @var list<array<string, mixed>> Ada's active keys as her owner holds them */
    private const array KEYS_OF_THE_OWNER = [['id' => 50, 'label' => 'phone, held']];

    private SourceOwnerBrowserContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        SourceOwnerDeviceEntity::reset([
            ['id' => 1, 'person_id' => 5],
            ['id' => 2, 'person_id' => 5],
        ]);
        SourceOwnerPersonEntity::reset([
            ['id' => 5, 'name' => 'Ada'],
            ['id' => 6, 'name' => 'Grace'],
        ]);
        SourceOwnerKeyEntity::reset([
            ['id' => 50, 'person_id' => 5, 'label' => 'phone', 'active' => 1],
            ['id' => 51, 'person_id' => 5, 'label' => 'lost phone', 'active' => 0],
            ['id' => 60, 'person_id' => 6, 'label' => 'tablet', 'active' => 1],
        ]);

        Hilos::$sr = new SignalRouter();
        Hilos::$db = new SourceOwnerDbContext();
        Hilos::$db->configure();
        foreach (SourceOwnerDbContext::ALL as $collectionKey) {
            SourceInterestRegistry::register(SourceChange::KIND_DB, $collectionKey, SourceConsumer::feature($collectionKey));
        }
        $this->context = new SourceOwnerBrowserContext();
    }

    protected function tearDown(): void
    {
        foreach (SourceOwnerDbContext::ALL as $collectionKey) {
            SourceInterestRegistry::releaseConsumer(SourceConsumer::feature($collectionKey));
        }
        Hilos::$sr = null;
        Hilos::$db = null;
        Hilos::resetBrowser();
        parent::tearDown();
    }

    /**
     * What the owner answers for comes from the owner, and neither the key read nor the column query is made.
     *
     * @throws HilosException When the snapshot refuses the subscription
     */
    public function testRowsTheOwnerAnswersForAreItsOwnAndTheTablesAreNotRead(): void
    {
        $owner = $this->ownerOfAda();

        $slots = $this->snapshotSlots($owner);

        self::assertSame([1, 2], array_keys($slots));
        foreach ($slots as $device) {
            self::assertSame(self::ADA_OF_THE_OWNER, $device[SourceOwnerDbContext::people]);
            self::assertSame(self::KEYS_OF_THE_OWNER, $device[SourceOwnerDbContext::keys]);
        }
        self::assertSame(0, SourceOwnerPersonEntity::readCount());
        self::assertSame(0, SourceOwnerKeyEntity::readCount());
        self::assertSame(
            ['sourceOwnerDevices.id=1', 'sourceOwnerPeople.id=5', 'sourceOwnerKeys.personId=5'],
            array_slice($owner->questions, 0, 3),
        );
    }

    /**
     * A set the owner does not answer for is read from the collections beside the sets it does answer for.
     *
     * @throws HilosException When the snapshot refuses the subscription
     */
    public function testRowsTheOwnerDoesNotAnswerForAreReadAsBefore(): void
    {
        SourceOwnerDeviceEntity::reset([['id' => 1, 'person_id' => 5], ['id' => 3, 'person_id' => 6]]);
        $owner = $this->ownerOfAda();

        $slots = $this->snapshotSlots($owner);

        self::assertSame(self::ADA_OF_THE_OWNER, $slots[1][SourceOwnerDbContext::people]);
        self::assertSame(['id' => 6, 'name' => 'Grace'], $slots[3][SourceOwnerDbContext::people]);
        self::assertSame([['id' => 60, 'label' => 'tablet']], $slots[3][SourceOwnerDbContext::keys]);
        self::assertContains('sourceOwnerPeople.id=6', $owner->questions);
        self::assertContains('sourceOwnerKeys.personId=6', $owner->questions);
        self::assertSame(1, SourceOwnerPersonEntity::readCount());
        self::assertSame(1, SourceOwnerKeyEntity::readCount());
    }

    /**
     * An empty list says the person has no such rows; the table, which has one, is not asked to correct it.
     *
     * @throws HilosException When the snapshot refuses the subscription
     */
    public function testAnEmptyListIsTheOwnersAnswer(): void
    {
        $owner = new SourceOwnerStub([SourceOwnerDbContext::keys => [5 => []]]);

        $slots = $this->snapshotSlots($owner);

        self::assertSame([], $slots[1][SourceOwnerDbContext::keys]);
        self::assertSame(0, SourceOwnerKeyEntity::readCount());
    }

    /**
     * WHERE and VIA are the declaration's, whoever hands the rows over: a key switched off and a key of
     * another person are left out of the owner's list as they are left out of the table's.
     *
     * @throws HilosException When the snapshot refuses the subscription
     */
    public function testTheDeclarationChoosesAmongTheOwnersRows(): void
    {
        $owner = new SourceOwnerStub([SourceOwnerDbContext::keys => [5 => [
            ['id' => 50, 'personId' => 5, 'label' => 'phone, held', 'active' => 1],
            ['id' => 51, 'personId' => 5, 'label' => 'lost phone, held', 'active' => 0],
            ['id' => 60, 'personId' => 6, 'label' => 'tablet, held', 'active' => 1],
        ]]]);

        self::assertSame(self::KEYS_OF_THE_OWNER, $this->snapshotSlots($owner)[1][SourceOwnerDbContext::keys]);
    }

    /**
     * An owner that cannot vouch for its rows fails the answer, and nothing is read around it.
     *
     * @throws HilosException Whatever the snapshot raises beside the owner's own failure
     */
    public function testTheOwnersFailureLeavesTheSnapshotAndNothingIsRead(): void
    {
        $owner = $this->ownerOfAda();
        $owner->failure = new LogicException('the owner is not sure of its rows');

        try {
            $this->snapshotSlots($owner);
            self::fail('The failure of the owner must reach the page.');
        } catch (LogicException $failure) {
            self::assertSame($owner->failure, $failure);
        }

        self::assertSame(0, SourceOwnerPersonEntity::readCount());
        self::assertSame(0, SourceOwnerKeyEntity::readCount());
    }

    /**
     * The owner a page handed over answers for its snapshot alone: a live change that finds nobody reads the tables.
     *
     * @throws HilosException When the snapshot refuses the subscription
     */
    public function testTheOwnerIsNotKeptAfterTheSnapshot(): void
    {
        $this->subscribe(self::TAB, 'shared');
        $owner = $this->ownerOfAda();
        $this->snapshotSlots($owner);
        $asked = count($owner->questions);

        self::assertSame([], $this->changeAda());

        self::assertSame(self::ADA_OF_THE_TABLE, $this->drainSlots()[self::TAB][1][SourceOwnerDbContext::people]);
        self::assertCount($asked, $owner->questions);
    }

    /**
     * A snapshot its owner failed lets go of that owner too.
     *
     * @throws HilosException Whatever the snapshot raises beside the owner's own failure
     */
    public function testTheOwnerIsNotKeptAfterItsFailure(): void
    {
        $this->subscribe(self::TAB, 'shared');
        $owner = $this->ownerOfAda();
        $owner->failure = new LogicException('the owner is not sure of its rows');
        try {
            $this->snapshotSlots($owner);
            self::fail('The failure of the owner must reach the page.');
        } catch (LogicException $failure) {
            self::assertSame($owner->failure, $failure);
        }

        self::assertSame([], $this->changeAda());

        self::assertSame(self::KEYS_OF_THE_TABLE, $this->drainSlots()[self::TAB][1][SourceOwnerDbContext::keys]);
    }

    /**
     * A snapshot built for another tab while one is being built leaves the outer one its owner.
     *
     * @throws HilosException When a snapshot refuses the subscription
     */
    public function testASnapshotBuiltInsideAnotherKeepsTheOuterOwner(): void
    {
        $owner = $this->ownerOfAda();
        $inner = null;
        $owner->onQuestion = function () use ($owner, &$inner): void {
            $owner->onQuestion = null;
            $inner = $this->snapshotSlots(null, self::OTHER_TAB);
        };

        $slots = $this->snapshotSlots($owner);

        self::assertSame(self::ADA_OF_THE_TABLE, $inner[1][SourceOwnerDbContext::people]);
        self::assertSame(self::ADA_OF_THE_OWNER, $slots[1][SourceOwnerDbContext::people]);
        self::assertSame(self::KEYS_OF_THE_OWNER, $slots[2][SourceOwnerDbContext::keys]);
    }

    /**
     * On a live change each subscription is answered by the agent its own mirror names, or by the tables when nobody is found.
     *
     * @throws HilosException When the fan-out refuses the change
     */
    public function testALiveChangeTakesTheOwnerOfItsOwnSubscription(): void
    {
        $this->subscribe(self::TAB, '5');
        $this->subscribe(self::OTHER_TAB, 'shared');
        $locator = new SourceOwnerLocatorStub(['5' => $this->ownerOfAda()]);
        $this->context->bindSourceOwnerLocator($locator);

        self::assertSame([], $this->changeAda());

        $sent = $this->drainSlots();
        self::assertSame(self::KEYS_OF_THE_OWNER, $sent[self::TAB][1][SourceOwnerDbContext::keys]);
        self::assertSame(self::KEYS_OF_THE_TABLE, $sent[self::OTHER_TAB][1][SourceOwnerDbContext::keys]);
        self::assertSame(['5', 'shared'], $locator->asked);
    }

    /**
     * One delivery looks for the serving agent once, however many rows it builds; the next one looks anew and
     * does not take the word of an agent that has left since.
     *
     * @throws HilosException When the fan-out refuses the change
     */
    public function testALiveDeliveryLooksForTheOwnerOnceAndTheNextOneAnew(): void
    {
        $this->subscribe(self::TAB, '5');
        $locator = new SourceOwnerLocatorStub(['5' => $this->ownerOfAda()]);
        $this->context->bindSourceOwnerLocator($locator);

        self::assertSame([], $this->changeAda());

        $slots = $this->drainSlots()[self::TAB];
        self::assertSame([1, 2], array_keys($slots));
        self::assertSame(self::ADA_OF_THE_OWNER, $slots[2][SourceOwnerDbContext::people]);
        self::assertSame(['5'], $locator->asked);

        $locator->owners = [];
        self::assertSame([], $this->changeAda());

        self::assertSame(self::ADA_OF_THE_TABLE, $this->drainSlots()[self::TAB][2][SourceOwnerDbContext::people]);
        self::assertSame(['5', '5'], $locator->asked);
    }

    /**
     * That nobody was found is an answer as well: a page of an ordinary agent costs one search for a delivery, not one for a row.
     *
     * @throws HilosException When the fan-out refuses the change
     */
    public function testNobodyFoundIsRememberedForTheDelivery(): void
    {
        $this->subscribe(self::TAB, 'shared');
        $locator = new SourceOwnerLocatorStub([]);
        $this->context->bindSourceOwnerLocator($locator);

        self::assertSame([], $this->changeAda());

        self::assertSame([1, 2], array_keys($this->drainSlots()[self::TAB]));
        self::assertSame(['shared'], $locator->asked);
    }

    /**
     * On a live change the owner's failure fails its subscription, and the tables are not read in its place.
     *
     * @throws HilosException When the fan-out refuses the change
     */
    public function testTheOwnersFailureOnALiveChangeFailsTheSubscription(): void
    {
        $this->subscribe(self::TAB, '5');
        $owner = $this->ownerOfAda();
        $owner->failure = new LogicException('the owner is not sure of its rows');
        $this->context->bindSourceOwnerLocator(new SourceOwnerLocatorStub(['5' => $owner]));

        $contained = $this->changeAda();

        self::assertCount(1, $contained);
        self::assertSame($owner->failure, $contained[0]->failure);
        self::assertTrue(Hilos::$sr?->hasPageDeliveryFailure(self::TAB));
        self::assertSame(0, SourceOwnerPersonEntity::readCount());
        self::assertSame(0, SourceOwnerKeyEntity::readCount());
    }

    /**
     * A page sent again whole is built inside a live delivery and names its owner itself, so nobody is searched for.
     *
     * @throws HilosException When the snapshot refuses the subscription
     */
    public function testAPageSentAgainWholeKeepsTheOwnerItNames(): void
    {
        $this->subscribe(self::TAB, '5');
        $locator = new SourceOwnerLocatorStub([]);
        $this->context->bindSourceOwnerLocator($locator);
        $slots = [];
        $resender = $this->createStub(PageResender::class);
        $resender->method('resendPage')->willReturnCallback(function () use (&$slots): PageResendOutcome {
            self::assertNotNull($this->context->activePageFanOut(self::TAB));
            $slots = $this->snapshotSlots($this->ownerOfAda());

            return PageResendOutcome::Answered;
        });
        $this->context->bindPageResender($resender);

        $this->context->resendPageWhole(SourceOwnerBrowserContext::PAGE, self::TAB);

        self::assertSame(self::ADA_OF_THE_OWNER, $slots[1][SourceOwnerDbContext::people]);
        self::assertSame([], $locator->asked);
    }

    /** @return SourceOwnerStub Owner answering for Ada's row and Ada's keys, and for nothing else */
    private function ownerOfAda(): SourceOwnerStub
    {
        return new SourceOwnerStub([
            SourceOwnerDbContext::people => [5 => [self::ADA_OF_THE_OWNER]],
            SourceOwnerDbContext::keys => [5 => [
                ['id' => 50, 'personId' => 5, 'label' => 'phone, held', 'active' => 1],
            ]],
        ]);
    }

    /**
     * Opens the page on one connection and names the agent instance serving it in the subscription mirror.
     *
     * @param string $acceptKey Connection
     * @param string $agentIndex Instance the locator stub looks its owner up by
     */
    private function subscribe(string $acceptKey, string $agentIndex): void
    {
        Hilos::$sr?->subscribeToPage(
            SourceOwnerBrowserContext::PAGE,
            new WebSocketPageSubscribeSignalDTO($acceptKey, SourceOwnerBrowserContext::PAGE),
        );
        Hilos::$sr?->bindPageAgent($acceptKey, SourceOwnerBrowserContext::PAGE, self::AGENT_TYPE, $agentIndex);
    }

    /**
     * Records and flushes a change of Ada's row, which every device of hers is rebuilt by.
     *
     * @return list<ContainedFailure> Failures the flush contained
     */
    private function changeAda(): array
    {
        $this->context->record(SourceChange::dbUpdated(SourceOwnerDbContext::people, '5', ['name' => 'Ada']));

        return $this->context->flushToSignalRouter();
    }

    /**
     * Builds one snapshot and returns the fragments of each device by its id.
     *
     * @param ?BrowserSourceOwner $owner Owner the page hands over, or null for a page of an ordinary agent
     * @param string $acceptKey Connection the snapshot is for
     * @return array<int, array<string, mixed>> Fragments of each row by row key
     * @throws HilosException When the snapshot refuses the subscription
     */
    private function snapshotSlots(?BrowserSourceOwner $owner, string $acceptKey = self::TAB): array
    {
        $snapshot = $this->context->buildSubscribeSnapshot(
            SourceOwnerBrowserContext::PAGE,
            $acceptKey,
            new PageRouteParams([]),
            $owner,
        );

        return $this->slotsByRowKey($snapshot);
    }

    /**
     * Reads every page response the flush queued.
     *
     * @return array<string, array<int, array<string, mixed>>> Fragments of each row by row key, by addressee
     */
    private function drainSlots(): array
    {
        $sent = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            self::assertSame(SignalTypeConstants::PAGE_RESPONSE, $signal->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
            self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
            $sent[$signal->data->targetAcceptKey] = $this->slotsByRowKey($signal->data->data->payload);
        }

        return $sent;
    }

    /**
     * @param PagePayload $payload Browser part of an answer
     * @return array<int, array<string, mixed>> Fragments of each row of the one bound list, by row key
     */
    private function slotsByRowKey(PagePayload $payload): array
    {
        return array_column(
            $payload->toArray()[PagePayload::tables][SourceOwnerBrowserContext::BROWSER_KEY][PagePayload::rows],
            PagePayload::slots,
            PagePayload::rowKey,
        );
    }
}

/** Owner answering out of the sets it was given, and noting every question. */
final class SourceOwnerStub implements BrowserSourceOwner
{
    /** @var list<string> Questions in the order asked, as collection.column=value */
    public array $questions = [];

    /** Raised in place of an answer for a set this owner holds. */
    public ?HilosException $failure = null;

    /** @var ?Closure(): void Run on every question ahead of the answer */
    public ?Closure $onQuestion = null;

    /**
     * @param array<string, array<int, list<array<string, mixed>>>> $sets Rows held, by collection key and join value
     */
    public function __construct(private readonly array $sets)
    {
    }

    /**
     * @param string $collectionKey Database collection the source names
     * @param string $joinColumn Column the source is joined by
     * @param int|string $joinValue Value the column must hold
     * @return ?list<array<string, mixed>> Rows held for that value, or null when the set is not this owner's
     * @throws HilosException The failure the case set, for a set this owner holds
     */
    public function ownedSourceItems(string $collectionKey, string $joinColumn, int|string $joinValue): ?array
    {
        $this->questions[] = "{$collectionKey}.{$joinColumn}={$joinValue}";
        if ($this->onQuestion !== null) {
            ($this->onQuestion)();
        }
        $rows = $this->sets[$collectionKey][$joinValue] ?? null;
        if ($rows !== null && $this->failure !== null) {
            throw $this->failure;
        }

        return $rows;
    }
}

/** Locator finding an owner by the instance the subscription mirror names, and noting every search. */
final class SourceOwnerLocatorStub implements BrowserSourceOwnerLocator
{
    /** @var list<?string> Agent index of each subscription asked about, in order */
    public array $asked = [];

    /**
     * @param array<string, BrowserSourceOwner> $owners Owners running here, by agent index
     */
    public function __construct(public array $owners)
    {
    }

    /**
     * @param PageSubscription $subscription Subscription whose rows are being built
     * @return ?BrowserSourceOwner Owner of that instance, or null when none runs here
     */
    public function sourceOwnerServing(PageSubscription $subscription): ?BrowserSourceOwner
    {
        $this->asked[] = $subscription->agentIndex;

        return $this->owners[$subscription->agentIndex] ?? null;
    }
}

/** One page with one list: a device, the person it belongs to, and that person's active keys. */
final class SourceOwnerBrowserContext extends BrowserContext
{
    public const string PAGE = 'source_owner_page';
    public const string BROWSER_KEY = 'sourceOwnerList';

    /**
     * @param string $page Page name from the subscription mirror
     * @return ?BrowserPageConfig Guard-less page metadata, or null for any other page
     */
    protected function resolveBrowserPageConfig(string $page): ?BrowserPageConfig
    {
        return $page === self::PAGE ? BrowserPageConfig::fromArray([BrowserConfigKey::SIGNAL => 'source_owner_signal']) : null;
    }

    /**
     * @param string $page Page name from the subscription mirror
     * @return BrowserPageBindings The one list, or none for any other page
     */
    protected function resolveBrowserPageBindings(string $page): BrowserPageBindings
    {
        return $page === self::PAGE ? BrowserPageBindings::fromArray([self::BROWSER_KEY => []]) : BrowserPageBindings::empty();
    }

    /**
     * @param string $browserKey Browser list key
     * @return ?BrowserSourceConfig The declared list, or null when unknown
     */
    protected function resolveBrowserOnlyConfig(string $browserKey): ?BrowserSourceConfig
    {
        if ($browserKey !== self::BROWSER_KEY) {
            return null;
        }

        return BrowserSourceConfig::fromArray([BrowserListConfigKey::ITEMS => [
            [
                BrowserListFieldKey::SOURCE => $this->source(SourceOwnerDbContext::devices),
                BrowserListFieldKey::ITEM_KEY => 'id',
                BrowserListFieldKey::FIELDS => ['id', 'personId'],
            ],
            [
                BrowserListFieldKey::SOURCE => $this->source(SourceOwnerDbContext::people),
                BrowserListFieldKey::VIA => ['id' => 'personId'],
                BrowserListFieldKey::FIELDS => ['id', 'name'],
            ],
            [
                BrowserListFieldKey::SOURCE => $this->source(SourceOwnerDbContext::keys),
                BrowserListFieldKey::MANY => true,
                BrowserListFieldKey::VIA => ['personId' => 'personId'],
                BrowserListFieldKey::WHERE => ['active' => 1],
                BrowserListFieldKey::FIELDS => ['id', 'label'],
            ],
        ]]);
    }

    /**
     * @param string $collectionKey Database collection the row draws from
     * @return array<string, string> One source declaration
     */
    private function source(string $collectionKey): array
    {
        return [BrowserSourceKey::TYPE => BrowserSourceType::DB, BrowserSourceKey::KEY => $collectionKey];
    }
}

/** Database context mounting the fixture tables key-lazy, so every read of a row not held asks the table. */
final class SourceOwnerDbContext extends HilosDbContext
{
    public const string devices = 'sourceOwnerDevices';
    public const string people = 'sourceOwnerPeople';
    public const string keys = 'sourceOwnerKeys';

    /** @var list<string> Every collection of the fixture */
    public const array ALL = [self::devices, self::people, self::keys];

    public function configure(): void
    {
        $this->_objectCollections[self::devices] = SourceOwnerDeviceObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $this->_objectCollections[self::people] = SourceOwnerPersonObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $this->_objectCollections[self::keys] = SourceOwnerKeyObjects::initDB(Objects::LAZY_STRATEGY_KEY);
        $this->setRepresent(self::devices, SourceOwnerDeviceCollection::class);
        $this->setRepresent(self::people, SourceOwnerPersonCollection::class);
        $this->setRepresent(self::keys, SourceOwnerKeyCollection::class);
    }
}

/**
 * Entity fixture answering out of an in-test table and counting every read of it, by key and by column alike.
 *
 * The filter forms it understands are the ones the code under test builds: none (the snapshot's page
 * query), one column equal to one value, and a column in a list of values. Values compare as text, as
 * SQL compares a key carried as a string with an integer column.
 */
abstract class SourceOwnerEntity extends Entity
{
    /** @var array<string, list<array<string, mixed>>> Rows the fake tables hold, by entity class */
    private static array $tableRows = [];

    /** @var array<string, int> How many times each fake table was read, by entity class */
    private static array $readCounts = [];

    /**
     * @param list<array<string, mixed>> $rows Rows the fake table holds from now on
     */
    public static function reset(array $rows): void
    {
        self::$tableRows[static::class] = $rows;
        self::$readCounts[static::class] = 0;
    }

    /** @return int How many times the fake table was read since the reset */
    public static function readCount(): int
    {
        return self::$readCounts[static::class];
    }

    /**
     * @param array<string, mixed>|string $filters Column => value pairs, or a column IN clause
     * @param array<int, mixed>|string $filtersParam Values bound to the IN clause
     * @param array<string, string>|string $orderBy Unused; the fake table has one order
     * @param int $limit Unused; the fake table answers whole
     * @param int $offset Unused; the fake table answers whole
     * @return EntityCollection Matching entities keyed by primary key
     */
    public static function get(
        array|string $filters = [],
        array|string $filtersParam = [],
        array|string $orderBy = [],
        int $limit = TableConstants::NO_LIMIT,
        int $offset = 0,
    ): EntityCollection {
        self::$readCounts[static::class]++;

        return static::matching($filters, $filtersParam);
    }

    /**
     * @param mixed $id Primary key value
     * @return ?static Entity carrying that key, or null when the fake table has no such row
     */
    public static function getById(mixed $id): ?static
    {
        self::$readCounts[static::class]++;

        return static::matching([static::_primary => $id], [])->first();
    }

    /**
     * @param array<string, mixed>|string $filters Column => value pairs, or a column IN clause
     * @param array<int, mixed>|string $filtersParam Values bound to the IN clause
     * @return int How many rows match
     */
    public static function count(array|string $filters = [], array|string $filtersParam = []): int
    {
        return static::matching($filters, $filtersParam)->count();
    }

    /**
     * @param array<string, mixed>|string $filters Column => value pairs, or a column IN clause
     * @param array<int, mixed>|string $filtersParam Values bound to the IN clause
     * @return EntityCollection Matching entities keyed by primary key
     */
    private static function matching(array|string $filters, array|string $filtersParam): EntityCollection
    {
        $column = null;
        $wanted = [];
        if (is_array($filters) && $filters !== []) {
            $column = (string) array_key_first($filters);
            $wanted = array_values($filters);
        } elseif (is_string($filters) && $filters !== '') {
            $column = trim(substr($filters, 0, (int) strpos($filters, ' ')), '`');
            $wanted = is_array($filtersParam) ? array_values($filtersParam) : [];
        }
        $wanted = array_map(static fn(mixed $value): string => (string) $value, $wanted);

        $collection = EntityCollection::empty();
        foreach (self::$tableRows[static::class] as $row) {
            if ($column !== null && !in_array((string) $row[$column], $wanted, true)) {
                continue;
            }
            $entity = new static();
            foreach (static::_columns as $columnName) {
                $entity->{$columnName} = $row[$columnName];
            }
            $entity->flushRelated();
            $collection->add($entity, (string) $row[static::_primary]);
        }

        return $collection;
    }
}

final class SourceOwnerDeviceEntity extends SourceOwnerEntity
{
    public const string _table = 'source_owner_device';
    public const string _primary = 'id';
    public const array _columns = ['id', 'person_id'];
    public const array _types = ['id' => 'integer', 'person_id' => 'integer'];

    public ?int $id = null;
    public ?int $person_id = null;
}

final class SourceOwnerPersonEntity extends SourceOwnerEntity
{
    public const string _table = 'source_owner_person';
    public const string _primary = 'id';
    public const array _columns = ['id', 'name'];
    public const array _types = ['id' => 'integer', 'name' => 'string'];

    public ?int $id = null;
    public ?string $name = null;
}

final class SourceOwnerKeyEntity extends SourceOwnerEntity
{
    public const string _table = 'source_owner_key';
    public const string _primary = 'id';
    public const array _columns = ['id', 'person_id', 'label', 'active'];
    public const array _types = ['id' => 'integer', 'person_id' => 'integer', 'label' => 'string', 'active' => 'integer'];

    public ?int $id = null;
    public ?int $person_id = null;
    public ?string $label = null;
    public ?int $active = null;
}

/** Object fixture reading the columns of its entity by their camelCase names. */
abstract class SourceOwnerObject extends Object_
{
    /**
     * @param string $property Property name: id, name, label, active or personId
     * @return mixed Property value
     * @throws HilosException When the property is no field of this fixture
     */
    public function __get(string $property): mixed
    {
        return match ($property) {
            'id', 'name', 'label', 'active' => $this->entity->{$property},
            'personId' => $this->entity->person_id,
            default => parent::__get($property),
        };
    }
}

final class SourceOwnerDeviceObject extends SourceOwnerObject
{
    public const string ENTITY_CLASS = SourceOwnerDeviceEntity::class;
}

final class SourceOwnerPersonObject extends SourceOwnerObject
{
    public const string ENTITY_CLASS = SourceOwnerPersonEntity::class;
}

final class SourceOwnerKeyObject extends SourceOwnerObject
{
    public const string ENTITY_CLASS = SourceOwnerKeyEntity::class;
}

final class SourceOwnerDeviceObjects extends Objects
{
    public const string OBJECT_CLASS = SourceOwnerDeviceObject::class;
    public const string COLLECTION_KEY = SourceOwnerDbContext::devices;
}

final class SourceOwnerPersonObjects extends Objects
{
    public const string OBJECT_CLASS = SourceOwnerPersonObject::class;
    public const string COLLECTION_KEY = SourceOwnerDbContext::people;
}

final class SourceOwnerKeyObjects extends Objects
{
    public const string OBJECT_CLASS = SourceOwnerKeyObject::class;
    public const string COLLECTION_KEY = SourceOwnerDbContext::keys;
}

final class SourceOwnerDeviceCollection extends DbCollection
{
    public const string DB_ITEM_CLASS = SourceOwnerItem::class;
    public const string OBJECT_COLLECTION_CLASS = SourceOwnerDeviceObjects::class;
}

final class SourceOwnerPersonCollection extends DbCollection
{
    public const string DB_ITEM_CLASS = SourceOwnerItem::class;
    public const string OBJECT_COLLECTION_CLASS = SourceOwnerPersonObjects::class;
}

final class SourceOwnerKeyCollection extends DbCollection
{
    public const string DB_ITEM_CLASS = SourceOwnerItem::class;
    public const string OBJECT_COLLECTION_CLASS = SourceOwnerKeyObjects::class;
}

/**
 * View item of every fixture table, reading its object's fields by name.
 *
 * @extends DbItem<SourceOwnerObject>
 */
final class SourceOwnerItem extends DbItem
{
    /**
     * @param string $name Property name: id, name, label, active or personId
     * @return mixed Property value
     * @throws HilosException Whatever the inherited getter raises
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'id', 'name', 'label', 'active', 'personId' => $this->_object->{$name},
            default => parent::__get($name),
        };
    }
}

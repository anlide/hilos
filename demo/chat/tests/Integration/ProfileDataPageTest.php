<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Agents\ChatAgent;
use Demo\Chat\Agents\Hilos\UserAgent;
use Demo\Chat\Agents\Hilos\UsersLibraryAgent;
use Demo\Chat\Hilos;
use Demo\Chat\Pages\Hilos\ProfileDataPage;
use Demo\Chat\Pages\Hilos\ProfilePage;
use Demo\Chat\Runtime\View\Context\ChatRtContext;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Group\GroupOperationDispatch;
use Hilos\Core\Page\DTO\PagePayload;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\DataExport\DataExportGroup;
use Hilos\DataExport\DataExportStateProjector;
use Hilos\Tests\Fixtures\GroupSocketFixture;
use Hilos\TruthSource\RtTruthSourceRegistry;

/** Only the Data section carries the person's own copy and joins its live group. */
final class ProfileDataPageTest extends IntegrationTestCase
{
    private const string ACCEPT_KEY = 'profile-data-test';
    private const string OWNER = 'profile-data-test-agent';
    /** 2026-09-27T10:00:00Z in epoch milliseconds, when both copies are ordered. */
    private const int ORDERED_AT = 1790503200000;
    /** 2026-09-27T10:01:00Z in epoch milliseconds, when the own copy is ready. */
    private const int FINISHED_AT = 1790503260000;
    /** 2026-10-04T10:01:00Z in epoch milliseconds, a week later, when it expires. */
    private const int EXPIRES_AT = 1791108060000;

    private ?SignalRouter $previousRouter;
    private ?string $exportMembership = null;

    /** @var list<int> People whose requests and rows belong to this case */
    private array $userIds = [];

    /** Claims the fixture's exports and connections and preserves the caller's router. */
    protected function setUp(): void
    {
        parent::setUp();
        RtTruthSourceRegistry::register(ChatRtContext::connections, TruthSourceKeys::all(), self::OWNER);
        TruthSourceRegistry::register(HilosDbContext::dataExports, TruthSourceKeys::all(), self::OWNER);
        $this->previousRouter = Hilos::$sr;
        Hilos::$sr = new SignalRouter();
    }

    /** Deletes even unfinished requests while this case owns them, then releases its runtime and router. */
    protected function tearDown(): void
    {
        try {
            foreach ($this->userIds as $userId) {
                Hilos::$db->dataExports->ofUser($userId)?->actions->delete();
                Hilos::$db->users[$userId]->actions->delete();
            }
        } finally {
            try {
                Hilos::$rt->connections[self::ACCEPT_KEY]?->actions->unregister();
            } finally {
                TruthSourceRegistry::unregisterAgent(self::OWNER);
                RtTruthSourceRegistry::unregisterAgent(self::OWNER);
                Hilos::$sr = $this->previousRouter;
                parent::tearDown();
            }
        }
    }

    /** Data exposes only the current person's request; Overview has no export source. */
    public function testOnlyDataCarriesAbsenceThenOwnCopyAndJoinsTheGroup(): void
    {
        $userId = (int)Hilos::$db->users->actions->createWithName('Data copy owner')->id;
        $this->userIds[] = $userId;
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, $userId);
        $foreignUserId = (int)Hilos::$db->users->actions->createWithName('Foreign copy owner')->id;
        $this->userIds[] = $foreignUserId;
        Hilos::$db->dataExports->actions->order($foreignUserId, self::ORDERED_AT);

        foreach ([ProfileDataPage::class, ProfilePage::class] as $pageClass) {
            $payload = $this->subscribe($pageClass);
            if ($pageClass === ProfilePage::class) {
                self::assertArrayNotHasKey(DataExportStateProjector::SECTION, $payload[PagePayload::data]);
                self::assertNull($this->exportMembership);
                continue;
            }
            self::assertArrayHasKey(DataExportStateProjector::SECTION, $payload[PagePayload::data]);
            self::assertNull($payload[PagePayload::data][DataExportStateProjector::SECTION]);
            self::assertSame(
                DataExportGroup::forUser($userId),
                $this->exportMembership,
            );
        }

        $export = Hilos::$db->dataExports->actions->order($userId, self::ORDERED_AT);
        $export->actions->finishReady('own.zip', 123, self::FINISHED_AT, self::EXPIRES_AT, 'UTC');
        foreach ([ProfileDataPage::class, ProfilePage::class] as $pageClass) {
            if ($pageClass === ProfilePage::class) {
                self::assertArrayNotHasKey(DataExportStateProjector::SECTION, $this->subscribe($pageClass)[PagePayload::data]);
                self::assertNull($this->exportMembership);
                continue;
            }
            self::assertSame(
                DataExportStateProjector::nodeFor($export),
                $this->subscribe($pageClass)[PagePayload::data][DataExportStateProjector::SECTION],
            );
        }
    }

    public function testAnonymousSubscriptionContributesNoPersonalSection(): void
    {
        Hilos::$rt->connections->actions->register(self::ACCEPT_KEY, null);
        foreach ([ProfileDataPage::class, ProfilePage::class] as $pageClass) {
            self::assertArrayNotHasKey(
                DataExportStateProjector::SECTION,
                $this->subscribe($pageClass)[PagePayload::data] ?? [],
            );
            self::assertNull($this->exportMembership);
        }
    }

    /**
     * @param class-string<ProfileDataPage|ProfilePage> $pageClass Page under test
     * @return array<string, mixed> The page's subscription payload
     */
    private function subscribe(string $pageClass): array
    {
        Hilos::$sr = new SignalRouter();
        $userId = Hilos::$rt->connections[self::ACCEPT_KEY]?->userId;
        $agent = match (true) {
            $pageClass !== ProfilePage::class => new ChatAgent(),
            $userId === null => new UsersLibraryAgent(),
            default => new UserAgent((string)$userId),
        };
        ExecutionContext::run(
            new ExecutionFrame(acceptKey: self::ACCEPT_KEY),
            static function () use ($pageClass, $agent): void {
                new $pageClass($agent)->onSubscribe(self::ACCEPT_KEY, new PageRouteParams([]));
            },
        );
        $payload = null;
        $socket = new GroupSocketFixture();
        $socket->open(self::ACCEPT_KEY);
        try {
            while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
                if ($signal instanceof GroupOperationDispatch) {
                    $socket->apply($signal);
                }
                if ($signal->signalName->getName() !== SignalTypeConstants::PAGE_RESPONSE) {
                    continue;
                }
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
                $response = $signal->data->data->toArray();
                self::assertSame($pageClass::PAGE, $response[PageResponseSignalData::page]);

                $payload = $response[PageResponseSignalData::payload] ?? [];
            }
            $this->exportMembership = $socket->router->groupSubscriptionName(self::ACCEPT_KEY, DataExportGroup::NAME);
        } finally {
            $socket->close();
        }
        self::assertNotNull($payload, 'The page sent no response');

        return $payload;
    }
}

<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Contacts\ContactsSettingsCatalog;
use Hilos\Core\Action\DTO\HandoverAnswerSignalData;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAccessLevel;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\Entity\Item\Setting as EntitySetting;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Settings\Library\DTO\SettingWriteSignalData;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Hilos;
use Hilos\Pages\Contacts\AbstractHilosContactsPage;
use Hilos\Pages\Contacts\DTO\HilosContactsIntroLineUpdateActionDTO;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Users\AccountStandingResolver;
use ReflectionProperty;

/** Exercises the production page and settings writer with real commits between queued editor requests. */
final class ContactsIntroLineUpdateIntegrationTest extends FrameworkIntegrationTestCase
{
    private const array TABLES = ['hilos_user', 'hilos_user_merge', 'hilos_account_deletion', EntitySetting::_table];
    private const string ADMIN_KEY = 'contacts-intro-admin';
    private const string OTHER_TAB_KEY = 'contacts-intro-other-tab';
    private const string SAVED_LINE = '  Reach our team here.  ';
    private const string ACTION = HilosSignalConstants::HILOS_CONTACTS_INTRO_LINE_UPDATE;

    private ?HilosDbContext $previousDb = null;
    private ?RtContext $previousRt = null;
    private ?SignalRouter $previousRouter = null;
    private ?SettingsAccessor $previousSettings = null;
    private ?BrowserContext $previousBrowser = null;
    private ?TableContext $previousTable = null;
    private string $previousApp = Hilos::class;
    private ?SettingsLibraryAgent $writer = null;
    private PageSignalRouter $pageRouter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousApp = Hilos::appClass();
        $this->previousDb = Hilos::$db;
        $this->previousRt = Hilos::$rt;
        $this->previousRouter = Hilos::$sr;
        $this->previousSettings = Hilos::$setting;
        $this->previousBrowser = Hilos::$browser;
        $this->previousTable = Hilos::$table;
        foreach (array_reverse(self::TABLES) as $table) {
            $this->applyStub($table, '_down');
        }
        foreach (self::TABLES as $table) {
            $this->applyStub($table, '');
        }
        Database::sqlRun("INSERT INTO hilos_user (id, name, admin) VALUES (7, 'Admin', 1), (5, 'Member', 0)");
        Schema::reset();
        Schema::initialize();
        AccountStandingResolver::forgetAll();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, ContactsIntroLineUpdateHilos::class);
        Hilos::$rt = null;
        Hilos::$db = new class extends HilosDbContext {
        };
        Hilos::$db->configure();
        Hilos::$setting = new SettingsAccessor(ContactsSettingsCatalog::class);
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
            }
        };
        Hilos::$table->configure();
        Hilos::$sr = new class extends SignalRouter {
            protected function hilosClass(): string
            {
                return ContactsIntroLineUpdateHilos::class;
            }
        };
        ContactsIntroLineUpdateHilos::initBrowser(new ContactsIntroLineUpdateBrowser(7, true, false));
        $this->writer = new SettingsLibraryAgent();
        OwnershipDeclaration::claimAll($this->writer);
        $this->pageRouter = new PageSignalRouter(
            new HilosPageFactory(new ContactsIntroLineUpdatePageAgent(), ContactsIntroLineUpdateHilos::class),
            new ActionRouteConfig(ContactsIntroLineUpdateHilos::getPageActionRoutes()),
            new SignalRouteConfig(ContactsIntroLineUpdateHilos::getPageSignalRoutes()),
        );
    }

    protected function tearDown(): void
    {
        try {
            Database::handlerEnd();
            foreach (array_reverse(self::TABLES) as $table) {
                $this->applyStub($table, '_down');
            }
        } finally {
            if ($this->writer !== null) {
                TruthSourceRegistry::unregisterAgent($this->writer->getId());
                SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->writer->getId()));
            }
            AccountStandingResolver::forgetAll();
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
            Hilos::$db = $this->previousDb;
            Hilos::$rt = $this->previousRt;
            Hilos::$sr = $this->previousRouter;
            Hilos::$setting = $this->previousSettings;
            Hilos::$browser = $this->previousBrowser;
            Hilos::$table = $this->previousTable;
            parent::tearDown();
        }
    }

    public function testThePageCreatesAnOverrideFromTheDefaultAndClearsItWithCorrelatedReplies(): void
    {
        self::assertNull($this->persistedLine());
        $save = $this->forward(self::SAVED_LINE, ContactsSettingsCatalog::DEFAULT_INTRO_LINE, 'save');
        self::assertNull($this->persistedLine());
        $this->settle($save);
        self::assertSame(self::SAVED_LINE, $this->persistedLine());

        $this->settle($this->forward('', self::SAVED_LINE, 'clear'));
        self::assertSame('', $this->persistedLine());
        self::assertSame('', Hilos::$setting[ContactsSettingsCatalog::INTRO_LINE_KEY]->string());
    }

    public function testTheCatalogRuleRefusesMultilineTextAndKeepsTheSavedValue(): void
    {
        $this->settle($this->forward(self::SAVED_LINE, ContactsSettingsCatalog::DEFAULT_INTRO_LINE, 'save'));
        $this->settle(
            $this->forward("First line.\nSecond line.", self::SAVED_LINE, 'multiline'),
            'Intro line must be a single line without control characters.',
        );
        self::assertSame(self::SAVED_LINE, $this->persistedLine());
    }

    public function testTwoQueuedEditsFromTheSameEffectiveValueCannotOverwriteTheFirst(): void
    {
        foreach ([
            [ContactsSettingsCatalog::DEFAULT_INTRO_LINE, self::SAVED_LINE],
            [self::SAVED_LINE, 'Updated information.'],
        ] as [$expected, $firstValue]) {
            $first = $this->forward($firstValue, $expected, 'first');
            $second = $this->forward('Other information.', $expected, 'second', self::OTHER_TAB_KEY);
            $this->settle($first);
            self::assertSame($firstValue, $this->persistedLine());
            $this->settle($second, 'This setting changed. Review the current value and try again.');
            self::assertSame($firstValue, $this->persistedLine());
        }
    }

    public function testGuestMemberAndViewerReceiveARefusalWithoutAWriterRequest(): void
    {
        foreach ([
            [null, false, 'unauthorized'],
            [5, false, 'forbidden'],
            [5, true, 'view_mode'],
        ] as [$userId, $viewer, $errorCode]) {
            ContactsIntroLineUpdateHilos::initBrowser(new ContactsIntroLineUpdateBrowser($userId, false, $viewer));
            $this->dispatch(self::SAVED_LINE, ContactsSettingsCatalog::DEFAULT_INTRO_LINE, 'save', self::ADMIN_KEY);
            $frame = $this->takeOnlyFrame();
            self::assertSame(SignalConstants::ACTION_ERROR, $frame->signalName->getName());
            self::assertInstanceOf(WebSocketSignalData::class, $frame->data);
            self::assertSame(self::ADMIN_KEY, $frame->data->targetAcceptKey);
            self::assertInstanceOf(PageActionErrorSignalData::class, $frame->data->data);
            self::assertSame(self::ACTION, $frame->data->data->action);
            self::assertSame('save', $frame->data->data->requestId);
            self::assertSame($errorCode, $frame->data->data->errorCode);
        }
        self::assertNull($this->persistedLine());
    }

    private function dispatch(string $value, string $expected, string $requestId, string $acceptKey): void
    {
        ExecutionContext::run(
            new ExecutionFrame(agentId: HilosAgentType::HILOS_INDEX),
            fn () => $this->pageRouter->dispatchAction(
                new WebSocketActionSignalDTO($acceptKey, self::ACTION, [
                    HilosContactsIntroLineUpdateActionDTO::introLine => $value,
                    HilosContactsIntroLineUpdateActionDTO::expectedIntroLine => $expected,
                ], $requestId),
                SignalSource::WEBSOCKET,
            ),
        );
    }

    private function forward(string $value, string $expected, string $requestId, string $acceptKey = self::ADMIN_KEY): SignalDTO
    {
        $this->dispatch($value, $expected, $requestId, $acceptKey);
        $frame = SignalDTO::fromArray($this->takeOnlyFrame()->toArray());
        self::assertSame(HilosSignalConstants::HILOS_SETTING_WRITE, $frame->signalName->getName());
        $destinations = Hilos::$sr->getDestinations($frame);
        self::assertCount(1, $destinations);
        self::assertInstanceOf(AgentDestination::class, $destinations[0]);
        self::assertSame(SettingsLibraryAgent::AGENT_TYPE, $destinations[0]->agentType);
        self::assertNull($destinations[0]->agentIndex);
        self::assertInstanceOf(AgentSignalData::class, $frame->data);
        $ask = $frame->data->data;
        self::assertInstanceOf(SettingWriteSignalData::class, $ask);
        self::assertSame($acceptKey, $ask->acceptKey);
        self::assertSame($requestId, $ask->requestId);
        self::assertSame(self::ACTION, $ask->action);
        self::assertSame(ContactsSettingsCatalog::INTRO_LINE_KEY, $ask->key);
        self::assertSame($value, $ask->value);
        self::assertSame($expected, $ask->expectedString);

        return $frame;
    }

    private function settle(SignalDTO $frame, ?string $reason = null): void
    {
        $ask = $frame->data->data;
        ExecutionContext::run(new ExecutionFrame(agentId: $this->writer->getId()), fn () => $this->writer->onSignalAgent(
            $frame->data,
            HilosAgentType::HILOS_INDEX,
            HilosSignalConstants::HILOS_SETTING_WRITE,
        ));
        $done = SignalDTO::fromArray($this->takeOnlyFrame(allowDbSync: $reason === null)->toArray());
        self::assertSame(HilosSignalConstants::HILOS_CONTACTS_WRITE_DONE, $done->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $done->data);
        self::assertInstanceOf(HandoverAnswerSignalData::class, $done->data->data);
        self::assertSame($reason, $done->data->data->error);
        $this->pageRouter->dispatchAgentSignal($done->data, SettingsLibraryAgent::AGENT_TYPE, $done->signalName->getName());

        $reply = $this->takeOnlyFrame();
        self::assertInstanceOf(WebSocketSignalData::class, $reply->data);
        self::assertSame($ask->acceptKey, $reply->data->targetAcceptKey);
        self::assertSame($ask->requestId, $reply->data->data->requestId);
        self::assertSame(self::ACTION, $reply->data->data->action);
        if ($reason === null) {
            self::assertSame(SignalConstants::ACTION_SUCCESS, $reply->signalName->getName());
            self::assertInstanceOf(PageActionSuccessSignalData::class, $reply->data->data);
            self::assertSame('Intro line saved.', $reply->data->data->message);
        } else {
            self::assertSame(SignalConstants::ACTION_ERROR, $reply->signalName->getName());
            self::assertInstanceOf(PageActionErrorSignalData::class, $reply->data->data);
            self::assertSame($reason, $reply->data->data->reason);
        }
    }

    private function takeOnlyFrame(bool $allowDbSync = false): SignalDTO
    {
        $frames = [];
        while (($frame = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if ($allowDbSync && $frame->data instanceof DbSyncSignalDataInterface) {
                continue;
            }
            $frames[] = $frame;
        }
        self::assertCount(1, $frames, implode(', ', array_map(static fn (SignalDTO $frame) => $frame->signalName->getName(), $frames)));

        return $frames[0];
    }

    private function persistedLine(): ?string
    {
        $rows = Database::sql('SELECT `value` FROM hilos_setting WHERE `key` = ?', [ContactsSettingsCatalog::INTRO_LINE_KEY])->rows();

        return $rows[0]['value'] ?? null;
    }

    private function applyStub(string $table, string $suffix): void
    {
        Database::sqlRun(file_get_contents(dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql"));
    }
}

abstract class ContactsIntroLineUpdateHilos extends Hilos
{
    public const array AGENTS = [
        SettingsLibraryAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => SettingsLibraryAgent::class],
        ContactsIntroLineUpdatePageAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => ContactsIntroLineUpdatePageAgent::class],
    ];
    public const array PAGES = [ContactsIntroLineUpdatePage::PAGE => ContactsIntroLineUpdatePage::class];
    protected const string SETTINGS_CATALOG = ContactsSettingsCatalog::class;
}

final class ContactsIntroLineUpdatePage extends AbstractHilosContactsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

final class ContactsIntroLineUpdatePageAgent extends AbstractAgent
{
    public const string AGENT_TYPE = HilosAgentType::HILOS_INDEX;

    public function onStop(): void
    {
    }
}

final class ContactsIntroLineUpdateBrowser extends IdentityTestBrowser
{
    public function __construct(?int $userId, bool $admin, private readonly bool $viewer)
    {
        parent::__construct($userId, $admin);
    }

    public function isAdminViewModeViewer(PageAccessLevel $level, string $acceptKey): bool
    {
        return $this->viewer;
    }
}

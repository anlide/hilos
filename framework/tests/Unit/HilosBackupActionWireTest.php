<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Closure;
use Hilos\Backup\BackupConnectionMeta;
use Hilos\Backup\BackupMetadata;
use Hilos\Backup\BackupScope;
use Hilos\Backup\BackupStatus;
use Hilos\Constants\AppEnv;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosIndexAgent;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Catalog\CatalogProviderInterface;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\Table\TableConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Environment\EnvAccessor;
use Hilos\Environment\EnvCatalogConstants;
use Hilos\Environment\EnvCatalogStub;
use Hilos\Hilos;
use Hilos\Pages\Backup\AbstractHilosBackupPage;
use Hilos\Pages\Backup\DTO\BackupBulkDeleteActionDTO;
use Hilos\Pages\Backup\DTO\BackupCreateActionDTO;
use Hilos\Pages\Backup\DTO\BackupDeleteActionDTO;
use Hilos\Pages\Backup\DTO\BackupRestoreActionDTO;
use Hilos\Pages\Backup\DTO\BackupSetKeepActionDTO;
use Hilos\Runtime\State\Collection\BackupHistories as StateBackupHistories;
use Hilos\Runtime\State\Item\BackupHistory;
use Hilos\Runtime\State\Item\BackupRuntime as StateBackupRuntime;
use Hilos\Runtime\View\Collection\BackupHistories;
use Hilos\Runtime\View\Context\RtContext;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tables\Backup\HilosBackupHistoryTable;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\MaintenanceActionWireProof;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** Proves the real backup page's replies with an in-memory index and the storage agent at the handoff boundary. */
final class HilosBackupActionWireTest extends TestCase
{
    private const string ACCEPT_KEY = 'backup-browser';
    private const string ARCHIVE = 'backup-one';
    private const string SCHEMA_ARCHIVE = 'backup-schema';

    private ?BrowserContext $previousBrowser;
    private ?EnvAccessor $previousEnv;
    private ?RtContext $previousRuntime;
    private ?SignalRouter $previousSignals;
    private ?TableContext $previousTables;
    private AbstractHilosIndexAgent&MockObject $agent;
    private HilosPageFactory $factory;
    private BackupHistory $archive;

    /** Checks create acceptance and the refusal when backup storage is unconfigured. */
    public function testCreateWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/backup_create.json'),
            HilosSignalConstants::BACKUP_CREATE,
            BackupCreateActionDTO::class,
            [BackupCreateActionDTO::scope => 'full'],
            HilosSignalConstants::BACKUP_AGENT_CREATE,
            fn () => $this->configureEnv(backupDir: ''),
        );
    }

    /** Checks delete acceptance and the refusal while the target backup is being taken. */
    public function testDeleteWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/backup_delete.json'),
            HilosSignalConstants::BACKUP_DELETE,
            BackupDeleteActionDTO::class,
            [BackupDeleteActionDTO::backupId => self::ARCHIVE],
            HilosSignalConstants::BACKUP_AGENT_DELETE,
            static fn () => Hilos::$rt->mountFeatureItem(StateBackupRuntime::RT_ITEM, StateBackupRuntime::fromRow([
                StateBackupRuntime::running => true,
                StateBackupRuntime::currentBackupId => self::ARCHIVE,
                StateBackupRuntime::scope => BackupScope::FULL->value,
                StateBackupRuntime::startedAt => '2026-07-20T11:00:00Z',
            ])),
        );
    }

    /** Checks pinning a completed backup and the refusal for an unsuccessful backup. */
    public function testSetKeepWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/backup_set_keep.json'),
            HilosSignalConstants::BACKUP_SET_KEEP,
            BackupSetKeepActionDTO::class,
            [BackupSetKeepActionDTO::backupId => self::ARCHIVE, BackupSetKeepActionDTO::keep => true],
            HilosSignalConstants::BACKUP_AGENT_SET_KEEP,
            function (): void {
                $this->archive->status = BackupStatus::ERROR->value;
            },
        );
    }

    /** Checks restore acceptance and the production environment refusal. */
    public function testRestoreWireContract(): void
    {
        $this->proveAction(
            WireContract::read('action/backup_restore.json'),
            HilosSignalConstants::BACKUP_RESTORE,
            BackupRestoreActionDTO::class,
            [BackupRestoreActionDTO::backupId => self::ARCHIVE],
            HilosSignalConstants::BACKUP_AGENT_RESTORE,
            fn () => $this->configureEnv(appEnv: AppEnv::PROD),
        );
    }

    /** Checks both target shapes and a second request while the first run is open. */
    public function testBulkDeleteWireContract(): void
    {
        $action = HilosSignalConstants::BACKUP_BULK_DELETE;
        $rows = [
            TableConstants::PAYLOAD_KEY_TABLE_KEY => HilosBackupHistoryTable::TABLE,
            TableConstants::PAYLOAD_KEY_ROW_KEYS => [self::ARCHIVE, self::SCHEMA_ARCHIVE],
        ];
        $filter = [
            TableConstants::PAYLOAD_KEY_TABLE_KEY => HilosBackupHistoryTable::TABLE,
            SignalPayloadConstants::FIELD_FILTER => [
                HilosBackupHistoryTable::FILTER_SCOPE => BackupScope::FULL->value,
                HilosBackupHistoryTable::FILTER_TIME_ZONE => 'UTC',
            ],
        ];
        $this->agent->expects(self::never())->method('sendToAgent');

        WireContract::read('action/backup_bulk_delete.json')->prove([
            'request-rows' => fn (WireContractCase $case) => $this->request($case, $action, BackupBulkDeleteActionDTO::class, $rows),
            'request-filter' => fn (WireContractCase $case) => $this->request($case, $action, BackupBulkDeleteActionDTO::class, $filter),
            'reply-rows' => fn (WireContractCase $case) => $this->reply($case, $action, $rows),
            'reply-filter' => fn (WireContractCase $case) => $this->reply($case, $action, $filter),
            'refused' => function (WireContractCase $case) use ($action, $rows): void {
                $router = $this->router();
                $this->dispatch($router, $action, $rows);
                self::assertSame(SignalConstants::ACTION_SUCCESS, Hilos::$sr->getNextQueuedSignal()?->signalName->getName());

                $this->dispatch($router, $action, $rows, '2');
                MaintenanceActionWireProof::answer($case, self::ACCEPT_KEY);
            },
        ]);
    }

    /** Mounts the backup page, its table and a prepared runtime index. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousBrowser = Hilos::$browser;
        $this->previousEnv = Hilos::$env;
        $this->previousRuntime = Hilos::$rt;
        $this->previousSignals = Hilos::$sr;
        $this->previousTables = Hilos::$table;

        $browser = new IdentityTestBrowser(7, true);
        $browser->bindHilosFacade(BackupActionWireHilos::class);
        Hilos::$browser = $browser;
        Hilos::$sr = new SignalRouter();
        Hilos::$table = new class extends TableContext {
            /** Registers the table that the page starts the run over. */
            public function configure(): void
            {
                $this->register(HilosBackupHistoryTable::TABLE, new HilosBackupHistoryTable());
            }
        };
        Hilos::$table->configure();

        $this->archive = $this->history(self::ARCHIVE, BackupScope::FULL);
        $state = StateBackupHistories::init();
        $state->add($this->archive);
        $state->add($this->history(self::SCHEMA_ARCHIVE, BackupScope::SCHEMA_ONLY));
        Hilos::$rt = new class extends RtContext {
            /** The fixture mounts its runtime sources explicitly. */
            public function configure(): void
            {
            }
        };
        Hilos::$rt->mountFeatureCollection(BackupHistory::RT_COLLECTION, $state);
        Hilos::$rt->setRepresent(BackupHistory::RT_COLLECTION, BackupHistories::class);
        $this->configureEnv();

        $this->agent = $this->createMock(AbstractHilosIndexAgent::class);
        $this->agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_INDEX));
        $this->factory = new HilosPageFactory($this->agent, BackupActionWireHilos::class);
    }

    /** Restores the process facade bindings used by the next test. */
    protected function tearDown(): void
    {
        Hilos::$browser = $this->previousBrowser;
        Hilos::$env = $this->previousEnv;
        Hilos::$rt = $this->previousRuntime;
        Hilos::$sr = $this->previousSignals;
        Hilos::$table = $this->previousTables;

        parent::tearDown();
    }

    /**
     * Proves an individual action's request, its acceptance at handoff and a refusal the backup page judges.
     *
     * @param WireContract $contract Sample for the action
     * @param string $action Action declared by the backup page
     * @param class-string<ActionPayloadDTO> $payloadClass DTO registered for the action
     * @param array<string, mixed> $data Expected request data
     * @param string $handoff Signal the backup page sends to the storage owner
     * @param Closure(): void $prepareRefusal Fixture state that makes the page refuse the request
     */
    private function proveAction(
        WireContract $contract,
        string $action,
        string $payloadClass,
        array $data,
        string $handoff,
        Closure $prepareRefusal,
    ): void {
        $this->agent->expects(self::once())->method('sendToAgent')->with($handoff);
        $contract->prove([
            'request' => fn (WireContractCase $case) => $this->request($case, $action, $payloadClass, $data),
            'reply' => fn (WireContractCase $case) => $this->reply($case, $action, $data),
            'refused' => function (WireContractCase $case) use ($action, $data, $prepareRefusal): void {
                $prepareRefusal();
                $this->reply($case, $action, $data);
            },
        ]);
    }

    /**
     * @param WireContractCase $case Browser request sample
     * @param string $action Action declared by the backup page
     * @param class-string<ActionPayloadDTO> $payloadClass DTO registered for the action
     * @param array<string, mixed> $data Expected request data
     */
    private function request(WireContractCase $case, string $action, string $payloadClass, array $data): void
    {
        MaintenanceActionWireProof::request($case, $this->factory, self::ACCEPT_KEY, $action, $payloadClass, $data);
    }

    /**
     * @param WireContractCase $case Expected server frame
     * @param string $action Action declared by the backup page
     * @param array<string, mixed> $data Request data
     */
    private function reply(WireContractCase $case, string $action, array $data): void
    {
        $this->dispatch($this->router(), $action, $data);
        MaintenanceActionWireProof::answer($case, self::ACCEPT_KEY);
    }

    /**
     * @param PageSignalRouter $router Router serving the backup page
     * @param string $action Action declared by the backup page
     * @param array<string, mixed> $data Request data
     * @param string $requestId Correlation of the browser request
     */
    private function dispatch(
        PageSignalRouter $router,
        string $action,
        array $data,
        string $requestId = MaintenanceActionWireProof::REQUEST_ID,
    ): void {
        $router->dispatchAction(new WebSocketActionSignalDTO(self::ACCEPT_KEY, $action, $data, $requestId), SignalSource::WEBSOCKET);
    }

    /** @return PageSignalRouter Fresh router serving the real backup page and holding the bulk run */
    private function router(): PageSignalRouter
    {
        return new PageSignalRouter($this->factory, new ActionRouteConfig(BackupActionWireHilos::getPageActionRoutes()));
    }

    /**
     * @param string $backupDir Configured backup storage root
     * @param AppEnv $appEnv Environment the page is running in
     */
    private function configureEnv(string $backupDir = 'archives', AppEnv $appEnv = AppEnv::TEST): void
    {
        $env = $this->getMockBuilder(EnvAccessor::class)
            ->setConstructorArgs([BackupActionWireEnvCatalog::class])
            ->onlyMethods(['effectiveValueFor'])
            ->getMock();
        $env->method('effectiveValueFor')->willReturnMap([
            [EnvConstants::APP_ENV->name, $appEnv->value],
            [EnvConstants::BACKUP_DIR->name, $backupDir],
            [EnvConstants::BACKUP_CLI_ENTRY->name, 'cli.php'],
        ]);
        Hilos::$env = $env;
    }

    /**
     * @param string $id Archive id in the prepared index
     * @param BackupScope $scope Scope the archive was taken with
     * @return BackupHistory Completed archive the page can act on
     */
    private function history(string $id, BackupScope $scope): BackupHistory
    {
        return BackupHistory::fromMetadata(new BackupMetadata(
            id: $id,
            createdAt: '2026-07-20T10:00:00Z',
            env: AppEnv::TEST->value,
            scope: $scope,
            connections: [new BackupConnectionMeta(ChangeLogDatabase::CONNECTION_INDEX, 'archive-journal', null)],
            sizeBytes: 512,
            durationSeconds: 4,
            keep: false,
            status: BackupStatus::SUCCESS,
        ), null);
    }
}

final class BackupActionWirePage extends AbstractHilosBackupPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_INDEX;
}

abstract class BackupActionWireHilos extends Hilos
{
    public const array PAGES = [BackupActionWirePage::PAGE => BackupActionWirePage::class];

    public const array PAGE_TABLES = [BackupActionWirePage::PAGE => [HilosBackupHistoryTable::TABLE => []]];
}

final class BackupActionWireEnvCatalog implements CatalogProviderInterface
{
    /** @return array<string, array<string, mixed>> The framework test catalog with the project's backup CLI entry */
    public static function getCatalog(): array
    {
        return EnvCatalogStub::getCatalog() + [
            EnvConstants::BACKUP_CLI_ENTRY->name => [EnvCatalogConstants::CATALOG_ENTRY_TYPE => EnvCatalogConstants::TYPE_STRING],
        ];
    }
}

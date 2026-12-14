<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\HilosAgentType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\AbstractAgent;
use Hilos\Core\Agent\Hilos\AbstractHilosChangeLogArchiverAgent;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageActionErrorSignalData;
use Hilos\Core\Page\DTO\PageActionSuccessSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Page\SignalRouteConfig;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\DTO\ActionPayloadDTO;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceKeys;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\Archive\ChangeLogBatchState;
use Hilos\Database\ChangeLog\Archive\ChangeLogRetention;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\CustomTriggerWriteColumnSource;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Database;
use Hilos\Database\Settings\Library\SettingsLibraryAgent;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Hilos;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchReturnActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogBatchSendBackActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogEntryReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogReceiptReadActionDTO;
use Hilos\Pages\ChangeLog\DTO\HilosChangeLogRetentionSetActionDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Tables\Settings\HilosSettingsTable;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\WebSocketClientTestProbe;

require_once __DIR__ . '/ChangeLogSectionPagesIntegrationTest.php';

/** Change Log actions through the browser socket reader, page router and actual writers and readers. */
#[IntegrationTest]
final class HilosChangeLogActionsWireContractTest extends ChangeLogSectionPagesEnvironment
{
    private const string ACCEPT_KEY = 'change-log-wire-admin';
    private const string REQUEST_ID = '1';
    private const string CONTINUATION_REQUEST_ID = '2';
    private const string MONTH = '2025-08';
    private const int MOMENT = 1793095200000;
    private const int RECEIPT_ID = 42;
    private const int BARE_ENTRY_ID = 71;
    private const int LAST_FIRST_ENTRY_ID = 50;
    private const int LAST_ENTRY_ID = 51;
    private const int MISSING_ID = 999;
    private const int FINITE_RETENTION = 12;
    private const int UNSUPPORTED_RETENTION = 7;

    public function testBatchReturnWireContract(): void
    {
        $request = new HilosChangeLogBatchReturnActionDTO(self::MONTH);
        WireContract::read('action/hilos_change_log_batch_return.json')->prove([
            'request' => fn (WireContractCase $case) => $this->returnBatch($this->receive($case, $request)),
            'accepted' => fn (WireContractCase $case) => $case->assertSent($this->returnBatch($this->request($request))),
            'refused' => function (WireContractCase $case) use ($request): void {
                $this->putBatch(ChangeLogBatchState::Returning);
                $case->assertSent($this->dispatch($this->request($request)));
                $this->assertBatch(ChangeLogBatchState::Returning, false);
            },
        ]);
    }

    public function testBatchSendBackWireContract(): void
    {
        $request = new HilosChangeLogBatchSendBackActionDTO(self::MONTH);
        WireContract::read('action/hilos_change_log_batch_send_back.json')->prove([
            'request' => fn (WireContractCase $case) => $this->sendBackBatch($this->receive($case, $request)),
            'accepted' => fn (WireContractCase $case) => $case->assertSent($this->sendBackBatch($this->request($request))),
            'refused' => function (WireContractCase $case) use ($request): void {
                $this->putBatch(ChangeLogBatchState::Returned);
                $case->assertSent($this->dispatch($this->request($request)));
                $this->assertBatch(ChangeLogBatchState::Returned, false);
            },
        ]);
    }

    public function testEntryReadWireContract(): void
    {
        $this->seedJournal();
        $request = new HilosChangeLogEntryReadActionDTO(self::BARE_ENTRY_ID);
        $missing = new HilosChangeLogEntryReadActionDTO(self::MISSING_ID);
        WireContract::read('action/hilos_change_log_entry_read.json')->prove([
            'request' => function (WireContractCase $case) use ($request): void {
                $answer = $this->dispatchRead($this->receive($case, $request));
                self::assertSame(self::BARE_ENTRY_ID, $answer->reply['entry']['entryId']);
                self::assertSame('After review', $answer->reply['entry']['changes'][0]['newValue']);
            },
            'found' => fn (WireContractCase $case) => $case->assertSent($this->dispatch($this->request($request))),
            'missing-request' => fn (WireContractCase $case) => $this->assertReadRefused($this->receive($case, $missing), 'Change not found'),
            'missing' => fn (WireContractCase $case) => $case->assertSent($this->dispatch($this->request($missing))),
        ]);
    }

    public function testReceiptReadWireContract(): void
    {
        $this->seedJournal();
        $request = new HilosChangeLogReceiptReadActionDTO(self::RECEIPT_ID);
        $next = new HilosChangeLogReceiptReadActionDTO(self::RECEIPT_ID, self::LAST_FIRST_ENTRY_ID);
        $missing = new HilosChangeLogReceiptReadActionDTO(self::MISSING_ID);
        WireContract::read('action/hilos_change_log_receipt_read.json')->prove([
            'request' => function (WireContractCase $case) use ($request): void {
                $answer = $this->dispatchRead($this->receive($case, $request));
                self::assertSame('Journal admin', $answer->reply['receipt']['actorLabel']);
                self::assertSame(range(1, self::LAST_FIRST_ENTRY_ID), array_column($answer->reply['entries'], 'entryId'));
                self::assertSame(self::LAST_FIRST_ENTRY_ID, $answer->reply['nextAfterEntryId']);
            },
            'first-window' => fn (WireContractCase $case) => $case->assertSent($this->dispatch($this->request($request))),
            'continuation-request' => function (WireContractCase $case) use ($next): void {
                $answer = $this->dispatchRead($this->receive($case, $next, self::CONTINUATION_REQUEST_ID));
                self::assertSame([self::LAST_ENTRY_ID], array_column($answer->reply['entries'], 'entryId'));
                self::assertNull($answer->reply['nextAfterEntryId']);
            },
            'last-window' => fn (WireContractCase $case) => $case->assertSent($this->dispatch($this->request($next, self::CONTINUATION_REQUEST_ID))),
            'missing-request' => fn (WireContractCase $case) => $this->assertReadRefused($this->receive($case, $missing), 'Receipt not found'),
            'missing' => fn (WireContractCase $case) => $case->assertSent($this->dispatch($this->request($missing))),
        ]);
    }

    public function testRetentionSetWireContract(): void
    {
        [$files, $keys] = JournalTriggerInstaller::verifyWithDeliveryKeys(beforeOfflineWrite: true);
        CustomTriggerWriteColumnSource::publish($files, $keys);
        $request = new HilosChangeLogRetentionSetActionDTO(self::FINITE_RETENTION);
        $unsupported = new HilosChangeLogRetentionSetActionDTO(self::UNSUPPORTED_RETENTION);
        WireContract::read('action/hilos_change_log_retention_set.json')->prove([
            'request' => fn (WireContractCase $case) => $this->writeRetention($this->receive($case, $request)),
            'saved' => fn (WireContractCase $case) => $case->assertSent($this->writeRetention($this->request($request))),
            'unsupported-request' => fn (WireContractCase $case) => $this->writeRetention($this->receive($case, $unsupported), false),
            'refused' => fn (WireContractCase $case) => $case->assertSent($this->writeRetention($this->request($unsupported), false)),
        ]);
    }

    protected function setUpInTransaction(): void
    {
        Database::sql("INSERT INTO hilos_user (id, name, admin, block) VALUES (?, 'Journal admin', 1, 0)", [self::USER_ID]);
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
            }
        };
        Hilos::$table->configure();
    }

    private function pageRouter(): PageSignalRouter
    {
        $agent = $this->createStub(PageAgentInterface::class);
        $agent->method('getId')->willReturn(HilosAgentType::HILOS_CHANGE_LOG);
        $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_CHANGE_LOG));

        return new PageSignalRouter(
            new HilosPageFactory($agent, ChangeLogSectionWireHilos::class),
            new ActionRouteConfig(ChangeLogSectionWireHilos::getPageActionRoutes()),
            new SignalRouteConfig(ChangeLogSectionWireHilos::getPageSignalRoutes()),
        );
    }

    private function request(ActionPayloadDTO $dto, string $requestId = self::REQUEST_ID): WebSocketActionSignalDTO
    {
        return new WebSocketActionSignalDTO(self::ACCEPT_KEY, $dto->getAction(), $dto->toArray(), $requestId);
    }

    private function receive(
        WireContractCase $case,
        ActionPayloadDTO $expected,
        string $requestId = self::REQUEST_ID,
    ): WebSocketActionSignalDTO {
        Hilos::$sr = new SignalRouter();
        $socket = WebSocketClientTestProbe::createSocketless();
        $socket->acceptKey = self::ACCEPT_KEY;
        $socket->acceptedActions = [$expected->getAction()];
        $socket->acceptJson($case->json());

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
        self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
        self::assertSame($this->request($expected, $requestId)->toArray(), $signal->data->toArray(), $case->name);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal->data;
    }

    private function dispatch(WebSocketActionSignalDTO $request): string
    {
        return WireContractServer::frame($this->dispatchToBrowser($request));
    }

    private function dispatchToBrowser(WebSocketActionSignalDTO $request): SignalDTO
    {
        Hilos::$sr = new SignalRouter();
        $this->pageRouter()->dispatchAction($request, SignalSource::WEBSOCKET);

        return $this->browserAnswer();
    }

    private function dispatchRead(WebSocketActionSignalDTO $request): PageActionSuccessSignalData
    {
        $answer = $this->dispatchToBrowser($request)->data->data;
        self::assertInstanceOf(PageActionSuccessSignalData::class, $answer);

        return $answer;
    }

    private function assertReadRefused(WebSocketActionSignalDTO $request, string $reason): void
    {
        $answer = $this->dispatchToBrowser($request)->data->data;
        self::assertInstanceOf(PageActionErrorSignalData::class, $answer);
        self::assertSame($reason, $answer->reason);
    }

    private function returnBatch(WebSocketActionSignalDTO $request): string
    {
        $this->putBatch(ChangeLogBatchState::Archived);
        $answer = $this->archiveHandover(
            $request, HilosSignalConstants::CHANGE_LOG_ARCHIVER_RETURN_MONTH, HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_RETURN_DONE,
        );
        $this->assertBatch(ChangeLogBatchState::Returning, false);

        return $answer;
    }

    private function sendBackBatch(WebSocketActionSignalDTO $request): string
    {
        $this->putBatch(ChangeLogBatchState::Returned, true);
        $answer = $this->archiveHandover(
            $request, HilosSignalConstants::CHANGE_LOG_ARCHIVER_SEND_BACK_MONTH, HilosSignalConstants::HILOS_CHANGE_LOG_BATCH_SEND_BACK_DONE,
        );
        $this->assertBatch(ChangeLogBatchState::Returned, false);

        return $answer;
    }

    private function archiveHandover(WebSocketActionSignalDTO $request, string $forward, string $reply): string
    {
        $previousFs = Hilos::$fs;
        $owner = new ChangeLogActionsWireArchiver();
        $archive = sys_get_temp_dir() . '/hilos-change-log-actions-' . bin2hex(random_bytes(8));
        try {
            Hilos::$fs = new ChangeLogActionsWireFs($archive);
            Hilos::$fs->configure();
            $answer = $this->handover($request, $owner, $forward, $reply);
            self::assertInstanceOf(PageActionSuccessSignalData::class, $answer->data->data);

            return WireContractServer::frame($answer);
        } finally {
            Hilos::$fs = $previousFs;
            FixtureCleanup::removeTree($archive);
        }
    }

    private function writeRetention(WebSocketActionSignalDTO $request, bool $saved = true): string
    {
        $answer = $this->handover(
            $request, new SettingsLibraryAgent(), HilosSignalConstants::HILOS_SETTING_WRITE,
            HilosSignalConstants::HILOS_CHANGE_LOG_SETTING_WRITE_DONE,
        );
        self::assertInstanceOf($saved ? PageActionSuccessSignalData::class : PageActionErrorSignalData::class, $answer->data->data);
        self::assertSame([['key' => ChangeLogRetention::SETTING_KEY, 'value' => (string)self::FINITE_RETENTION]],
            Database::sql('SELECT `key`, value FROM hilos_setting')->rows());

        return WireContractServer::frame($answer);
    }

    private function handover(WebSocketActionSignalDTO $request, AbstractAgent $owner, string $forward, string $reply): SignalDTO
    {
        Hilos::$sr = new SignalRouter();
        $router = $this->pageRouter();
        $router->dispatchAction($request, SignalSource::WEBSOCKET);
        $ask = $this->agentSignal($forward);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'The page waits for the writer before answering');
        foreach (OwnershipDeclaration::dbCollectionsOf($owner::class) as $collection => $operations) {
            TruthSourceRegistry::register($collection, TruthSourceKeys::all(), $owner->getId(), $operations);
        }
        try {
            ExecutionContext::run(new ExecutionFrame(agentId: $owner->getId()), static fn () => $owner->onSignalAgent(
                $ask->data, SignalSource::describe($ask->signalSource), $forward,
            ));
        } finally {
            TruthSourceRegistry::unregisterAgent($owner->getId());
        }
        $answer = $this->agentSignal($reply);
        self::assertNull($router->dispatchAgentSignal($answer->data, SignalSource::describe($answer->signalSource), $reply));

        return $this->browserAnswer();
    }

    private function agentSignal(string $name): SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(AgentSignalData::class, $signal->data);

        return $signal;
    }

    private function browserAnswer(): SignalDTO
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::ACCEPT_KEY, $signal->data->targetAcceptKey);
        self::assertNull(Hilos::$sr->getNextQueuedSignal());

        return $signal;
    }

    private function putBatch(ChangeLogBatchState $state, bool $protected = false): void
    {
        $this->journalSql('INSERT INTO {{journal}}.hilos_change_log_batch (month, state, protected_from_night, file_version)'
            . ' VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE state = ?, protected_from_night = ?',
            [self::MONTH, $state->value, (int)$protected, $state->value, (int)$protected]);
    }

    private function assertBatch(ChangeLogBatchState $state, bool $protected): void
    {
        self::assertSame(['state' => $state->value, 'protected_from_night' => (string)(int)$protected],
            Database::sql('SELECT state, protected_from_night FROM ' . self::journal() . '.hilos_change_log_batch WHERE month = ?',
                [self::MONTH])->row());
    }

    private function seedJournal(): void
    {
        $this->journalSql("INSERT INTO {{journal}}.hilos_change_log_table (id, name) VALUES (1, 'hilos_setting')");
        $this->journalSql("INSERT INTO {{journal}}.hilos_change_log_field (id, table_id, name) VALUES (1, 1, 'value')");
        $this->journalSql(
            'INSERT INTO {{journal}}.hilos_change_log_receipt (id, created_at, actor_user_id, session_id, channel, action, agent, source)'
            . " VALUES (?, ?, ?, 11, 'web', 'setting.batch', 'hilos_index', '11')",
            [self::RECEIPT_ID, self::MOMENT, self::USER_ID],
        );
        for ($entryId = 1; $entryId <= self::LAST_ENTRY_ID; $entryId++) {
            $this->journalSql(
                'INSERT INTO {{journal}}.hilos_change_log (id, created_at, receipt_id, table_id, record_key, mutation_type)'
                . " VALUES (?, ?, ?, 1, ?, 'create')",
                [$entryId, self::MOMENT, self::RECEIPT_ID, json_encode(["setting.{$entryId}"], JSON_THROW_ON_ERROR)],
            );
        }
        $this->journalSql('INSERT INTO {{journal}}.hilos_change_log (id, created_at, table_id, record_key, mutation_type)'
            . " VALUES (?, ?, 1, '[\"site.caption\"]', 'update')", [self::BARE_ENTRY_ID, self::MOMENT]);
        $this->journalSql(
            'INSERT INTO {{journal}}.hilos_change_log_change'
            . ' (created_at, log_id, field_id, kind, old_present, new_present, old_value, new_value)'
            . " VALUES (?, ?, 1, 'inline', 1, 1, 'Before review', 'After review')",
            [self::MOMENT, self::BARE_ENTRY_ID],
        );
    }

    /** @param list<int|string> $parameters Bound fixture values */
    private function journalSql(string $statement, array $parameters = []): void
    {
        Database::sql(str_replace('{{journal}}', self::journal(), $statement), $parameters);
    }

    private static function journal(): string
    {
        return ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
    }
}

final class ChangeLogActionsWireArchiver extends AbstractHilosChangeLogArchiverAgent
{
}

final class ChangeLogActionsWireFs extends FsContext
{
    public function __construct(private readonly string $archive)
    {
    }

    public function configure(): void
    {
        $this->registerDirectory(self::CHANGE_LOG_ARCHIVE, $this->archive, DirectoryScope::CLUSTER);
    }
}

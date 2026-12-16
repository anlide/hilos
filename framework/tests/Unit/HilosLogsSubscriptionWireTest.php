<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosAgentType;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Browser\Config\BrowserConfigKey;
use Hilos\Core\Page\AbstractPage;
use Hilos\Core\Page\PageAgentInterface;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Environment\EnvAccessor;
use Hilos\Hilos;
use Hilos\Log\ClusterLogIndexMirror;
use Hilos\Log\ClusterLogNodeSlot;
use Hilos\Log\DTO\ClusterLogIndexPortionSignalData;
use Hilos\Log\LogBatchSummary;
use Hilos\Log\LogKeySummary;
use Hilos\Log\LogSettingsCatalog;
use Hilos\Log\LogSettingsPresets;
use Hilos\Log\LogWorkerSummary;
use Hilos\Log\NodeLogIndex;
use Hilos\Pages\Logs\AbstractHilosLogsKeysPage;
use Hilos\Pages\Logs\AbstractHilosLogsPage;
use Hilos\Pages\Logs\AbstractHilosLogsRotationsPage;
use Hilos\Pages\Logs\AbstractHilosLogsSettingsPage;
use Hilos\Pages\Logs\AbstractHilosLogsViewPage;
use Hilos\Pages\Logs\AbstractHilosLogsWorkersPage;
use Hilos\Tables\Logs\HilosLogKeysTable;
use Hilos\Tables\Logs\HilosLogNodesTable;
use Hilos\Tables\Logs\HilosLogRotationsTable;
use Hilos\Tables\Logs\HilosLogWorkersTable;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Fixtures\WireContractSide;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\Fixtures\LogsRuntimeFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Both socket frames of each Logs subscription, with the section's real tables and preset group. */
final class HilosLogsSubscriptionWireTest extends TestCase
{
    use LogsRuntimeFixture;

    private const string READER = 'logs-reader';
    private const int ROTATED_AT = 1_700_000_000;

    /** @return array<string, array{class-string<AbstractPage>, string, string}> Page and its two consecutive frames */
    public static function pages(): array
    {
        return [
            'overview' => [LogsWireOverview::class, 'frame/subscription_page_hilos_logs.json', 'page/hilos_logs.json'],
            'keys' => [LogsWireKeys::class, 'frame/subscription_page_hilos_logs_keys.json', 'page/hilos_logs_keys.json'],
            'rotations' => [LogsWireRotations::class, 'frame/subscription_page_hilos_logs_rotations.json', 'page/hilos_logs_rotations.json'],
            'settings' => [LogsWireSettings::class, 'frame/subscription_page_hilos_logs_settings.json', 'page/hilos_logs_settings.json'],
            'view' => [LogsWireView::class, 'frame/subscription_page_hilos_logs_view.json', 'page/hilos_logs_view.json'],
            'workers' => [LogsWireWorkers::class, 'frame/subscription_page_hilos_logs_workers.json', 'page/hilos_logs_workers.json'],
        ];
    }

    /**
     * @param class-string<AbstractPage> $pageClass Concrete page mounted by the Logs section
     * @param string $signalFile Section reader's first frame
     * @param string $pageFile Page scope and initial table window in the second frame
     */
    #[DataProvider('pages')]
    public function testSubscription(string $pageClass, string $signalFile, string $pageFile): void
    {
        $app = Hilos::appClass();
        $browser = Hilos::$browser;
        $table = Hilos::$table;
        $router = Hilos::$sr;
        $cluster = Hilos::$cluster;
        $env = Hilos::$env;
        $clusterFlag = EnvConstants::CLUSTER_ENABLED->name;
        $enabled = getenv($clusterFlag);
        $setting = Hilos::$setting;

        $this->mountLogsRuntime();
        try {
            Hilos::$env = new EnvAccessor();
            putenv($clusterFlag . '=true');
            Hilos::$cluster = new ClusterContext();
            Hilos::$setting = new LogsWireSettingsAccessor(LogSettingsCatalog::class);
            Hilos::$table = new LogsWireTables();
            Hilos::$table->configure();
            Hilos::$sr = new class extends SignalRouter {
                protected function hilosClass(): string
                {
                    return LogsWireApp::class;
                }
            };
            LogsWireApp::initBrowser(new IdentityTestBrowser(userId: 7, admin: true));
            $this->reportWorkerStream();

            $agent = $this->createStub(PageAgentInterface::class);
            $agent->method('getId')->willReturn(HilosAgentType::HILOS_LOGS);
            $agent->method('getAgentSignalSource')->willReturn(new SignalSource(SignalSource::AGENT, HilosAgentType::HILOS_LOGS));
            (new $pageClass($agent))->onSubscribe(self::READER, new PageRouteParams([]));

            $this->assertNextFrame($signalFile, $pageClass::BROWSER[BrowserConfigKey::SIGNAL]);
            $this->assertNextFrame($pageFile, SignalTypeConstants::PAGE_RESPONSE);
            self::assertNull(Hilos::$sr->getNextQueuedSignal());
        } finally {
            $pageClass::removeSubscriber(self::READER);
            ClusterLogIndexMirror::forgetPicture();
            Hilos::$setting = $setting;
            Hilos::$table = $table;
            Hilos::$sr = $router;
            Hilos::$cluster = $cluster;
            Hilos::$env = $env;
            putenv($enabled === false ? $clusterFlag : $clusterFlag . '=' . $enabled);
            $app::initBrowser($browser);
            if ($browser === null) {
                Hilos::resetBrowser();
            }
            $this->restoreLogsRuntime();
        }
    }

    /**
     * @param string $file Sample of the next signal queued for the subscribing socket
     * @param string $name Signal expected at this position in the subscription
     */
    private function assertNextFrame(string $file, string $name): void
    {
        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal);
        self::assertSame($name, $signal->signalName->getName());
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(self::READER, $signal->data->targetAcceptKey);
        $text = WireContractServer::frame($signal);
        WireContract::read($file)->prove([
            'admin' => static function (WireContractCase $case) use ($text): void {
                self::assertSame(WireContractSide::Server, $case->from);
                $case->assertSent($text);
            },
        ]);
    }

    /** One archived rotation and a live worker stream in the index of a named node. */
    private function reportWorkerStream(): void
    {
        $this->publishLogNode('node-1', 'Archive');
        $index = new NodeLogIndex(
            nodeId: 'node-1',
            available: true,
            sampledAt: self::ROTATED_AT + 60,
            batches: [new LogBatchSummary(self::ROTATED_AT, 0, 0, 1, 128, 0, 0, 0, 0)],
            keys: [new LogKeySummary('worker-0.log', LogKeySummary::CLASS_WORKER, true, [self::ROTATED_AT], 512)],
            workers: [new LogWorkerSummary('worker-0.log', false, true, [self::ROTATED_AT], 512)],
            growthBytesPerDay: ['worker-0.log' => 64],
        );
        ClusterLogIndexMirror::applyPortion(ClusterLogIndexPortionSignalData::ofSlots([
            new ClusterLogNodeSlot('node-1', $index, $index->sampledAt),
        ], true));
    }
}

final class LogsWireOverview extends AbstractHilosLogsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_LOGS;
}

final class LogsWireKeys extends AbstractHilosLogsKeysPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_LOGS;
}

final class LogsWireRotations extends AbstractHilosLogsRotationsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_LOGS;
}

final class LogsWireSettings extends AbstractHilosLogsSettingsPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_LOGS;
}

final class LogsWireView extends AbstractHilosLogsViewPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_LOGS;
}

final class LogsWireWorkers extends AbstractHilosLogsWorkersPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = HilosAgentType::HILOS_LOGS;
}

abstract class LogsWireApp extends Hilos
{
    public const array PAGES = [
        LogsWireOverview::PAGE => LogsWireOverview::class,
        LogsWireKeys::PAGE => LogsWireKeys::class,
        LogsWireRotations::PAGE => LogsWireRotations::class,
        LogsWireSettings::PAGE => LogsWireSettings::class,
        LogsWireView::PAGE => LogsWireView::class,
        LogsWireWorkers::PAGE => LogsWireWorkers::class,
    ];

    public const array PAGE_TABLES = [
        LogsWireOverview::PAGE => [HilosLogNodesTable::TABLE => []],
        LogsWireKeys::PAGE => [HilosLogKeysTable::TABLE => []],
        LogsWireRotations::PAGE => [HilosLogRotationsTable::TABLE => []],
        LogsWireWorkers::PAGE => [HilosLogWorkersTable::TABLE => []],
    ];
}

final class LogsWireTables extends TableContext
{
    public function configure(): void
    {
        $this->register(HilosLogNodesTable::TABLE, new HilosLogNodesTable());
        $this->register(HilosLogKeysTable::TABLE, new HilosLogKeysTable());
        $this->register(HilosLogRotationsTable::TABLE, new HilosLogRotationsTable());
        $this->register(HilosLogWorkersTable::TABLE, new HilosLogWorkersTable());
    }
}

final class LogsWireSettingsAccessor extends SettingsAccessor
{
    /** The normal preset is applied, with the write level subsequently edited. */
    public function effectiveValueFor(string $key): mixed
    {
        return match ($key) {
            LogSettingsCatalog::PRESET => LogSettingsPresets::NORMAL,
            LogSettingsCatalog::WRITE_LEVEL => 'DEBUG',
            LogSettingsCatalog::ARCHIVE_RETENTION_KEEP_BATCHES => 3,
            default => LogSettingsPresets::presetGroup()->presetByName(LogSettingsPresets::NORMAL)->values[$key]
                ?? parent::effectiveValueFor($key),
        };
    }
}

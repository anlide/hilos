<?php

declare(strict_types=1);

namespace Hilos\Tests\Unit;

use Hilos\Constants\CliCommands;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Sync\DTO\RtSyncUpdatedSignalData;
use Hilos\Environment\EnvAccessor;
use Hilos\Fs\ClusterDirectoryMarker;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsPath;
use Hilos\Hilos;
use Hilos\Runtime\State\Item\ProtectedModeRuntime;
use Hilos\Runtime\State\Item\HilosStatusMaintenance;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Status\Exception\StatusException;
use Hilos\Status\StatusComponentState;
use Hilos\Status\StatusPublicCandidate;
use Hilos\Status\StatusPublicComponent;
use Hilos\Status\StatusPublicFiles;
use Hilos\Status\StatusPublicSilencePeriod;
use Hilos\Status\StatusSilenceObservation;
use Hilos\Status\StatusSilenceObservationStore;
use Hilos\Status\StatusPublicHeartbeat;
use Hilos\Status\StatusPublicOutage;
use Hilos\Status\StatusPublicWork;
use Hilos\Status\StatusPublicMaintenancePeriod;
use Hilos\Status\StatusPublicSnapshot;
use Hilos\Status\StatusPublicSnapshotBuilder;
use Hilos\Status\StatusPublicUpdate;
use Hilos\Status\StatusSnapshot;
use Hilos\Status\StatusTestCommandConstants;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Status\StatusReadTestCase;
use Hilos\Utils\Helpers\TimeHelper;

/** Public v4, real atomic files and detached recovery without a daemon or database. */
final class StatusPublicFilesTest extends StatusReadTestCase
{
    /** Start of observation of each fixture component; alpha's precedes the epoch, since the moment is signed. */
    private const array OBSERVED_SINCE = ['zeta' => 1699999990000, 'alpha' => -86400000];

    private string $path;
    private ?FsContext $previousFs;
    private ?EnvAccessor $previousEnv;
    /** @var array<string, string|false> Environment restored after the case */
    private array $previousIntervals;

    /** Mounts a real isolated status volume and the normal environment accessor. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousFs = Hilos::$fs;
        $this->previousEnv = Hilos::$env;
        $this->previousIntervals = [];
        foreach ([EnvConstants::STATUS_POLL_INTERVAL_SECONDS, EnvConstants::STATUS_STALE_AFTER_SECONDS] as $key) {
            $this->previousIntervals[$key->name] = getenv($key->name);
            putenv($key->name);
        }
        Hilos::$env = new EnvAccessor();
        $this->path = sys_get_temp_dir() . '/hilos-status-files-' . uniqid('', true);
        Hilos::$fs = new StatusPublicFilesFsContext($this->path);
        Hilos::$fs->configure();
        Hilos::$fs->status->ensureDirectory();
        FsPath::write($this->path . '/' . ClusterDirectoryMarker::FILE_NAME, '{"private":"cluster marker"}');
    }

    /** Removes fixtures and restores globals even after a publication refusal. */
    protected function tearDown(): void
    {
        try {
            $this->removeTree($this->path);
        } finally {
            Hilos::$fs = $this->previousFs;
            Hilos::$env = $this->previousEnv;
            foreach ($this->previousIntervals as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            parent::tearDown();
        }
    }

    public function testLiteralV4KeepsCatalogOrderNullsMomentsAndOnlyCurrentChecking(): void
    {
        $this->observe('zeta', 0);
        $this->observe('alpha', 2);
        $candidate = $this->incident(17, 'zeta', suppressedAt: 1700000000005);
        $this->incident(18, 'alpha', active: false);
        $snapshot = (new StatusPublicSnapshot('opaque-revision', 1700000000100, 30, 120, [], [], []))
            ->withCurrent(StatusSnapshot::read(), 'opaque-revision', 1700000000100, self::OBSERVED_SINCE);
        self::assertSame([
            'schemaVersion' => 4,
            'revision' => 'opaque-revision',
            'generatedAt' => 1700000000100,
            'config' => ['pollIntervalSeconds' => 30, 'staleAfterSeconds' => 120],
            'components' => [
                [
                    'componentKey' => 'zeta', 'name' => 'Zeta API', 'description' => 'Public endpoints', 'state' => 'checking',
                    'observedSince' => 1699999990000,
                ],
                ['componentKey' => 'alpha', 'name' => 'Alpha mail', 'description' => null, 'state' => 'operational', 'observedSince' => -86400000],
            ],
            'candidates' => [['componentKey' => 'zeta', 'detectedAt' => 1700000000000]],
            'outages' => [], 'scheduledWorks' => [], 'maintenancePeriods' => [], 'silencePeriods' => [],
        ], $snapshot->toArray());
        $candidate->detected_at = 1700000000999;
        self::assertSame(1700000000000, $snapshot->candidates[0]->detectedAt, 'No DB reference survives sanitization');
        self::assertSame($snapshot->toArray(), json_decode(json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testAutomaticFactsNeverCopyPrivateTextAndTeamTextStaysPlain(): void
    {
        $incident = $this->incident(42, 'zeta', 1700000000010);
        $incident->peak_severity = 'major_outage';
        $incident->severity = 'partial_outage';
        $private = 'node-private PID=912 IP=127.0.0.1 token=secret exception subscriber@example.org Europe/Warsaw';
        $this->update(1, 42, 1700000000020, 'published', $private);
        $this->update(2, 42, 1700000000030, 'resolved', $private);
        $this->update(3, 42, 1700000000040, 'future_private_fact', $private);
        $this->update(4, 42, 1700000000050, 'team', '<b>Investigating</b> & waiting.');
        $outage = StatusPublicOutage::fromIncident(Hilos::$db->statusIncidents[42])->withUpdates([
            StatusPublicUpdate::fromUpdate(Hilos::$db->statusIncidentUpdates[4]),
            StatusPublicUpdate::fromUpdate(Hilos::$db->statusIncidentUpdates[2]),
            StatusPublicUpdate::fromUpdate(Hilos::$db->statusIncidentUpdates[1]),
        ]);
        self::assertNull(StatusPublicUpdate::fromUpdate(Hilos::$db->statusIncidentUpdates[3]));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $outage->id);
        self::assertSame($outage->id, StatusPublicOutage::fromIncident(Hilos::$db->statusIncidents[42])->id);
        self::assertSame('major_outage', $outage->toArray()['severity']);
        self::assertSame([
            ['at' => 1700000000050, 'source' => 'team', 'text' => '<b>Investigating</b> & waiting.'],
            ['at' => 1700000000030, 'source' => 'automatic', 'text' => 'Resolved.'],
            ['at' => 1700000000020, 'source' => 'automatic', 'text' => 'Major outage.'],
        ], $outage->toArray()['updates']);
        self::assertNull($outage->toArray()['resolvedAt']);
        $encoded = json_encode($outage->toArray(), JSON_THROW_ON_ERROR);
        foreach (['node', 'PID', 'IP', 'agentType', 'deadline', 'publishAt', 'requestId', 'token', 'secret', 'exception', '@', 'Warsaw'] as $word) {
            self::assertStringNotContainsString($word, $encoded);
        }
        $incident->resolved_at = 1700000000999;
        self::assertNull($outage->resolvedAt);
    }

    public function testUnknownAndMaintenanceKeepKnownHistoryWithoutDatabaseOrSettings(): void
    {
        $this->incident(8, 'zeta', 1700000000010);
        $known = (new StatusPublicSnapshot('known', 1700000000100, 30, 120, [], [], []))
            ->withOutages([StatusPublicOutage::fromIncident(Hilos::$db->statusIncidents[8])]);
        $database = Hilos::$db;
        $settings = Hilos::$setting;
        $runtime = Hilos::$rt;
        Hilos::$db = null;
        Hilos::$setting = null;
        try {
            $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
            $maintenance = $known->withCurrent(StatusSnapshot::read(), 'maintenance', 1700000000200, self::OBSERVED_SINCE);
            self::assertSame(['maintenance', 'maintenance'], array_column($maintenance->toArray()['components'], 'state'));
            self::assertSame([], $maintenance->candidates);
            Hilos::$rt = null;
            $unknown = $maintenance->withCurrent(StatusSnapshot::read(), 'unknown', 1700000000300, self::OBSERVED_SINCE);
            self::assertSame(['unknown', 'unknown'], array_column($unknown->toArray()['components'], 'state'));
            self::assertSame($known->toArray()['outages'], $unknown->toArray()['outages']);
        } finally {
            Hilos::$db = $database;
            Hilos::$setting = $settings;
            Hilos::$rt = $runtime;
        }
    }

    public function testPartialAndResetGenerationsCannotBeObtainedOrAdvancedUnderFreeze(): void
    {
        $builder = new StatusPublicSnapshotBuilder();
        self::assertFalse($builder->isReady());
        self::assertFalse($builder->isBuilding());
        $builder->begin(StatusSnapshot::read(), 'first', 1700000000100, 30, 120, self::OBSERVED_SINCE);
        self::assertTrue($builder->isBuilding());
        self::assertFalse($builder->isReady());
        $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
        $database = Hilos::$db;
        Hilos::$db = null;
        try {
            $builder->advance();
            self::assertFalse($builder->isBuilding());
            self::assertFalse($builder->isReady());
        } finally {
            Hilos::$db = $database;
        }
        $builder->reset();
        $this->expectException(StatusException::class);
        $builder->getSnapshot();
    }

    public function testWholePairReceiptAndHeartbeatLeaveStatusBytesInodeAndGenerationAlone(): void
    {
        $snapshot = $this->publicSnapshot();
        $files = new StatusPublicFiles();
        self::assertNull($files->getSnapshot());
        self::assertNull($files->heartbeat(100000));
        self::assertNull($files->advance(100000));
        $receipt = $this->publish($files, $snapshot, 100000);
        self::assertSame(['schemaVersion' => 4, 'revision' => 'first', 'aliveAt' => 100000], $receipt->toArray());
        self::assertSame($snapshot, $files->getSnapshot());
        self::assertSame($snapshot->toArray(), $this->readStatus());
        self::assertSame($receipt->toArray(), $this->readHeartbeat());
        $statusBytes = Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read();
        self::assertTrue(link($this->path . '/status.json', $this->path . '/status-inode'));
        $inode = fileinode($this->path . '/status-inode');
        self::assertNull($files->heartbeat(129999));
        $heartbeat = $files->heartbeat(130000);
        self::assertSame(['schemaVersion' => 4, 'revision' => 'first', 'aliveAt' => 130000], $heartbeat->toArray());
        self::assertNull($files->heartbeat(130000));
        self::assertSame($statusBytes, Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read());
        clearstatcache();
        self::assertSame($inode, fileinode($this->path . '/status.json'));
        self::assertSame($snapshot, $files->getSnapshot());
        self::assertSame('{"private":"cluster marker"}', FsPath::read($this->path . '/' . ClusterDirectoryMarker::FILE_NAME));
    }

    public function testEmptyProjectionRetainsEveryRequiredListAndRecoversWithoutInventingComponents(): void
    {
        $snapshot = new StatusPublicSnapshot('empty', 0, 30, 120, [], [], []);
        $files = new StatusPublicFiles();
        $this->publish($files, $snapshot, 0);
        self::assertSame([
            'schemaVersion' => 4, 'revision' => 'empty', 'generatedAt' => 0,
            'config' => ['pollIntervalSeconds' => 30, 'staleAfterSeconds' => 120],
            'components' => [], 'candidates' => [], 'outages' => [], 'scheduledWorks' => [], 'maintenancePeriods' => [], 'silencePeriods' => [],
        ], $this->readStatus());
        self::assertSame($snapshot->toArray(), (new StatusPublicFiles())->restore()->toArray());
        self::assertSame(30000, $files->heartbeat(30000)->aliveAt);
    }

    public function testSmallStaleCadenceIsPositiveAndIndependentOfPolling(): void
    {
        putenv('STATUS_POLL_INTERVAL_SECONDS=999');
        putenv('STATUS_STALE_AFTER_SECONDS=1');
        $files = new StatusPublicFiles();
        $this->publish($files, new StatusPublicSnapshot('small', 1000, 999, 1, [], [], []), 1000);
        self::assertNull($files->heartbeat(1000));
        self::assertNull($files->heartbeat(1333));
        self::assertSame(1334, $files->heartbeat(1334)->aliveAt);
        self::assertNull($files->heartbeat(1667));
        self::assertSame(1668, $files->heartbeat(1668)->aliveAt);
        self::assertSame(['pollIntervalSeconds' => 999, 'staleAfterSeconds' => 1], $this->readStatus()['config']);
    }

    public function testAgedHeartbeatKeepsTheRevisionNeedsACoherentPairAndCountsTheCadenceFromItself(): void
    {
        $files = new StatusPublicFiles();
        try {
            $files->publishAgedHeartbeat(1000);
            self::fail('No heartbeat can be aged before a coherent pair exists');
        } catch (StatusException $failure) {
            self::assertSame(StatusPublicFiles::NO_PUBLIC_PAIR, $failure->getMessage());
        }
        self::assertFalse(is_file($this->path . '/' . StatusPublicFiles::HEARTBEAT_FILENAME));
        $this->publish($files, $this->publicSnapshot(), 200000);
        $statusBytes = Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read();
        $aged = $files->publishAgedHeartbeat(79000);
        self::assertSame(['schemaVersion' => 4, 'revision' => 'first', 'aliveAt' => 79000], $aged->toArray());
        self::assertSame($aged->toArray(), $this->readHeartbeat());
        self::assertSame($statusBytes, Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read());
        self::assertSame(109000, $files->heartbeat(109000)->aliveAt, 'The ordinary cadence counts from the aged moment');
    }

    public function testHeartbeatMadeDuePublishesAtOnceAndTheNextOneFollowsAFullInterval(): void
    {
        $files = new StatusPublicFiles();
        $files->makeHeartbeatDue();
        self::assertNull($files->heartbeat(1000), 'Due is not a pair');
        $this->publish($files, $this->publicSnapshot(), 100000);
        self::assertNull($files->heartbeat(100001), 'A whole pair clears the due mark');
        $files->makeHeartbeatDue();
        self::assertSame(['schemaVersion' => 4, 'revision' => 'first', 'aliveAt' => 100001], $files->heartbeat(100001)->toArray());
        self::assertNull($files->heartbeat(100001), 'The heartbeat it published spends the due mark');
        self::assertNull($files->heartbeat(130000));
        self::assertSame(130001, $files->heartbeat(130001)->aliveAt);
        self::assertSame(['schemaVersion' => 4, 'revision' => 'first', 'aliveAt' => 130001], $this->readHeartbeat());
    }

    public function testFrozenOwnerAgesItsHeartbeatPastStaleHoldsEveryPublicationAndBeatsAgainWhenAsked(): void
    {
        $snapshot = $this->publicSnapshot();
        $database = Hilos::$db;
        $settings = Hilos::$setting;
        Hilos::$db = null;
        Hilos::$setting = null;
        try {
            $this->publish(new StatusPublicFiles(), $snapshot);
            $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
            $this->owner->onStart();
            $first = $this->readStatus();
            $this->drain();
            $staleMs = Hilos::$env[EnvConstants::STATUS_STALE_AFTER_SECONDS]->int() * 1000 + 1000;

            $before = TimeHelper::nowMs();
            [$reply, $hints] = $this->command(CliCommands::STATUS_TEST_HEARTBEAT_STALE);
            $after = TimeHelper::nowMs();
            self::assertTrue($reply->isOk());
            $aged = $reply->payload[StatusTestCommandConstants::FIELD_ALIVE_AT];
            self::assertGreaterThanOrEqual($before - $staleMs, $aged);
            self::assertLessThanOrEqual($after - $staleMs, $aged);
            self::assertSame(['schemaVersion' => 4, 'revision' => $first['revision'], 'aliveAt' => $aged], $this->readHeartbeat());
            self::assertSame($first, $this->readStatus());
            $this->assertOneFilesHint($hints);

            // The aged heartbeat is long past the cadence, so only the hold keeps the next tick from beating.
            $this->owner->tickAt(TimeHelper::nowMs());
            self::assertSame($aged, $this->readHeartbeat()['aliveAt'], 'The hold keeps the aged heartbeat');
            self::assertSame($first, $this->readStatus());
            self::assertSame([], array_filter($this->drain(), static fn (object $frame): bool =>
                $frame->signalName->getName() === HilosSignalConstants::STATUS_FILES_CHANGED));

            $before = TimeHelper::nowMs();
            [$reply, $hints] = $this->command(CliCommands::STATUS_TEST_HEARTBEAT_NOW);
            $after = TimeHelper::nowMs();
            self::assertTrue($reply->isOk());
            $fresh = $reply->payload[StatusTestCommandConstants::FIELD_ALIVE_AT];
            self::assertGreaterThanOrEqual($before, $fresh);
            self::assertLessThanOrEqual($after, $fresh);
            self::assertSame($fresh, $this->readHeartbeat()['aliveAt']);
            self::assertSame($this->readStatus()['revision'], $this->readHeartbeat()['revision']);
            self::assertSame(['maintenance', 'maintenance'], array_column($this->readStatus()['components'], 'state'));
            $this->assertOneFilesHint($hints);
        } finally {
            Hilos::$db = $database;
            Hilos::$setting = $settings;
        }
    }

    public function testInvalidEnvironmentNeverEnablesPublisher(): void
    {
        foreach (['STATUS_POLL_INTERVAL_SECONDS', 'STATUS_STALE_AFTER_SECONDS'] as $key) {
            foreach (['0', '-1', '1.5', 'wrong'] as $value) {
                putenv($key . '=' . $value);
                try {
                    new StatusPublicFiles();
                    self::fail($key . '=' . $value . ' must be rejected');
                } catch (StatusException) {
                    self::assertSame([], Hilos::$fs->status->entries());
                }
            }
            putenv($key);
        }
    }

    public function testLargeTimelineSerializesInBoundedPortionsAndCancelPreservesThePair(): void
    {
        $files = new StatusPublicFiles();
        $first = $this->publicSnapshot();
        $this->publish($files, $first);
        $statusBytes = Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read();
        $heartbeatBytes = Hilos::$fs->status[StatusPublicFiles::HEARTBEAT_FILENAME]->read();
        $updates = [];
        for ($index = 0; $index < 257; ++$index) {
            $updates[] = StatusPublicUpdate::fromArray(['at' => 10000 - $index, 'source' => 'team', 'text' => str_repeat('Ж', 5000)]);
        }
        $large = new StatusPublicSnapshot('large', 1000, 30, 120, $first->components, [], [$first->outages[0]->withUpdates($updates)]);
        $files->begin($large);
        self::assertNull($files->advance(1000));
        self::assertSame($statusBytes, Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read());
        self::assertSame($heartbeatBytes, Hilos::$fs->status[StatusPublicFiles::HEARTBEAT_FILENAME]->read());
        self::assertSame('first', $files->heartbeat(31000)->revision, 'Private staging keeps the preceding coherent pair alive');
        $temps = array_values(array_filter(Hilos::$fs->status->entries(), static fn(string $name): bool => str_ends_with($name, '.tmp')));
        self::assertCount(1, $temps);
        self::assertMatchesRegularExpression('/^\.status-[a-f0-9]{32}\.tmp$/D', $temps[0]);
        self::assertLessThanOrEqual(65536, filesize($this->path . '/' . $temps[0]));
        $files->cancel();
        self::assertFalse($files->isPublishing());
        self::assertSame($first, $files->getSnapshot());
        self::assertSame(['heartbeat.json', 'status.json'], Hilos::$fs->status->entries());
        self::assertSame($statusBytes, Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read());

        $files->begin($large);
        $previousSize = 0;
        $receipt = null;
        for ($steps = 0; $steps < 200 && $receipt === null; ++$steps) {
            $receipt = $files->advance(1001);
            if ($receipt === null) {
                self::assertSame($first->toArray(), $this->readStatus(), 'No partial public JSON');
                $temps = array_values(array_filter(Hilos::$fs->status->entries(), static fn(string $name): bool => str_ends_with($name, '.tmp')));
                clearstatcache();
                $size = filesize($this->path . '/' . $temps[0]);
                self::assertGreaterThan($previousSize, $size);
                self::assertLessThanOrEqual(65536, $size - $previousSize);
                $previousSize = $size;
            }
        }
        self::assertNotNull($receipt);
        self::assertGreaterThan(4, $steps);
        self::assertSame($large->toArray(), $this->readStatus());
        self::assertSame($large->toArray(), (new StatusPublicFiles())->restore()->toArray());
        self::assertSame(['heartbeat.json', 'status.json'], Hilos::$fs->status->entries());
    }

    public function testSmallUpdatesAlsoNeedMultiplePortionsAndInterruptedStagingRestartsCleanly(): void
    {
        $first = $this->publicSnapshot();
        $updates = [];
        for ($index = 0; $index < 257; ++$index) {
            $updates[] = StatusPublicUpdate::fromArray(['at' => 10000 - $index, 'source' => 'team', 'text' => 'Update ' . $index]);
        }
        $large = new StatusPublicSnapshot('portions', 1000, 30, 120, [], [], [$first->outages[0]->withUpdates($updates)]);
        $files = new StatusPublicFiles();
        $this->publish($files, $first);
        $files->begin($large);
        self::assertNull($files->advance(2000));
        $temps = array_values(array_filter(Hilos::$fs->status->entries(), static fn(string $name): bool => str_ends_with($name, '.tmp')));
        $prefix = Hilos::$fs->status[$temps[0]]->read();
        self::assertLessThanOrEqual(64, substr_count($prefix, '"source":"team"'));
        FsPath::write($this->path . '/' . $temps[0], '');
        try {
            $files->advance(2000);
            self::fail('An interrupted prefix cannot become a public file');
        } catch (StatusException) {
            self::assertSame('first', $this->readStatus()['revision']);
            self::assertSame(1000, $this->readHeartbeat()['aliveAt']);
        }
        $receipt = null;
        for ($step = 0; $step < 10 && $receipt === null; ++$step) {
            $receipt = $files->advance(3000);
        }
        self::assertGreaterThanOrEqual(5, $step, 'Even a small timeline is bounded by the fragment count');
        self::assertNotNull($receipt);
        self::assertSame($large->toArray(), $this->readStatus());
        self::assertSame(['heartbeat.json', 'status.json'], Hilos::$fs->status->entries());
    }

    public function testSerializationFailureCannotTouchHeartbeatAndCanBeReplaced(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot());
        $before = $this->readHeartbeat();
        $broken = new StatusPublicSnapshot('broken', 2000, 30, 120, [
            new StatusPublicComponent('bad', "\xFF", null, StatusComponentState::UNKNOWN, 1000),
        ], [], []);
        $files->begin($broken);
        try {
            $files->advance(2000);
            self::fail('Invalid UTF-8 must refuse the whole status file');
        } catch (StatusException) {
            self::assertSame($before, $this->readHeartbeat());
            self::assertSame('first', $this->readStatus()['revision']);
            self::assertNull($files->heartbeat(999999));
        }
        $this->publish($files, $this->publicSnapshot('fixed'), 3000);
        self::assertSame('fixed', $this->readHeartbeat()['revision']);
        self::assertSame(['heartbeat.json', 'status.json'], Hilos::$fs->status->entries());
    }

    public function testStatusRenameFailureLeavesHeartbeatOldAndRetriesWholeGeneration(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot());
        $before = $this->readHeartbeat();
        rename($this->path . '/status.json', $this->path . '/saved-status');
        mkdir($this->path . '/status.json');
        $files->begin($this->publicSnapshot('second'));
        try {
            $files->advance(2000);
            self::fail('A directory cannot be replaced with status JSON');
        } catch (StatusException) {
            self::assertSame($before, $this->readHeartbeat());
            self::assertSame('first', $files->getSnapshot()->revision);
            self::assertNull($files->heartbeat(999999));
        }
        rmdir($this->path . '/status.json');
        rename($this->path . '/saved-status', $this->path . '/status.json');
        self::assertSame('second', $files->advance(3000)->revision);
        self::assertSame('second', $this->readStatus()['revision']);
        self::assertSame(3000, $this->readHeartbeat()['aliveAt']);
    }

    public function testFailureBeforeCreatingStatusNeverPublishesHeartbeat(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot());
        $before = $this->readHeartbeat();
        rename($this->path, $this->path . '-saved');
        FsPath::write($this->path, 'The volume path is temporarily unavailable');
        try {
            $files->begin($this->publicSnapshot('retry'));
            try {
                $files->advance(2000);
                self::fail('A regular file cannot hold the status directory');
            } catch (StatusException) {
                self::assertNull($files->heartbeat(999999));
                self::assertSame($before, json_decode(FsPath::read($this->path . '-saved/heartbeat.json'), true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            FsPath::delete($this->path);
            rename($this->path . '-saved', $this->path);
        }
        self::assertSame('retry', $files->advance(3000)->revision);
        self::assertSame(3000, $this->readHeartbeat()['aliveAt']);
    }

    public function testHeartbeatRenameFailureExposesMismatchUntilRetryAndNeverAnOldFreshHeartbeat(): void
    {
        $files = new StatusPublicFiles();
        $first = $this->publicSnapshot();
        $this->publish($files, $first);
        rename($this->path . '/heartbeat.json', $this->path . '/saved-heartbeat');
        mkdir($this->path . '/heartbeat.json');
        $files->begin($this->publicSnapshot('second'));
        try {
            $files->advance(2000);
            self::fail('Heartbeat rename must fail after installing status');
        } catch (StatusException) {
            self::assertSame('second', $this->readStatus()['revision']);
            self::assertSame($first, $files->getSnapshot());
            self::assertTrue($files->isPublishing());
            self::assertNull($files->heartbeat(999999));
            self::assertNull((new StatusPublicFiles())->restore());
        }
        rmdir($this->path . '/heartbeat.json');
        rename($this->path . '/saved-heartbeat', $this->path . '/heartbeat.json');
        self::assertSame(['schemaVersion' => 4, 'revision' => 'first', 'aliveAt' => 1000], $this->readHeartbeat());
        self::assertNull((new StatusPublicFiles())->restore(), 'Mismatching revisions are never recovered');
        self::assertTrue(link($this->path . '/status.json', $this->path . '/installed-inode'));
        $inode = fileinode($this->path . '/installed-inode');
        self::assertSame(['schemaVersion' => 4, 'revision' => 'second', 'aliveAt' => 3000], $files->advance(3000)->toArray());
        clearstatcache();
        self::assertSame($inode, fileinode($this->path . '/status.json'), 'Retry only the matching heartbeat');
        self::assertSame($files->getSnapshot()->toArray(), (new StatusPublicFiles())->restore()->toArray());
    }

    public function testCancelAfterStatusInstallationKeepsKnownHistoryButBlocksOldHeartbeat(): void
    {
        $files = new StatusPublicFiles();
        $first = $this->publicSnapshot();
        $this->publish($files, $first);
        rename($this->path . '/heartbeat.json', $this->path . '/saved-heartbeat');
        mkdir($this->path . '/heartbeat.json');
        $files->begin($this->publicSnapshot('canceled'));
        try {
            $files->advance(2000);
            self::fail('Heartbeat destination is blocked');
        } catch (StatusException) {
            $files->cancel();
        }
        rmdir($this->path . '/heartbeat.json');
        rename($this->path . '/saved-heartbeat', $this->path . '/heartbeat.json');
        self::assertFalse($files->isPublishing());
        self::assertSame($first, $files->getSnapshot());
        self::assertNull($files->heartbeat(999999));
        self::assertNull((new StatusPublicFiles())->restore());
        $this->publish($files, $this->publicSnapshot('repaired'), 4000);
        self::assertSame('repaired', $this->readHeartbeat()['revision']);
    }

    public function testStrictRecoveryRejectsBadStatusShapesWithoutErasingKnownHistory(): void
    {
        $files = new StatusPublicFiles();
        $snapshot = $this->publicSnapshot();
        $this->publish($files, $snapshot);
        $json = json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR);
        $invalid = ['{', 'null', '[]', '{}'];
        foreach ([
            ['schemaVersion', 5], ['schemaVersion', 3], ['schemaVersion', '1'], ['revision', ''], ['revision', 7],
            ['generatedAt', -1], ['generatedAt', 1.5], ['generatedAt', '1000'],
            ['components', (object)[]], ['candidates', null], ['outages', (object)[]],
            ['config', []], ['scheduledWorks', (object)[]], ['scheduledWorks', [['id' => 'future']]],
            ['maintenancePeriods', null],
        ] as [$key, $value]) {
            $data = $snapshot->toArray();
            $data[$key] = $value;
            $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
        }
        foreach (array_keys($snapshot->toArray()) as $key) {
            $data = $snapshot->toArray();
            unset($data[$key]);
            $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
        }
        foreach ([
            ['config', null, 'staleAfterSeconds', 0], ['config', null, 'pollIntervalSeconds', false],
            ['components', 0, 'state', 'future'], ['components', 0, 'description', 5],
            ['components', 0, 'name', null], ['components', 0, 'componentKey', ''],
            ['components', 0, 'observedSince', '1000'], ['components', 0, 'observedSince', 1.5],
            ['components', 0, 'observedSince', null], ['components', 0, 'firstSeenAt', 1000],
            ['candidates', 0, 'detectedAt', -1], ['candidates', 0, 'componentKey', 8],
            ['outages', 0, 'id', null], ['outages', 0, 'severity', 'checking'],
            ['outages', 0, 'resolvedAt', false], ['outages', 0, 'updates', (object)[]],
            ['outages', 0, 'publishedAt', null],
        ] as [$list, $index, $key, $value]) {
            $data = $snapshot->toArray();
            if ($index === null) {
                $data[$list][$key] = $value;
            } else {
                $data[$list][$index][$key] = $value;
            }
            $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
        }
        foreach ([['at', '1000'], ['source', 'private'], ['text', null]] as [$key, $value]) {
            $data = $snapshot->toArray();
            $data['outages'][0]['updates'][0][$key] = $value;
            $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
        }
        foreach (['components', 'candidates', 'outages'] as $list) {
            foreach (array_keys($snapshot->toArray()[$list][0]) as $key) {
                $data = $snapshot->toArray();
                unset($data[$list][0][$key]);
                $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
            }
        }
        $data = $snapshot->toArray();
        $data['nodeId'] = 'private';
        $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
        $data = $snapshot->toArray();
        $data['outages'][0]['updates'][0]['requestId'] = 'private';
        $invalid[] = json_encode($data, JSON_THROW_ON_ERROR);
        foreach ($invalid as $badJson) {
            FsPath::write($this->path . '/status.json', $badJson);
            self::assertNull((new StatusPublicFiles())->restore(), $badJson);
            self::assertSame($snapshot, $files->restore(), 'Known history must survive failed reads');
            self::assertNull($files->heartbeat(999999));
        }
        FsPath::delete($this->path . '/status.json');
        self::assertNull((new StatusPublicFiles())->restore());
        self::assertSame($snapshot, $files->restore());
        FsPath::write($this->path . '/status.json', $json);
        self::assertSame($snapshot->toArray(), $files->restore()->toArray());
    }

    public function testStrictHeartbeatRecoveryAndColdFreezeUseOnlyPublicFiles(): void
    {
        $snapshot = $this->publicSnapshot();
        $files = new StatusPublicFiles();
        $this->publish($files, $snapshot);
        foreach (['{', 'null', '[]', '{}',
            '{"schemaVersion":5,"revision":"first","aliveAt":1000}',
            '{"schemaVersion":3,"revision":"first","aliveAt":1000}',
            '{"schemaVersion":4,"revision":"other","aliveAt":1000}',
            '{"schemaVersion":4,"revision":"","aliveAt":1000}',
            '{"schemaVersion":4,"revision":"first","aliveAt":"1000"}',
            '{"schemaVersion":4,"revision":"first","aliveAt":-1}',
            '{"schemaVersion":4,"revision":"first","aliveAt":1.5}',
            '{"schemaVersion":4,"revision":"first"}',
            '{"schemaVersion":4,"revision":"first","aliveAt":1000,"pid":42}',
        ] as $badJson) {
            FsPath::write($this->path . '/heartbeat.json', $badJson);
            self::assertNull((new StatusPublicFiles())->restore(), $badJson);
        }
        FsPath::delete($this->path . '/heartbeat.json');
        self::assertNull((new StatusPublicFiles())->restore());
        FsPath::write($this->path . '/heartbeat.json', '{"schemaVersion":4,"revision":"first","aliveAt":1000}');
        $database = Hilos::$db;
        $settings = Hilos::$setting;
        $runtime = Hilos::$rt;
        Hilos::$db = null;
        Hilos::$setting = null;
        try {
            $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
            $cold = new StatusPublicFiles();
            $restored = $cold->restore();
            self::assertSame($snapshot->toArray(), $restored->toArray());
            $maintenance = $restored->withCurrent(StatusSnapshot::read(), 'frozen', 2000, self::OBSERVED_SINCE);
            self::assertSame(['maintenance', 'maintenance'], array_column($maintenance->toArray()['components'], 'state'));
            $this->publish($cold, $maintenance, 2000);
            self::assertSame($snapshot->toArray()['outages'], $this->readStatus()['outages']);
            self::assertSame(32000, $cold->heartbeat(32000)->aliveAt);
            Hilos::$rt = null;
            $unknown = $cold->getSnapshot()->withCurrent(StatusSnapshot::read(), 'unknown', 33000, self::OBSERVED_SINCE);
            $this->publish($cold, $unknown, 33000);
            self::assertSame(['unknown', 'unknown'], array_column($this->readStatus()['components'], 'state'));
            self::assertSame($snapshot->toArray()['outages'], $this->readStatus()['outages']);
            self::assertSame($snapshot->toArray()['scheduledWorks'], $this->readStatus()['scheduledWorks']);
            self::assertSame($snapshot->toArray()['maintenancePeriods'], $this->readStatus()['maintenancePeriods']);
        } finally {
            Hilos::$db = $database;
            Hilos::$setting = $settings;
            Hilos::$rt = $runtime;
        }
    }

    public function testColdOwnerPublishesAndHeartbeatsInEveryFreezePhaseWithoutDatabaseOrSettings(): void
    {
        $snapshot = $this->publicSnapshot();
        $database = Hilos::$db;
        $settings = Hilos::$setting;
        putenv('STATUS_POLL_INTERVAL_SECONDS=7');
        putenv('STATUS_STALE_AFTER_SECONDS=1');
        Hilos::$env = new EnvAccessor();
        Hilos::$db = null;
        Hilos::$setting = null;
        try {
            foreach ([ProtectedModeRuntime::PHASE_ACTIVATING, ProtectedModeRuntime::PHASE_ACTIVE,
                ProtectedModeRuntime::PHASE_VERIFYING, ProtectedModeRuntime::PHASE_DEACTIVATING] as $phase) {
                $this->publish(new StatusPublicFiles(), $snapshot);
                $this->runtime->phase($phase);
                $this->drain();
                $this->owner->onStart();
                $first = $this->readStatus();
                $heartbeat = $this->readHeartbeat();
                self::assertSame(['maintenance', 'maintenance'], array_column($first['components'], 'state'), $phase);
                self::assertSame([], $first['candidates']);
                self::assertSame($snapshot->toArray()['outages'], $first['outages']);
                self::assertSame($snapshot->toArray()['scheduledWorks'], $first['scheduledWorks']);
                self::assertSame($snapshot->toArray()['maintenancePeriods'], $first['maintenancePeriods']);
                self::assertSame(['pollIntervalSeconds' => 7, 'staleAfterSeconds' => 1], $first['config']);
                self::assertSame($first['revision'], $heartbeat['revision']);
                $this->owner->tickAt($heartbeat['aliveAt'] + 334);
                self::assertSame($first, $this->readStatus(), 'Heartbeat must retain revision and generatedAt');
                self::assertSame($heartbeat['aliveAt'] + 334, $this->readHeartbeat()['aliveAt']);
                $this->owner->onStop();
                $hints = $this->drain();
                if ($phase === ProtectedModeRuntime::PHASE_ACTIVATING) {
                    $sync = array_shift($hints);
                    self::assertSame(SignalConstants::RT_SYNC_UPDATED, $sync->signalName->getName());
                    self::assertInstanceOf(RtSyncUpdatedSignalData::class, $sync->data);
                    self::assertSame(HilosStatusMaintenance::RT_COLLECTION, $sync->data->collectionKey);
                    self::assertSame(HilosStatusMaintenance::CURRENT, $sync->data->stateId);
                    self::assertSame(['active' => true], $sync->data->row);
                }
                self::assertCount(2, $hints);
                foreach ($hints as $hint) {
                    self::assertSame(HilosSignalConstants::STATUS_FILES_CHANGED, $hint->signalName->getName());
                    self::assertSame(SignalTypeConstants::WS_ALL_CONNECTED, $hint->signalType->getType());
                    self::assertSame([], $hint->data->data->toArray());
                }
                WireContract::read('frame/status_files_changed.json')->prove([
                    'published' => static function (WireContractCase $case) use ($hints): void {
                        foreach ($hints as $hint) {
                            $case->assertSent(WireContractServer::frame($hint));
                        }
                    },
                ]);
            }
        } finally {
            Hilos::$db = $database;
            Hilos::$setting = $settings;
        }
    }

    public function testColdOwnerRefusesATornPairAndUnknownRuntimeNeverInventsMaintenance(): void
    {
        $this->publish(new StatusPublicFiles(), $this->publicSnapshot());
        FsPath::write($this->path . '/heartbeat.json', '{"schemaVersion":1,"revision":"other","aliveAt":1000}');
        $database = Hilos::$db;
        $settings = Hilos::$setting;
        $runtime = Hilos::$rt;
        Hilos::$db = null;
        Hilos::$setting = null;
        Hilos::$rt = null;
        try {
            $this->owner->onStart();
            $first = $this->readStatus();
            self::assertSame(['unknown', 'unknown'], array_column($first['components'], 'state'));
            self::assertSame([], $first['outages']);
            self::assertSame([], $first['candidates']);
            $at = $this->readHeartbeat()['aliveAt'];
            $this->owner->tickAt($at + 30000);
            self::assertSame($first, $this->readStatus());
            self::assertSame($at + 30000, $this->readHeartbeat()['aliveAt']);
            $this->owner->onStop();
            FsPath::delete($this->path . '/status.json');
            FsPath::delete($this->path . '/heartbeat.json');
            Hilos::$rt = $runtime;
            $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
            $this->owner->onStart();
            self::assertSame(['maintenance', 'maintenance'], array_column($this->readStatus()['components'], 'state'));
            self::assertSame([], $this->readStatus()['outages']);
            $this->owner->onStop();
        } finally {
            Hilos::$db = $database;
            Hilos::$setting = $settings;
            Hilos::$rt = $runtime;
        }
    }

    public function testDetachedArchiveExpiresWithoutEventsAndLargeCopiesStayBounded(): void
    {
        $snapshot = $this->publicSnapshot();
        $now = TimeHelper::nowMs();
        $expired = StatusPublicOutage::fromArray([
            'id' => 'expired', 'componentKey' => 'alpha', 'severity' => 'major_outage',
            'detectedAt' => 1, 'publishedAt' => 2, 'resolvedAt' => $now - 90 * 86400000,
            'updates' => [],
        ]);
        $this->publish(new StatusPublicFiles(), $snapshot->withOutages([$expired, ...array_fill(0, 70, $snapshot->outages[0])]));
        $database = Hilos::$db;
        Hilos::$db = null;
        $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
        try {
            $this->owner->onStart();
            self::assertSame('first', $this->readStatus()['revision'], 'A partial detached copy cannot replace the old file');
            $at = TimeHelper::nowMs();
            for ($step = 0; $step < 30; ++$step) {
                $this->owner->tickAt($at + $step);
            }
            self::assertCount(70, $this->readStatus()['outages']);
            self::assertNotContains('expired', array_column($this->readStatus()['outages'], 'id'));
            $this->owner->onStop();
        } finally {
            Hilos::$db = $database;
        }
    }

    public function testLegacyPairRestoresOutagesAndMigratesOnlyAsAWholePair(): void
    {
        $snapshot = $this->publicSnapshot()->withMaintenance([], []);
        $legacy = $this->legacyFields($snapshot, 1);
        FsPath::write($this->path . '/status.json', json_encode($legacy, JSON_THROW_ON_ERROR));
        FsPath::write($this->path . '/heartbeat.json', '{"schemaVersion":1,"revision":"first","aliveAt":1000}');
        $files = new StatusPublicFiles();
        $restored = $files->restore();
        self::assertSame(serialize($this->withoutMoments($snapshot, 1)), serialize($restored));
        self::assertSame(1, $restored->sourceSchemaVersion);
        self::assertSame($snapshot->outages[0]->toArray(), $restored->outages[0]->toArray());
        self::assertNull($files->heartbeat(999999), 'A v4 heartbeat cannot be paired with legacy status bytes');
        $this->publish($files, $restored->withCurrent(StatusSnapshot::read(), 'second', 2000, self::OBSERVED_SINCE), 2000);
        self::assertSame(4, $this->readStatus()['schemaVersion']);
        self::assertSame(4, $this->readHeartbeat()['schemaVersion']);
        self::assertSame(self::OBSERVED_SINCE, array_column($this->readStatus()['components'], 'observedSince', 'componentKey'));
        foreach ([[1, 2], [2, 1]] as [$statusVersion, $heartbeatVersion]) {
            $legacy['schemaVersion'] = $statusVersion;
            FsPath::write($this->path . '/status.json', json_encode($legacy, JSON_THROW_ON_ERROR));
            FsPath::write($this->path . '/heartbeat.json', json_encode([
                'schemaVersion' => $heartbeatVersion, 'revision' => 'first', 'aliveAt' => 2000,
            ], JSON_THROW_ON_ERROR));
            self::assertNull((new StatusPublicFiles())->restore(), 'Both revision and schema version must agree');
        }
        $legacy['schemaVersion'] = 1;
        $legacy['scheduledWorks'] = $this->publicSnapshot()->toArray()['scheduledWorks'];
        $this->expectException(StatusException::class);
        StatusPublicSnapshot::fromJson(json_encode($legacy, JSON_THROW_ON_ERROR));
    }

    /** A copy of a v1-v3 pair would carry no start of observation; the gap waits for the owner's whole v4 pair instead. */
    public function testGapOverALegacyPairStartsNoCopyAndClosesInTheOwnersWholeV4Pair(): void
    {
        FsPath::write($this->path . '/status.json', json_encode($this->legacyFields($this->publicSnapshot('legacy'), 3), JSON_THROW_ON_ERROR));
        FsPath::write($this->path . '/heartbeat.json', '{"schemaVersion":3,"revision":"legacy","aliveAt":1000}');
        $files = new StatusPublicFiles();
        $restored = $files->restore();
        self::assertNull($files->advance(121001), 'A stale legacy pair starts a gap without failing a copy of itself');
        self::assertFalse($files->isPublishing(), 'No copy of the legacy pair is being written');
        $open = $files->getSilenceObservation();
        self::assertSame(1000, $open->startedAt);
        self::assertNull($open->endedAt);
        self::assertSame('legacy', $this->readStatus()['revision']);
        $this->publish($files, $restored->withCurrent(StatusSnapshot::read(), 'whole', 130000, self::OBSERVED_SINCE), 130000);
        self::assertSame(4, $this->readStatus()['schemaVersion']);
        self::assertSame(4, $this->readHeartbeat()['schemaVersion']);
        self::assertSame([['id' => $open->id, 'startedAt' => 1000, 'endedAt' => 130000]], $this->readStatus()['silencePeriods']);
    }

    public function testV4RoundtripPreservesBothSetsAndRejectsUnprovenRelationsAndMoments(): void
    {
        $snapshot = $this->publicSnapshot();
        $fields = $snapshot->toArray();
        self::assertSame($fields, StatusPublicSnapshot::fromJson(json_encode($fields, JSON_THROW_ON_ERROR))->toArray());
        self::assertSame($fields['scheduledWorks'], $snapshot->withOutages([])->toArray()['scheduledWorks']);
        self::assertSame($fields['maintenancePeriods'], $snapshot->withOutages([])->toArray()['maintenancePeriods']);
        $changed = $snapshot->withCurrent(StatusSnapshot::read(), 'new', 2000, self::OBSERVED_SINCE)->toArray();
        self::assertSame($fields['scheduledWorks'], $changed['scheduledWorks']);
        self::assertSame($fields['maintenancePeriods'], $changed['maintenancePeriods']);
        foreach (['scheduledWorks', 'maintenancePeriods'] as $list) {
            foreach (array_keys($fields[$list][0]) as $key) {
                $invalid = $fields;
                unset($invalid[$list][0][$key]);
                try {
                    StatusPublicSnapshot::fromJson(json_encode($invalid, JSON_THROW_ON_ERROR));
                    self::fail('Missing required field ' . $list . '.' . $key);
                } catch (StatusException) {
                    self::assertArrayNotHasKey($key, $invalid[$list][0]);
                }
            }
        }
        foreach ([
            ['scheduledWorks', 'startsAt', '500'], ['scheduledWorks', 'endsAt', 1.5],
            ['scheduledWorks', 'endsAt', 500], ['scheduledWorks', 'componentKeys', ['alpha', 'alpha']],
            ['scheduledWorks', 'node', 'private'], ['maintenancePeriods', 'phase', 'private'],
            ['maintenancePeriods', 'workId', 12], ['maintenancePeriods', 'announcementKnown', false],
            ['maintenancePeriods', 'announcementKnown', null], ['maintenancePeriods', 'lastObservedAt', 599],
            ['maintenancePeriods', 'completionObservedAt', 899], ['maintenancePeriods', 'endedAt', 1000],
        ] as [$list, $key, $value]) {
            $invalid = $fields;
            $invalid[$list][0][$key] = $value;
            try {
                StatusPublicSnapshot::fromJson(json_encode($invalid, JSON_THROW_ON_ERROR));
                self::fail('Invalid public field ' . $list . '.' . $key);
            } catch (StatusException) {
                self::assertNotSame($fields, $invalid);
            }
        }
        foreach ([false, true] as $known) {
            $unknown = new StatusPublicMaintenancePeriod('unknown', null, $known, 'Maintenance', [], 100, 200, null, 500);
            self::assertNull($unknown->endedAt);
            self::assertSame(500, $unknown->completionObservedAt);
        }
    }

    public function testLargeWorkAndPeriodListsStreamWithoutReplacingTheOldPairEarly(): void
    {
        $snapshot = $this->publicSnapshot();
        $large = $snapshot->withMaintenance(array_fill(0, 257, $snapshot->scheduledWorks[0]), array_fill(0, 257, $snapshot->maintenancePeriods[0]));
        $files = new StatusPublicFiles();
        $this->publish($files, $snapshot);
        $files->begin($large);
        $receipt = null;
        for ($steps = 0; $steps < 30 && $receipt === null; ++$steps) {
            $receipt = $files->advance(2000);
            if ($receipt === null) {
                self::assertSame($snapshot->toArray(), $this->readStatus());
                self::assertSame(1000, $this->readHeartbeat()['aliveAt']);
                $temps = array_values(array_filter(Hilos::$fs->status->entries(), static fn(string $name): bool => str_ends_with($name, '.tmp')));
                $prefix = Hilos::$fs->status[$temps[0]]->read();
                self::assertLessThanOrEqual(($steps + 1) * 64, substr_count($prefix, '"id":'));
            }
        }
        self::assertNotNull($receipt);
        self::assertGreaterThan(8, $steps);
        self::assertSame($large->toArray(), $this->readStatus());
        self::assertSame($large->toArray(), (new StatusPublicFiles())->restore()->toArray());
    }

    public function testDetachedMaintenanceRetentionUsesCompletionKnowledgeWithoutDatabaseAccess(): void
    {
        $now = 1800000000000;
        $since = $now - 90 * 86400000;
        $work = new StatusPublicWork('work', 'Upgrade', null, ['alpha'], 100, 200);
        $periods = [
            new StatusPublicMaintenancePeriod('active-old', 'work', true, 'Active', ['alpha'], 100, 200, null, null),
            new StatusPublicMaintenancePeriod('observed-edge', null, false, 'Unknown end', ['alpha'], 100, 200, null, $since),
            new StatusPublicMaintenancePeriod('exact-edge', null, true, 'Exact end', ['alpha'], 100, 200, $since, $since),
            new StatusPublicMaintenancePeriod('expired', null, true, 'Expired', ['alpha'], 100, 200, null, $since - 1),
        ];
        $snapshot = new StatusPublicSnapshot('retention', $now, 30, 120, [], [], [], [$work], $periods);
        $database = Hilos::$db;
        $settings = Hilos::$setting;
        $runtime = Hilos::$rt;
        Hilos::$db = null;
        Hilos::$setting = null;
        Hilos::$rt = null;
        try {
            $builder = new StatusPublicSnapshotBuilder();
            $builder->beginDetached($snapshot);
            $builder->advance();
            self::assertTrue($builder->isReady());
            self::assertSame(['active-old', 'observed-edge', 'exact-edge'], array_column(
                $builder->getSnapshot()->toArray()['maintenancePeriods'], 'id',
            ));
            self::assertSame([$work], $builder->getSnapshot()->scheduledWorks);
            self::assertSame($now + 1, $builder->getNextHistoryExpiryAt());
            $builder->beginDetached(new StatusPublicSnapshot('later', $now + 1, 30, 120, [], [], [], [$work], $periods));
            $builder->advance();
            self::assertSame(['active-old'], array_column($builder->getSnapshot()->toArray()['maintenancePeriods'], 'id'));
            self::assertNull($builder->getNextHistoryExpiryAt());
            $builder->beginDetached($snapshot->withMaintenance([$work], []));
            $builder->advance();
            self::assertSame([], $builder->getSnapshot()->scheduledWorks, 'An expired announcement needs an actual active relation');
        } finally {
            Hilos::$db = $database;
            Hilos::$setting = $settings;
            Hilos::$rt = $runtime;
        }
    }

    public function testStrictThresholdAndLiveGapUseOnlyTheLastSuccessfulHeartbeat(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot(), 1000);
        self::assertSame(121000, $files->heartbeat(121000)->aliveAt, 'Exactly the threshold is still live');
        self::assertNull($files->heartbeat(241001));
        $open = $files->getSilenceObservation();
        self::assertSame(121000, $open->startedAt);
        self::assertNull($open->endedAt);
        self::assertSame(121000, $this->readHeartbeat()['aliveAt']);
        $receipt = $files->advance(241002);
        self::assertSame(241002, $receipt->aliveAt);
        self::assertSame([['id' => $open->id, 'startedAt' => 121000, 'endedAt' => 241002]], $this->readStatus()['silencePeriods']);
        self::assertSame($this->readStatus(), $files->getSnapshot()->toArray());
        self::assertNull(new StatusSilenceObservationStore()->load($open->id . '.json')->endedAt,
            'The receipt, rather than an attempted end, closes transit on the next persistence pass');
        $files->advanceSilenceRecovery();
        self::assertSame(241002, new StatusSilenceObservationStore()->load($open->id . '.json')->endedAt);
    }

    public function testColdRestartClosesOnePendingIdentityAndReceiptCrashRecoversItsExactEnd(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot(), 1000);
        self::assertNull($files->heartbeat(121001));
        $open = $files->getSilenceObservation();
        $files->cancel();
        $cold = new StatusPublicFiles();
        $cold->restore();
        $receipt = $cold->advance(130000);
        self::assertSame(130000, $receipt->aliveAt);
        self::assertSame($open->id, $this->readStatus()['silencePeriods'][0]['id']);
        // Simulate death immediately after the pair rename, before private closure persistence.
        $restarted = new StatusPublicFiles();
        $restarted->restore();
        $restarted->advanceSilenceRecovery();
        self::assertNull($restarted->getSilenceObservation());
        self::assertSame(130000, $restarted->getClosedSilenceObservations()[0]->endedAt);
        self::assertSame(130000, new StatusSilenceObservationStore()->load($open->id . '.json')->endedAt);
        self::assertSame(160000, $restarted->heartbeat(160000)->aliveAt);
        self::assertCount(1, $this->readStatus()['silencePeriods']);
    }

    /**
     * The status rename before a refused heartbeat is shorter than a stand tick. The real
     * file-failure seam captures those bytes for a reader whose second read follows retry.
     */
    public function testFailedHeartbeatRebuildsTheClosingBoundaryAndPendingRemainsOpen(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot(), 1000);
        $files->heartbeat(121001);
        $open = $files->getSilenceObservation();
        rename($this->path . '/heartbeat.json', $this->path . '/saved-heartbeat');
        mkdir($this->path . '/heartbeat.json');
        try {
            $files->advance(130000);
            self::fail('The heartbeat installation must fail');
        } catch (StatusException) {
            self::assertSame(130000, $this->readStatus()['silencePeriods'][0]['endedAt']);
            self::assertNull(new StatusSilenceObservationStore()->load($open->id . '.json')->endedAt);
            self::assertSame([], $files->getSnapshot()->silencePeriods);
        }
        $statusA = Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read();
        $snapshotA = StatusPublicSnapshot::fromJson($statusA);
        self::assertSame($open->id, $files->getSilenceObservation()->id);
        self::assertNull($files->getSilenceObservation()->endedAt);
        self::assertSame([['id' => $open->id, 'startedAt' => 1000, 'endedAt' => 130000]], $snapshotA->toArray()['silencePeriods']);
        rmdir($this->path . '/heartbeat.json');
        rename($this->path . '/saved-heartbeat', $this->path . '/heartbeat.json');
        $receipt = $files->advance(140000);
        self::assertSame(140000, $receipt->aliveAt);
        $statusB = Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read();
        $snapshotB = StatusPublicSnapshot::fromJson($statusB);
        self::assertSame([['id' => $open->id, 'startedAt' => 1000, 'endedAt' => 140000]], $snapshotB->toArray()['silencePeriods']);
        $expectedB = $snapshotA->toArray();
        $expectedB['revision'] = $receipt->revision;
        $expectedB['silencePeriods'][0]['endedAt'] = 140000;
        self::assertSame($expectedB, $snapshotB->toArray(), 'Retry preserves every other detached snapshot value');
        self::assertSame($snapshotB->revision, $receipt->revision);
        self::assertSame($receipt->toArray(), $this->readHeartbeat());
        self::assertSame($snapshotB->toArray(), $files->getSnapshot()->toArray());
        self::assertSame(140000, $files->getSilenceObservation()->endedAt);

        // These are the exact bytes a reader can combine across the two atomic installs.
        FsPath::write(Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->getPath(), $statusA);
        $mixed = new StatusPublicFiles();
        self::assertNull($mixed->restore(), 'Status A and heartbeat B must not pass the coherent-pair boundary');
        self::assertNotSame($snapshotA->revision, $receipt->revision, 'A changed closing end needs a new content revision');
        $mixed->advanceSilenceRecovery();
        self::assertSame($open->id, $mixed->getSilenceObservation()->id);
        self::assertNull($mixed->getSilenceObservation()->endedAt);
        self::assertSame([], $mixed->getClosedSilenceObservations());

        FsPath::write(Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->getPath(), $statusB);
        $recovered = new StatusPublicFiles();
        self::assertSame($snapshotB->toArray(), $recovered->restore()->toArray());
        $recovered->advanceSilenceRecovery();
        self::assertNull($recovered->getSilenceObservation());
        self::assertSame([['id' => $open->id, 'startedAt' => 1000, 'endedAt' => 140000]], array_map(
            static fn(StatusSilenceObservation $observation): array => $observation->toPublicPeriod()->toArray(),
            $recovered->getClosedSilenceObservations(),
        ));
        self::assertSame(140000, new StatusSilenceObservationStore()->load($open->id . '.json')->endedAt);
        self::assertSame($receipt->revision, $recovered->heartbeat(170000)->revision);
        self::assertSame($statusB, Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read(),
            'A later heartbeat does not change the closed gap or content revision');
    }

    public function testPendingSaveFailureBlocksFreshHeartbeatAndKeepsTheSameIdentityOnRetry(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot(), 1000);
        FsPath::write($this->path . '/' . StatusSilenceObservationStore::DIRECTORY, 'unavailable');
        try {
            $files->heartbeat(121001);
            self::fail('A missing durable pending fact must block publication');
        } catch (StatusException) {
            self::assertSame(1000, $this->readHeartbeat()['aliveAt']);
        }
        $id = $files->getSilenceObservation()->id;
        FsPath::delete($this->path . '/' . StatusSilenceObservationStore::DIRECTORY);
        self::assertSame(130000, $files->advance(130000)->aliveAt);
        self::assertSame($id, $this->readStatus()['silencePeriods'][0]['id']);
    }

    public function testLargeSilenceArchiveStaysBoundedAndFinalEndUsesTheInstallationPass(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot(), 1000);
        $periods = [];
        for ($index = 0; $index < 1024; ++$index) {
            $periods[] = new StatusPublicSilencePeriod(str_pad(dechex($index), 32, '0', STR_PAD_LEFT), -2000 + $index, -1999 + $index);
        }
        $files->begin($this->publicSnapshot('large')->withSilencePeriods($periods));
        self::assertNull($files->advance(121001));
        self::assertSame('first', $this->readStatus()['revision']);
        $receipt = null;
        for ($step = 1; $step < 100 && $receipt === null; ++$step) {
            $receipt = $files->advance(121001 + $step);
        }
        self::assertGreaterThan(10, $step);
        self::assertNotNull($receipt);
        $status = $this->readStatus();
        self::assertCount(1025, $status['silencePeriods']);
        self::assertSame($receipt->aliveAt, $status['silencePeriods'][1024]['endedAt']);
        self::assertSame($status, $files->getSnapshot()->toArray());
        self::assertSame($status, StatusPublicSnapshot::fromJson(json_encode($status, JSON_THROW_ON_ERROR))->toArray());
    }

    public function testTheReservedEndMaySitInsideTheOrderedArchiveAndAFreshLeaderCreatesNoGap(): void
    {
        $periods = [new StatusPublicSilencePeriod(str_repeat('a', 32), 0, 1),
            new StatusPublicSilencePeriod(str_repeat('b', 32), 2000, 3000)];
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot()->withSilencePeriods($periods), 200000);
        $freshOwner = new StatusPublicFiles();
        $freshOwner->restore();
        $freshOwner->advanceSilenceRecovery();
        self::assertSame(230000, $freshOwner->heartbeat(230000)->aliveAt);
        self::assertCount(2, $this->readStatus()['silencePeriods'], 'A fresh shared heartbeat is not a gap');
        $freshOwner->publishAgedHeartbeat(1000);
        $freshOwner->heartbeat(121001);
        $receipt = $freshOwner->advance(130000);
        self::assertSame([0, 1000, 2000], array_column($this->readStatus()['silencePeriods'], 'startedAt'));
        self::assertSame($receipt->aliveAt, $this->readStatus()['silencePeriods'][1]['endedAt']);
        self::assertSame($this->readStatus(), StatusPublicSnapshot::fromJson(
            Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read(),
        )->toArray());
    }

    public function testColdGapWaitsForTheLargeCurrentFreezeOverlayBeforeAnyFreshHeartbeat(): void
    {
        $now = TimeHelper::nowMs();
        $periods = [];
        for ($index = 0; $index < 128; ++$index) {
            $periods[] = new StatusPublicSilencePeriod(str_pad(dechex($index), 32, '0', STR_PAD_LEFT), $now - 400000, $now - 300000);
        }
        $this->publish(new StatusPublicFiles(), $this->publicSnapshot()->withSilencePeriods($periods), $now - 121001);
        $this->runtime->phase(ProtectedModeRuntime::PHASE_ACTIVE);
        $database = Hilos::$db;
        Hilos::$db = null;
        try {
            $this->owner->onStart();
            self::assertSame($now - 121001, $this->readHeartbeat()['aliveAt']);
            for ($tick = 0; $tick < 100 && $this->readHeartbeat()['aliveAt'] === $now - 121001; ++$tick) {
                $this->owner->tickAt($now + $tick);
            }
            self::assertGreaterThan(1, $tick);
            self::assertSame(['maintenance', 'maintenance'], array_column($this->readStatus()['components'], 'state'));
            self::assertSame($this->readHeartbeat()['aliveAt'], $this->readStatus()['silencePeriods'][128]['endedAt']);
        } finally {
            Hilos::$db = $database;
        }
    }

    public function testDamagedTransitIsRetriedAndNeverSkippedPastTheDiscoveryCursor(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot(), 1000);
        $store = new StatusSilenceObservationStore();
        $fact = new StatusSilenceObservation(str_repeat('c', 32), 0, 1);
        $store->save($fact);
        $path = $this->path . '/' . StatusSilenceObservationStore::DIRECTORY . '/' . $fact->id . '.json';
        FsPath::write($path, 'damaged');
        $cold = new StatusPublicFiles();
        $cold->restore();
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            try {
                $cold->advance(121001);
                self::fail('Damaged transit must remain a bounded retry, never a skipped record');
            } catch (StatusException) {
                self::assertSame(1000, $this->readHeartbeat()['aliveAt']);
                self::assertNull($cold->heartbeat(121001));
            }
        }
        FsPath::write($path, json_encode($fact->toArray(), JSON_THROW_ON_ERROR));
        self::assertSame(130000, $cold->advance(130000)->aliveAt);
        self::assertSame($fact->id, $cold->getClosedSilenceObservations()[0]->id);
    }

    public function testV3SilenceKeysSignedMomentsOrderUniquenessAndAllSnapshotCopies(): void
    {
        $periods = [new StatusPublicSilencePeriod(str_repeat('a', 32), -2000, -1000)];
        $snapshot = $this->publicSnapshot()->withSilencePeriods($periods);
        self::assertSame($periods, $snapshot->withCurrent(StatusSnapshot::read(), 'current', 2000, self::OBSERVED_SINCE)->silencePeriods);
        self::assertSame($periods, $snapshot->withOutages([])->silencePeriods);
        self::assertSame($periods, $snapshot->withMaintenance([], [])->silencePeriods);
        self::assertEquals($snapshot, StatusPublicSnapshot::fromJson(json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR)));
        foreach ([null, (object)[], [['id' => str_repeat('a', 32), 'startedAt' => 1, 'endedAt' => null]],
            [$periods[0]->toArray(), $periods[0]->toArray()],
            [['id' => str_repeat('b', 32), 'startedAt' => -1, 'endedAt' => 0], $periods[0]->toArray()],
        ] as $bad) {
            $data = $snapshot->toArray();
            $data['silencePeriods'] = $bad;
            try {
                StatusPublicSnapshot::fromJson(json_encode($data, JSON_THROW_ON_ERROR));
                self::fail('Invalid silence contract must refuse');
            } catch (StatusException) {
                self::assertTrue(true);
            }
        }
        foreach ([1, 2, 3] as $version) {
            $source = $version === 1 ? new StatusPublicSnapshot('legacy', 1000, 30, 120, [], [], []) : $this->publicSnapshot('legacy');
            $source = $version === 3 ? $source->withSilencePeriods($periods) : $source;
            FsPath::write($this->path . '/status.json', json_encode($this->legacyFields($source, $version), JSON_THROW_ON_ERROR));
            FsPath::write($this->path . '/heartbeat.json', json_encode([
                'schemaVersion' => $version, 'revision' => 'legacy', 'aliveAt' => 1000,
            ], JSON_THROW_ON_ERROR));
            $files = new StatusPublicFiles();
            $restored = $files->restore();
            self::assertSame($version, $restored->sourceSchemaVersion);
            self::assertSame(serialize($version === 3 ? $periods : []), serialize($restored->silencePeriods));
            self::assertSame(
                serialize($this->withoutMoments($source, $version)),
                serialize($restored),
                'A v1-v3 file is read whole, without a moment',
            );
            self::assertNull($files->heartbeat(2000), 'A v4 heartbeat waits for the whole v4 pair');
            $this->publish($files, $restored->withCurrent(StatusSnapshot::read(), 'whole', 2000, self::OBSERVED_SINCE), 2000);
            self::assertSame(4, $this->readStatus()['schemaVersion']);
            self::assertSame(4, $this->readHeartbeat()['schemaVersion']);
            self::assertSame($version === 3 ? [$periods[0]->toArray()] : [], $this->readStatus()['silencePeriods']);
        }
    }

    public function testAComponentWithoutAStartOfObservationIsNeverWritten(): void
    {
        $files = new StatusPublicFiles();
        $this->publish($files, $this->publicSnapshot());
        $before = $this->readHeartbeat();
        $component = new StatusPublicComponent('zeta', 'Zeta API', null, StatusComponentState::OPERATIONAL, null);
        try {
            $component->toArray();
            self::fail('A component read from a v1-v3 file has no moment to write');
        } catch (StatusException) {
            self::assertNull($component->observedSince);
        }
        $files->begin(new StatusPublicSnapshot('momentless', 2000, 30, 120, [$component], [], []));
        try {
            $files->advance(2000);
            self::fail('A component without a moment must refuse the whole status file');
        } catch (StatusException) {
            self::assertSame($before, $this->readHeartbeat());
            self::assertSame('first', $this->readStatus()['revision']);
            self::assertNull($files->heartbeat(999999));
        }
        try {
            (new StatusPublicSnapshot('current', 2000, 30, 120, [], [], []))
                ->withCurrent(StatusSnapshot::read(), 'current', 2000, ['zeta' => 1000]);
            self::fail('Every current component needs its moment');
        } catch (StatusException) {
            self::assertSame('first', $this->readStatus()['revision']);
        }
    }

    /**
     * @param string $command Test-only Status command
     * @param array<string, mixed> $payload Request payload
     * @return array{0: CommandReplyDTO, 1: list<object>} The owner's one reply, and every other frame it queued
     */
    private function command(string $command, array $payload = []): array
    {
        $this->owner->onSignalCommand(new CommandRequestDTO('cid-status', $command, $payload), 'cli', $command);
        $frames = $this->drain();
        $replies = array_values(array_filter($frames, static fn (object $frame): bool =>
            $frame->signalType->getType() === SignalTypeConstants::COMMAND_REPLY));
        for ($tick = 0; $tick < 100 && $replies === []; ++$tick) {
            $this->owner->tickAt(TimeHelper::nowMs());
            $frames = array_merge($frames, $this->drain());
            $replies = array_values(array_filter($frames, static fn (object $frame): bool =>
                $frame->signalType->getType() === SignalTypeConstants::COMMAND_REPLY));
        }
        self::assertCount(1, $replies);
        self::assertInstanceOf(CommandReplyDTO::class, $replies[0]->data);
        self::assertSame('cid-status', $replies[0]->data->correlationId);
        return [$replies[0]->data, array_values(array_filter($frames, static fn (object $frame): bool =>
            $frame->signalType->getType() !== SignalTypeConstants::COMMAND_REPLY))];
    }

    /** @param list<object> $frames Frames beside a command reply */
    private function assertOneFilesHint(array $frames): void
    {
        self::assertCount(1, $frames);
        self::assertSame(HilosSignalConstants::STATUS_FILES_CHANGED, $frames[0]->signalName->getName());
        self::assertSame(SignalTypeConstants::WS_ALL_CONNECTED, $frames[0]->signalType->getType());
    }

    /**
     * @param string $revision Public generation identity
     * @return StatusPublicSnapshot Complete fixture with every public row type
     */
    private function publicSnapshot(string $revision = 'first'): StatusPublicSnapshot
    {
        return new StatusPublicSnapshot($revision, 1000, 30, 120, [
            new StatusPublicComponent('zeta', 'Zeta API', 'Public endpoints', StatusComponentState::CHECKING, self::OBSERVED_SINCE['zeta']),
            new StatusPublicComponent('alpha', 'Alpha mail', null, StatusComponentState::OPERATIONAL, self::OBSERVED_SINCE['alpha']),
        ], [new StatusPublicCandidate('zeta', 500)], [StatusPublicOutage::fromArray([
            'id' => 'opaque-outage', 'componentKey' => 'alpha', 'severity' => 'major_outage',
            'detectedAt' => 200, 'publishedAt' => 300, 'resolvedAt' => null,
            'updates' => [['at' => 400, 'source' => 'team', 'text' => '<b>Published plain text</b> & waiting.']],
        ])], [new StatusPublicWork('work', 'Upgrade', null, ['alpha'], 500, 1000)], [
            new StatusPublicMaintenancePeriod('period', 'work', true, 'Upgrade', ['alpha'], 600, 900, null, null),
        ]);
    }

    /**
     * @param StatusPublicSnapshot $snapshot Current v4 value
     * @param int $version Older public version to write it as
     * @return array<string, mixed> The same facts as a v1-v3 status.json: no moment, and no silence before v3
     */
    private function legacyFields(StatusPublicSnapshot $snapshot, int $version): array
    {
        $fields = $snapshot->toArray();
        $fields['schemaVersion'] = $version;
        foreach (array_keys($fields['components']) as $index) {
            unset($fields['components'][$index]['observedSince']);
        }
        if ($version < StatusPublicSnapshot::SILENCE_SCHEMA_VERSION) {
            unset($fields['silencePeriods']);
        }
        return $fields;
    }

    /**
     * @param StatusPublicSnapshot $snapshot Current v4 value
     * @param int $version Older public version it was read as
     * @return StatusPublicSnapshot What recovery reads from {@see legacyFields()}
     */
    private function withoutMoments(StatusPublicSnapshot $snapshot, int $version): StatusPublicSnapshot
    {
        return new StatusPublicSnapshot(
            $snapshot->revision, $snapshot->generatedAt, $snapshot->pollIntervalSeconds, $snapshot->staleAfterSeconds,
            array_map(static fn (StatusPublicComponent $component): StatusPublicComponent => new StatusPublicComponent(
                $component->componentKey, $component->name, $component->description, $component->state, null,
            ), $snapshot->components),
            $snapshot->candidates, $snapshot->outages, $snapshot->scheduledWorks, $snapshot->maintenancePeriods, $version,
            $version >= StatusPublicSnapshot::SILENCE_SCHEMA_VERSION ? $snapshot->silencePeriods : [],
        );
    }

    /**
     * @param StatusPublicFiles $files Publisher under test
     * @param StatusPublicSnapshot $snapshot New generation
     * @param int $nowMs Publication moment
     * @return StatusPublicHeartbeat Receipt produced within a finite test budget
     */
    private function publish(StatusPublicFiles $files, StatusPublicSnapshot $snapshot, int $nowMs = 1000): StatusPublicHeartbeat
    {
        $files->begin($snapshot);
        for ($step = 0; $step < 200; ++$step) {
            $receipt = $files->advance($nowMs);
            if ($receipt !== null) {
                self::assertFalse($files->isPublishing());
                return $receipt;
            }
        }
        self::fail('Public generation did not finish');
    }

    /** @return array<string, mixed> Public status decoded as a reader sees it */
    private function readStatus(): array
    {
        return json_decode(Hilos::$fs->status[StatusPublicFiles::STATUS_FILENAME]->read(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> Public heartbeat decoded as a reader sees it */
    private function readHeartbeat(): array
    {
        return json_decode(Hilos::$fs->status[StatusPublicFiles::HEARTBEAT_FILENAME]->read(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param string $path Temporary fixture path; never a production cluster volume
     */
    private function removeTree(string $path): void
    {
        if (is_dir($path)) {
            foreach (FsPath::entries($path) as $name) {
                $this->removeTree($path . '/' . $name);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    }
}

/** Test-only registration of a real isolated cluster directory. */
final class StatusPublicFilesFsContext extends FsContext
{
    /** @param string $path Temporary public volume */
    public function __construct(private readonly string $path)
    {
    }

    /** Registers the reserved status directory with its production cluster scope. */
    public function configure(): void
    {
        $this->registerDirectory(self::STATUS, $this->path, DirectoryScope::CLUSTER);
    }
}

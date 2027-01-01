<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Constants\CommandConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Hilos\AbstractHilosAnalyticsAgent;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsCommandConstants;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisitInputBatch;
use Hilos\Core\Analytics\AnalyticsVisitPublisher;
use Hilos\Core\Analytics\AnalyticsVisitStep;
use Hilos\Core\Analytics\DTO\AnalyticsVisitCommandData;
use Hilos\Core\Exception\ValidationException;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\Sync\DTO\DbSyncSignalDataInterface;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseNames;
use Hilos\Database\View\Collection\DbCollection;
use Hilos\Hilos;
use Hilos\Socket\Command\DTO\CommandReplyDTO;
use Hilos\Socket\Command\DTO\CommandRequestDTO;
use Hilos\Tests\Fixtures\FixtureCleanup;

/** End-to-end integration tests for test:analytics:visit through AbstractHilosAnalyticsAgent and real visit publications. */
final class AnalyticsVisitCommandIntegrationTest extends AnalyticsVisitWriterIntegrationTestCase
{
    private const string NODE = 'west';
    private const int FILE_TS = 1_800_000_000_000;
    private const string ENTRY_A = '0123456789abcdef0123456789abcdef';
    private const string ENTRY_B = 'fedcba9876543210fedcba9876543210';
    private const string ENTRY_C = '11112222333344445555666677778888';
    private const string ENTRY_D = '9999aaaabbbbccccddddeeeeffff0000';
    private const string ACTION_1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ACTION_2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string ACTION_3 = 'cccccccccccccccccccccccccccccccc';
    private const string ACTION_UNPROVEN = 'dddddddddddddddddddddddddddddddd';
    private const string ACTION_ORPHAN = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string RUN_TARGET = '10101010101010101010101010101010';
    private const string RUN_NEIGHBOR = '20202020202020202020202020202020';

    private string $journalRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalRoot = sys_get_temp_dir() . '/hilos-visit-cmd-journal-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->journalRoot)) {
                FixtureCleanup::removeTree($this->journalRoot);
            }
        } finally {
            parent::tearDown();
        }
    }

    /** 1. Waiting before load, real journal rotation and loader, waiting before switch, and ready after publication. */
    public function testWaitingBeforeLoadRotationLoadBeforeSwitchAndReadyAfterPublication(): void
    {
        $expected = [self::expectedAction(self::ENTRY_A, 'Save_Item', 1)];
        $this->assertWaiting($expected);

        $records = [
            ...self::tab('tab-1', 'session-one', 1_000, 1_100, self::RUN_TARGET),
            self::entry(self::ENTRY_A, 'tab-1', 1_005),
            AnalyticsJournalRecord::userAction(self::ACTION_1, 'tab-1', null, 'Save_Item', null, 1_020),
            self::actor(self::ACTION_1, 1_020, 7),
        ];
        $journal = new AnalyticsJournalDirectory($this->journalRoot . '/' . self::NODE, self::NODE);
        $journal->start();
        $lines = array_map(AnalyticsJournalRecord::encode(...), $records);
        self::assertNotContains(null, $lines);
        self::assertNull($journal->append($lines, count($records), self::FILE_TS));
        $this->assertWaiting($expected);

        $file = $journal->rotate(self::FILE_TS + 1);
        self::assertNotNull($file);
        self::assertTrue(AnalyticsJournalDirectory::isReadyName($file));
        $this->assertWaiting($expected);

        $this->loadJournalFile($journal, $file, count($records));
        self::assertSame(1, self::sessionId('session-one'));
        $this->assertWaiting($expected);

        $writer = self::writer();
        $this->assertWaiting($expected);

        $pass = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertSame(AnalyticsVisitStep::More, $pass->step());
        self::assertNull(Database::sql(
            'SELECT `published_generation` FROM `hilos_analytics_visit_head`',
            index: self::PEER,
        )->field('published_generation'));
        $this->assertWaiting($expected);

        self::assertSame(AnalyticsVisitStep::Published, $pass->step());
        self::assertSame(AnalyticsVisitStep::Finished, $pass->step());
        $this->assertReady($expected, 1, 1, 1, 1);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** 2. Two sessions of one person never cross over and never fall back to the person's latest session. */
    public function testTwoSessionsOfSamePersonDoNotCrossOverAndIgnoreLatestSessionFallback(): void
    {
        $writer = self::writer();
        self::load('two-sessions-initial', [
            AnalyticsJournalRecord::browserSessionIdentity('target-session', 'user_id', '7', 1_000),
            ...self::tab('target-tab', 'target-session', 1_000, 1_100),
            self::entry(self::ENTRY_A, 'target-tab', 1_005),
            AnalyticsJournalRecord::browserSessionIdentity('other-session', 'user_id', '7', 5_000),
            ...self::tab('other-tab', 'other-session', 5_000, 5_200),
            self::entry(self::ENTRY_B, 'other-tab', 5_005),
            AnalyticsJournalRecord::userAction(self::ACTION_1, 'other-tab', null, 'Save_Item', null, 5_020),
            self::actor(self::ACTION_1, 5_020, 7),
        ]);
        self::assertSame(1, self::sessionId('target-session'));
        self::assertSame(2, self::sessionId('other-session'));
        self::complete(AnalyticsVisitPublisher::start($writer));

        $targetExpected = [self::expectedAction(self::ENTRY_A, 'Save_Item', 1)];
        $otherExpected = [self::expectedAction(self::ENTRY_B, 'Save_Item', 1)];
        $this->assertReady($otherExpected, 2, 2, 1, 1);
        $this->assertWaiting($targetExpected);
        $this->assertWaiting([self::expectedAction(self::ENTRY_C, 'Save_Item', 1)]);
        $this->assertWaiting([...$targetExpected, ...$otherExpected]);

        self::load('target-action-and-newest-session', [
            AnalyticsJournalRecord::userAction(self::ACTION_2, 'target-tab', null, 'Save_Item', null, 1_050),
            self::actor(self::ACTION_2, 1_050, 7),
            AnalyticsJournalRecord::browserSessionIdentity('newest-session', 'user_id', '7', 9_000),
            ...self::tab('newest-tab', 'newest-session', 9_000, 9_200),
            self::entry(self::ENTRY_C, 'newest-tab', 9_005),
            AnalyticsJournalRecord::userAction(self::ACTION_3, 'newest-tab', null, 'Save_Item', null, 9_020),
            self::actor(self::ACTION_3, 9_020, 7),
        ]);
        self::assertSame(3, self::sessionId('newest-session'));
        $this->assertWaiting($targetExpected);

        self::complete(AnalyticsVisitPublisher::start($writer));
        $this->assertReady($targetExpected, 1, 1, 2, 1);
        $this->assertReady([self::expectedAction(self::ENTRY_C, 'Save_Item', 1)], 3, 3, 2, 1);
        $this->assertWaiting([...$targetExpected, ...$otherExpected]);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** 3. Two tabs, incomplete set, both actions in one visit, exact case, no duplicate action key, and pinned entry key. */
    public function testTwoTabsIncompleteSetExactCaseNoDuplicateActionKeyAndEntryKeyPinnedToFirstConnection(): void
    {
        $writer = self::writer();
        self::load('two-tabs-first-action', [
            ...self::tab('tab-1', 'two-tabs-session', 1_000, 2_000),
            self::entry(self::ENTRY_A, 'tab-1', 1_005),
            self::entry(self::ENTRY_D, 'tab-1', 1_006),
            ...self::tab('tab-2', 'two-tabs-session', 1_200, 2_200),
            self::entry(self::ENTRY_B, 'tab-2', 1_205),
            AnalyticsJournalRecord::userAction(self::ACTION_1, 'tab-1', null, 'First_Step', null, 1_050),
            self::actor(self::ACTION_1, 1_050, 7),
        ]);
        self::assertSame(1, self::sessionId('two-tabs-session'));
        self::complete(AnalyticsVisitPublisher::start($writer));

        $firstOnly = [self::expectedAction(self::ENTRY_A, 'First_Step', 1)];
        $bothTabs = [
            self::expectedAction(self::ENTRY_A, 'First_Step', 1),
            self::expectedAction(self::ENTRY_B, 'Second_Step', 1),
        ];
        $this->assertWaiting($bothTabs);
        $this->assertWaiting([self::expectedAction(self::ENTRY_A, 'first_step', 1)]);
        $this->assertWaiting([
            self::expectedAction(self::ENTRY_A, 'First_Step', 1),
            self::expectedAction(self::ENTRY_D, 'First_Step', 1),
        ]);
        $this->assertReady($firstOnly, 1, 1, 1, 1);

        self::load('two-tabs-second-action', [
            AnalyticsJournalRecord::userAction(self::ACTION_2, 'tab-2', null, 'Second_Step', null, 1_300),
            self::actor(self::ACTION_2, 1_300, 7),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));
        $this->assertReady($bothTabs, 1, 1, 2, 2);

        self::load('reconnect-redelivered-entry-key', [
            ...self::tab('tab-3', 'two-tabs-session', 1_500, 2_500),
            self::entry(self::ENTRY_A, 'tab-3', 1_505),
            self::entry(self::ENTRY_C, 'tab-3', 1_506),
            AnalyticsJournalRecord::userAction(self::ACTION_3, 'tab-3', null, 'Reconnect_Step', null, 1_600),
            self::actor(self::ACTION_3, 1_600, 7),
        ]);
        self::complete(AnalyticsVisitPublisher::start($writer));

        $tabOneId = (int)Database::sql(
            'SELECT `id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ?',
            ['tab-1'],
        )->field('id');
        $pinnedConnectionId = (int)Database::sql(
            'SELECT `ws_connection_id` FROM `hilos_analytics_browser_entry` WHERE `entry_key` = UNHEX(?)',
            [self::ENTRY_A],
        )->field('ws_connection_id');
        self::assertSame($tabOneId, $pinnedConnectionId);

        $this->assertWaiting([self::expectedAction(self::ENTRY_A, 'Reconnect_Step', 1)]);
        $this->assertReady([self::expectedAction(self::ENTRY_C, 'Reconnect_Step', 1)], 1, 1, 3, 1);
        $this->assertReady([
            self::expectedAction(self::ENTRY_A, 'First_Step', 1),
            self::expectedAction(self::ENTRY_C, 'Reconnect_Step', 1),
        ], 1, 1, 3, 2);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** 4. Two visits on one connection with > 50 repeats, keyless occurrence counting, and mixed-visit waiting. */
    public function testTwoVisitsOnOneConnectionWithRepeatedNamePastFiftyAndMixedSetRefusal(): void
    {
        $writer = self::writer();
        $records = [
            ...self::tab('tab-repeat', 'repeat-session', 1_000, 10_000),
            self::entry(self::ENTRY_A, 'tab-repeat', 1_000),
        ];
        for ($i = 1; $i <= 50; ++$i) {
            $key = self::numberedKey($i);
            $records[] = AnalyticsJournalRecord::userAction($key, 'tab-repeat', null, 'Repeated_Action', null, 1_000 + $i);
            $records[] = self::actor($key, 1_000 + $i, null, AnalyticsActionActorKind::Guest);
        }
        $key52 = self::numberedKey(52);
        $records[] = AnalyticsJournalRecord::userAction($key52, 'tab-repeat', null, 'Repeated_Action', null, 1_052);
        $records[] = self::actor($key52, 1_052, null, AnalyticsActionActorKind::Guest);
        $records[] = self::boundary('repeat-session', AnalyticsPersonEvent::SIGN_IN, 2_000, 7);
        $key53 = self::numberedKey(53);
        $key54 = self::numberedKey(54);
        $records[] = AnalyticsJournalRecord::userAction($key53, 'tab-repeat', null, 'Repeated_Action', null, 2_050);
        $records[] = self::actor($key53, 2_050, 7);
        $records[] = AnalyticsJournalRecord::userAction($key54, 'tab-repeat', null, 'Repeated_Action', null, 2_050);
        $records[] = self::actor($key54, 2_050, 7);

        self::load('fifty-plus-repeats', $records);
        self::assertSame(1, self::sessionId('repeat-session'));

        $connectionId = (int)Database::sql(
            'SELECT `id` FROM `hilos_analytics_ws_connection` WHERE `accept_key` = ?',
            ['tab-repeat'],
        )->field('id');
        $actionNameId = (int)Database::sql(
            'SELECT `id` FROM `hilos_analytics_action_name` WHERE CAST(`name` AS BINARY) = CAST(? AS BINARY)',
            ['Repeated_Action'],
        )->field('id');
        Database::sql(
            'INSERT INTO `hilos_analytics_user_action`
                (`action_key`, `ws_connection_id`, `page_session_id`, `action_name_id`, `payload_json_id`, `created_ts`, `page_key`)
             VALUES (NULL, ?, NULL, ?, NULL, ?, NULL)',
            [$connectionId, $actionNameId, 1_051],
        );

        self::complete(AnalyticsVisitPublisher::start($writer));

        $this->assertWaiting([self::expectedAction(self::ENTRY_A, 'Repeated_Action', 51)]);
        $this->assertReady([self::expectedAction(self::ENTRY_A, 'Repeated_Action', 52)], 1, 1, 1, 1);
        $this->assertReady([
            self::expectedAction(self::ENTRY_A, 'Repeated_Action', 1),
            self::expectedAction(self::ENTRY_A, 'Repeated_Action', 52),
        ], 1, 1, 1, 2);
        $this->assertReady([
            self::expectedAction(self::ENTRY_A, 'Repeated_Action', 53),
            self::expectedAction(self::ENTRY_A, 'Repeated_Action', 54),
        ], 1, 2, 1, 2);
        $this->assertWaiting([
            self::expectedAction(self::ENTRY_A, 'Repeated_Action', 52),
            self::expectedAction(self::ENTRY_A, 'Repeated_Action', 53),
        ]);
        $this->assertWaiting([self::expectedAction(self::ENTRY_A, 'Repeated_Action', 55)]);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** 5. Foreign publication, reused version, late session and run inputs, and fresh rebuild for afterGeneration. */
    public function testAfterGenerationForeignPublicationVersionReuseLateSessionAndRunInputsAndFreshRebuild(): void
    {
        $writer = self::writer();
        self::load('target-and-neighbor-initial', [
            ...self::tab('target-tab', 'target-session', 1_000, 1_100, self::RUN_TARGET),
            self::entry(self::ENTRY_A, 'target-tab', 1_005),
            AnalyticsJournalRecord::userAction(self::ACTION_1, 'target-tab', null, 'Save_Item', null, 1_020),
            self::actor(self::ACTION_1, 1_020, 7),
            ...self::tab('neighbor-tab', 'neighbor-session', 1_000, 1_100, self::RUN_NEIGHBOR),
            self::entry(self::ENTRY_B, 'neighbor-tab', 1_005),
            AnalyticsJournalRecord::userAction(self::ACTION_2, 'neighbor-tab', null, 'Neighbor_Step', null, 1_020),
            self::actor(self::ACTION_2, 1_020, 8),
        ]);
        self::assertSame(1, self::sessionId('target-session'));
        self::assertSame(2, self::sessionId('neighbor-session'));
        self::complete(AnalyticsVisitPublisher::start($writer));

        $targetOne = [self::expectedAction(self::ENTRY_A, 'Save_Item', 1)];
        $neighborOne = [self::expectedAction(self::ENTRY_B, 'Neighbor_Step', 1)];
        $this->assertReady($targetOne, 1, 1, 1, 1);
        $this->assertWaiting($targetOne, 1);

        self::load('neighbor-only-update-and-run-end', [
            AnalyticsJournalRecord::userAction(self::ACTION_3, 'neighbor-tab', null, 'Neighbor_Again', null, 1_050),
            self::actor(self::ACTION_3, 1_050, 8),
            AnalyticsJournalRecord::wsRunEnd(self::RUN_NEIGHBOR, 1_500),
        ]);
        $this->assertReady($targetOne, 1, 1, 1, 1);

        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame(1, Hilos::$db->analyticsVisitSnapshots->forSession(1, 2)?->fromGeneration);
        self::assertSame(2, Hilos::$db->analyticsVisitSnapshots->forSession(2, 2)?->fromGeneration);
        $this->assertReady($targetOne, 1, 1, 2, 1);
        $this->assertWaiting($targetOne, 1);

        self::complete(AnalyticsVisitPublisher::start($writer), false);
        $this->assertWaiting($targetOne, 1);

        self::load('target-late-session-input', [
            AnalyticsJournalRecord::wsConnectionOpen('target-live-tab', null, 1_080, self::RUN_TARGET),
            AnalyticsJournalRecord::wsConnectionAttach('target-live-tab', 'target-session', null, null, 1_080),
            AnalyticsJournalRecord::userAction(self::numberedKey(100), 'target-tab', null, 'Save_Item', null, 1_060),
            self::actor(self::numberedKey(100), 1_060, 7),
        ]);
        $this->assertWaiting($targetOne);
        $this->assertReady($neighborOne, 2, 2, 2, 1);

        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame(4, Hilos::$db->analyticsVisitSnapshots->forSession(1, 4)?->fromGeneration);
        self::assertTrue(Hilos::$db->analyticsVisitSnapshots->forSession(1, 4)?->needsLiveness);
        $targetTwo = [
            self::expectedAction(self::ENTRY_A, 'Save_Item', 1),
            self::expectedAction(self::ENTRY_A, 'Save_Item', 2),
        ];
        $this->assertReady($targetTwo, 1, 1, 4, 2, 1);
        $this->assertWaiting($targetTwo, 4);

        self::complete(AnalyticsVisitPublisher::start($writer), false);
        $this->assertWaiting($targetTwo, 4);

        self::load('target-late-run-end', [
            AnalyticsJournalRecord::wsRunEnd(self::RUN_TARGET, 5_000),
        ]);
        $observedInputId = (int)Database::sql('SELECT `through_input_id` FROM `hilos_analytics_visit_head`')->field('through_input_id');
        self::assertNull(Database::sql(
            'SELECT 1 FROM `hilos_analytics_visit_input` WHERE `kind` = ? AND `browser_session_id` = ? AND `id` > ? LIMIT 1',
            [AnalyticsVisitInputBatch::SESSION, 1, $observedInputId],
        )->row());
        $this->assertWaiting($targetTwo);
        $this->assertReady($neighborOne, 2, 2, 4, 1);

        self::complete(AnalyticsVisitPublisher::start($writer));
        self::assertSame(6, Hilos::$db->analyticsVisitSnapshots->forSession(1, 6)?->fromGeneration);
        $this->assertReady($targetTwo, 1, 1, 6, 2, 4);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** 6. Pending move/merge transfers, no snapshot mixing via PEER hook, unproven/unattached attempts, and resolution. */
    public function testPendingTransferNoSnapshotMixingUnprovenOrUnattachedAttemptAndResolution(): void
    {
        $writer = self::writer();
        self::load('transfers-and-unproven-initial', [
            ...self::tab('tab-1', 'session-one', 1_000, 1_200),
            self::entry(self::ENTRY_A, 'tab-1', 1_005),
            AnalyticsJournalRecord::userAction(self::ACTION_1, 'tab-1', null, 'Proven_Action', null, 1_020),
            self::actor(self::ACTION_1, 1_020, 7),
            AnalyticsJournalRecord::userAction(self::ACTION_UNPROVEN, 'tab-1', null, 'Pending_Action', null, 1_040),
            ...self::tab('tab-2', 'session-two', 100_000, 100_200),
            self::entry(self::ENTRY_B, 'tab-2', 100_005),
            AnalyticsJournalRecord::userAction(self::ACTION_2, 'tab-2', null, 'Second_Action', null, 100_020),
            self::actor(self::ACTION_2, 100_020, 7),
            ...self::tab('tab-3', 'session-three', 200_000, 200_200),
            self::entry(self::ENTRY_C, 'tab-3', 200_005),
            AnalyticsJournalRecord::userAction(self::ACTION_3, 'tab-3', null, 'Third_Action', null, 200_020),
            self::actor(self::ACTION_3, 200_020, 7),
            AnalyticsJournalRecord::wsConnectionOpen('tab-orphan', null, 1_000),
            AnalyticsJournalRecord::wsConnectionClose('tab-orphan', 1_200),
            self::entry(self::ENTRY_D, 'tab-orphan', 1_005),
            AnalyticsJournalRecord::userAction(self::ACTION_ORPHAN, 'tab-orphan', null, 'Orphan_Action', null, 1_030),
            self::actor(self::ACTION_ORPHAN, 1_030, 7),
        ]);
        self::assertSame(1, self::sessionId('session-one'));
        self::assertSame(2, self::sessionId('session-two'));
        self::assertSame(3, self::sessionId('session-three'));
        self::complete(AnalyticsVisitPublisher::start($writer));

        $provenOne = [self::expectedAction(self::ENTRY_A, 'Proven_Action', 1)];
        $pendingOne = [self::expectedAction(self::ENTRY_A, 'Pending_Action', 1)];
        $secondOne = [self::expectedAction(self::ENTRY_B, 'Second_Action', 1)];
        $thirdOne = [self::expectedAction(self::ENTRY_C, 'Third_Action', 1)];
        $orphanOne = [self::expectedAction(self::ENTRY_D, 'Orphan_Action', 1)];

        $this->assertWaiting($pendingOne);
        $this->assertWaiting($orphanOne);
        $this->assertReady($provenOne, 1, 1, 1, 1);

        $hookedDb = new class extends HilosDbContext {
            public ?Closure $afterHead = null;

            /**
             * @param string $name Mounted collection
             * @return DbCollection Original collection after the peer commits
             */
            public function __get(string $name): DbCollection
            {
                if ($name === self::analyticsVisitSnapshots && $this->afterHead !== null) {
                    ($this->afterHead)();
                    $this->afterHead = null;
                }

                return parent::__get($name);
            }
        };
        Hilos::$db = $hookedDb;
        $hookedDb->configure();

        $hookedDb->afterHead = static function (): void {
            self::assertTrue(Database::canReadInApplicationTransaction(DatabaseNames::PRIMARY));
            Database::transactionStart(self::PEER);
            try {
                Database::sql(
                    'UPDATE `hilos_analytics_ws_connection` SET `browser_session_id` = 2 WHERE `accept_key` = ?',
                    ['tab-1'],
                    index: self::PEER,
                );
                Database::sql(
                    'INSERT INTO `hilos_analytics_visit_input` (`kind`, `browser_session_id`, `target_session_id`) VALUES (?, 1, 2)',
                    [AnalyticsVisitInputBatch::MOVE],
                    index: self::PEER,
                );
                Database::transactionCommit(self::PEER);
            } finally {
                Database::transactionRollback(self::PEER);
            }
        };

        $this->assertReady($provenOne, 1, 1, 1, 1);
        self::assertNull($hookedDb->afterHead);
        $this->assertWaiting($provenOne);
        $this->assertWaiting($secondOne);
        $this->assertReady($thirdOne, 3, 3, 1, 1);

        self::complete(AnalyticsVisitPublisher::start($writer));
        $this->assertReady($provenOne, 2, 1, 2, 1);

        self::load('merge-and-resolve-links', [
            AnalyticsJournalRecord::browserSessionRename('session-three', 'session-two', 200_300),
            self::actor(self::ACTION_UNPROVEN, 1_040, 7),
            AnalyticsJournalRecord::wsConnectionAttach('tab-orphan', 'session-two', null, null, 1_000),
        ]);
        $this->assertWaiting($provenOne);
        $this->assertWaiting($thirdOne);
        $this->assertWaiting($orphanOne);

        self::complete(AnalyticsVisitPublisher::start($writer));
        $resolvedVisitOne = [
            self::expectedAction(self::ENTRY_A, 'Proven_Action', 1),
            self::expectedAction(self::ENTRY_A, 'Pending_Action', 1),
            self::expectedAction(self::ENTRY_D, 'Orphan_Action', 1),
        ];
        $this->assertReady($resolvedVisitOne, 2, 1, 3, 3);
        $this->assertReady($thirdOne, 2, 3, 3, 1);

        $hookedDb->afterHead = static function (): void {
            Database::sql('DELETE FROM `hilos_analytics_visit_snapshot`', index: self::PEER);
        };
        $this->assertReady($thirdOne, 2, 3, 3, 1);
        self::assertNull($hookedDb->afterHead);
        $this->assertWaiting($thirdOne);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /** 7. Publisher failures with and without a usable publication, safe read errors, and full recovery. */
    public function testFailureWithoutAndWithUsablePublicationSafeReadErrorAndRecovery(): void
    {
        $writer = self::writer();
        $forbidden = [
            self::ENTRY_A,
            self::ENTRY_B,
            'Sensitive_Fixture_Action',
            'Second_Fixture_Action',
            'private-session-token-secret',
            'second-session-secret',
            'hilos_analytics_',
            'SELECT',
            'Exception',
            'incomplete',
        ];
        self::load('failure-first-session', [
            ...self::tab('tab-1', 'private-session-token-secret', 1_000, 1_200),
            self::entry(self::ENTRY_A, 'tab-1', 1_005),
            AnalyticsJournalRecord::userAction(self::ACTION_1, 'tab-1', null, 'Sensitive_Fixture_Action', null, 1_020),
            self::actor(self::ACTION_1, 1_020, 7),
        ]);
        self::assertSame(1, self::sessionId('private-session-token-secret'));

        $firstExpected = [self::expectedAction(self::ENTRY_A, 'Sensitive_Fixture_Action', 1)];
        $failedFirst = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $failedFirst->step());
        self::assertSame(AnalyticsVisitStep::More, $failedFirst->step());
        self::loseStagedVersion($failedFirst);
        $this->assertSafeReadError($firstExpected, $forbidden);
        self::assertFalse(Database::hasOpenTransactions());

        self::complete(AnalyticsVisitPublisher::start($writer));
        $this->assertReady($firstExpected, 1, 2, 2, 1);

        self::load('failure-second-session', [
            ...self::tab('tab-2', 'second-session-secret', 2_000, 2_200),
            self::entry(self::ENTRY_B, 'tab-2', 2_005),
            AnalyticsJournalRecord::userAction(self::ACTION_2, 'tab-2', null, 'Second_Fixture_Action', null, 2_020),
            self::actor(self::ACTION_2, 2_020, 8),
        ]);
        self::assertSame(2, self::sessionId('second-session-secret'));

        $secondExpected = [self::expectedAction(self::ENTRY_B, 'Second_Fixture_Action', 1)];
        $failedUpdate = AnalyticsVisitPublisher::start($writer);
        self::assertSame(AnalyticsVisitStep::More, $failedUpdate->step());
        self::loseStagedVersion($failedUpdate);
        self::assertSame([AnalyticsVisitPublisher::FAILED, 2], [
            Database::sql('SELECT `phase` FROM `hilos_analytics_visit_head`')->field('phase'),
            (int)Database::sql('SELECT `published_generation` FROM `hilos_analytics_visit_head`')->field('published_generation'),
        ]);

        $this->assertReady($firstExpected, 1, 2, 2, 1);
        $this->assertSafeReadError($firstExpected, $forbidden, 2);
        $this->assertSafeReadError($secondExpected, $forbidden);

        self::complete(AnalyticsVisitPublisher::start($writer));
        $this->assertReady($secondExpected, 2, 4, 4, 1);

        Database::sql('RENAME TABLE `hilos_analytics_browser_entry` TO `probe_visit_browser_entry_unavailable`');
        try {
            $this->assertSafeReadError($firstExpected, $forbidden);
            self::assertFalse(Database::hasOpenTransactions());
        } finally {
            Database::sql('RENAME TABLE `probe_visit_browser_entry_unavailable` TO `hilos_analytics_browser_entry`');
        }
        $this->assertReady($firstExpected, 1, 2, 4, 1);

        $mountedDb = Hilos::$db;
        Hilos::$db = null;
        try {
            $this->assertSafeReadError($firstExpected, $forbidden);
        } finally {
            Hilos::$db = $mountedDb;
        }
        $this->assertReady($firstExpected, 1, 2, 4, 1);
        self::assertFalse(Database::hasOpenTransactions());
    }

    /**
     * @param list<array{entryKey: string, actionName: string, occurrence: int}> $actions Expected actions
     * @param int $afterGeneration Generation threshold
     * @param ?AnalyticsVisitProbeAgent $agent Agent capturing logged read errors
     * @param string $correlationId Request correlation id expected on the single reply
     * @return CommandReplyDTO The sole reply queued by the analytics agent
     */
    private function probe(
        array $actions,
        int $afterGeneration = 0,
        ?AnalyticsVisitProbeAgent $agent = null,
        string $correlationId = 'analytics-visit-probe',
    ): CommandReplyDTO {
        $payload = [
            AnalyticsCommandConstants::FIELD_AFTER_GENERATION => $afterGeneration,
            AnalyticsCommandConstants::FIELD_ACTIONS => $actions,
        ];
        $parsed = AnalyticsVisitCommandData::fromJson(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $request = new CommandRequestDTO(
            $correlationId,
            AnalyticsCommandConstants::TEST_VISIT,
            $payload,
            parsedPayload: $parsed,
        );

        $probeAgent = $agent ?? new AnalyticsVisitProbeAgent();
        $consumer = SourceConsumer::agent($probeAgent->getId());
        while (($queued = Hilos::$sr->getNextQueuedSignal()) !== null) {
            self::assertInstanceOf(
                DbSyncSignalDataInterface::class,
                $queued->data,
                'Only publisher DB sync signals may precede a command probe',
            );
        }
        SourceInterestRegistry::readsWhatIsDelivered();
        try {
            foreach ($probeAgent::readDbCollections() as $collectionKey) {
                SourceInterestRegistry::register(SourceChange::KIND_DB, $collectionKey, $consumer);
                SourceInterestRegistry::markReady(SourceChange::KIND_DB, $collectionKey);
            }
            $probeAgent->onSignalCommand($request, '', '');
        } finally {
            SourceInterestRegistry::releaseConsumer($consumer);
            SourceInterestRegistry::readsWhatItMounts();
        }

        $signal = Hilos::$sr->getNextQueuedSignal();
        self::assertNotNull($signal, 'Every command branch must answer');
        self::assertSame(SignalTypeConstants::COMMAND_REPLY, $signal->signalType->getType());
        self::assertSame($correlationId, $signal->signalName->getName());
        self::assertInstanceOf(CommandReplyDTO::class, $signal->data);
        self::assertSame($correlationId, $signal->data->correlationId);
        self::assertNull(Hilos::$sr->getNextQueuedSignal(), 'No branch may answer twice');

        return $signal->data;
    }

    /**
     * @param list<array{entryKey: string, actionName: string, occurrence: int}> $actions Expected actions
     * @param int $afterGeneration Generation threshold
     */
    private function assertWaiting(array $actions, int $afterGeneration = 0): void
    {
        $agent = new AnalyticsVisitProbeAgent();
        $reply = $this->probe($actions, $afterGeneration, $agent);

        self::assertTrue($reply->isOk());
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame([
            'state' => 'waiting',
            'browserSessionId' => null,
            'visitNo' => null,
            'publishedGeneration' => null,
            'matchedActionCount' => 0,
        ], $reply->payload);
        self::assertSame([], $agent->errors);
    }

    /**
     * @param list<array{entryKey: string, actionName: string, occurrence: int}> $actions Expected actions
     * @param int $browserSessionId Expected browser session id
     * @param int $visitNo Expected visit number
     * @param int $publishedGeneration Expected effective publication marker generation
     * @param int $matchedActionCount Expected count of matched expectations
     * @param int $afterGeneration Generation threshold
     */
    private function assertReady(
        array $actions,
        int $browserSessionId,
        int $visitNo,
        int $publishedGeneration,
        int $matchedActionCount,
        int $afterGeneration = 0,
    ): void {
        $agent = new AnalyticsVisitProbeAgent();
        $reply = $this->probe($actions, $afterGeneration, $agent);

        self::assertTrue($reply->isOk());
        self::assertSame(CommandConstants::STATUS_OK, $reply->status);
        self::assertSame([
            'state' => 'ready',
            'browserSessionId' => $browserSessionId,
            'visitNo' => $visitNo,
            'publishedGeneration' => $publishedGeneration,
            'matchedActionCount' => $matchedActionCount,
        ], $reply->payload);
        self::assertSame([], $agent->errors);
    }

    /**
     * @param list<array{entryKey: string, actionName: string, occurrence: int}> $actions Expected actions
     * @param list<string> $forbidden Fixture values, keys, names or SQL terms that must never appear
     * @param int $afterGeneration Generation threshold
     */
    private function assertSafeReadError(array $actions, array $forbidden, int $afterGeneration = 0): void
    {
        $agent = new AnalyticsVisitProbeAgent();
        $reply = $this->probe($actions, $afterGeneration, $agent);

        self::assertFalse($reply->isOk());
        self::assertSame(CommandConstants::STATUS_ERROR, $reply->status);
        self::assertSame([CommandConstants::FIELD_MESSAGE => 'Cannot read analytics visit'], $reply->payload);
        self::assertSame(['Cannot read analytics visit'], $agent->errors);
        $message = (string)$reply->payload[CommandConstants::FIELD_MESSAGE];
        foreach ($forbidden as $value) {
            self::assertStringNotContainsString($value, $message);
            self::assertStringNotContainsString($value, $agent->errors[0]);
        }
    }

    /**
     * @param AnalyticsJournalDirectory $journal Node journal directory holding the ready file
     * @param string $file Ready journal file name
     * @param int $expectedRecords Expected event count loaded from the file
     */
    private function loadJournalFile(AnalyticsJournalDirectory $journal, string $file, int $expectedRecords): void
    {
        $offset = 0;
        $lines = [];
        do {
            $portion = $journal->readPortion($file, $offset);
            self::assertNotNull($portion);
            self::assertSame(0, $portion->passedOver);
            array_push($lines, ...$portion->lines);
            $offset = $portion->nextOffset;
        } while (!$portion->complete);

        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load(self::NODE, $file, $lines);
        self::assertSame([$expectedRecords, []], [$outcome->recordCount, $outcome->skipped]);
        self::assertNotNull($outcome->visitInputId);
    }

    /**
     * @param string $entryKey 32-hex arrival key
     * @param string $actionName Expected action name
     * @param int $occurrence 1-based action occurrence
     * @return array{entryKey: string, actionName: string, occurrence: int} Wire expectation item
     */
    private static function expectedAction(string $entryKey, string $actionName, int $occurrence): array
    {
        return [
            SignalPayloadConstants::FIELD_ENTRY_KEY => $entryKey,
            AnalyticsCommandConstants::FIELD_ACTION_NAME => $actionName,
            AnalyticsCommandConstants::FIELD_OCCURRENCE => $occurrence,
        ];
    }

    /**
     * @param string $file Journal receipt name
     * @param list<array<string, mixed>> $records Source records in order
     * @return int Last visit input id recorded by the file
     */
    private static function load(string $file, array $records): int
    {
        $outcome = new AnalyticsJournalLoader(new AnalyticsStore())->load(
            self::NODE,
            $file,
            array_map(AnalyticsJournalRecord::encode(...), $records),
        );
        self::assertSame([count($records), []], [$outcome->recordCount, $outcome->skipped]);
        self::assertNotNull($outcome->visitInputId);

        return $outcome->visitInputId;
    }

    /**
     * @param string $key WebSocket accept key
     * @param string $token Browser session token
     * @param int $start Opening moment
     * @param int $end Exact close moment
     * @param ?string $runKey Optional master launch key
     * @return list<array<string, mixed>> Closed connection journal records
     */
    private static function tab(string $key, string $token, int $start, int $end, ?string $runKey = null): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($key, null, $start, $runKey),
            AnalyticsJournalRecord::wsConnectionAttach($key, $token, null, null, $start),
            AnalyticsJournalRecord::wsConnectionClose($key, $end),
        ];
    }

    /**
     * @param string $entryKey 32-hex arrival key
     * @param string $acceptKey WebSocket accept key
     * @param int $ts Server receipt moment
     * @return array<string, mixed> Browser entry journal record
     */
    private static function entry(string $entryKey, string $acceptKey, int $ts): array
    {
        $entry = AnalyticsBrowserEntry::fromJournal($entryKey, 'news.example', 'newsletter', 'email', null, null, null);
        self::assertNotNull($entry);

        return AnalyticsJournalRecord::browserEntry($entry, $acceptKey, $ts);
    }

    /**
     * @param string $key 32-hex action key
     * @param int $ts Confirmation moment
     * @param ?int $userId Account id, or null for guest
     * @param AnalyticsActionActorKind $kind Confirmed actor kind
     * @return array<string, mixed> Action actor journal record
     */
    private static function actor(
        string $key,
        int $ts,
        ?int $userId,
        AnalyticsActionActorKind $kind = AnalyticsActionActorKind::Account,
    ): array {
        return AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $kind, $userId, null, $ts));
    }

    /**
     * @param string $token Browser session token
     * @param string $kind Identity boundary kind
     * @param int $ts Source moment
     * @param int $userId Authenticated account id
     * @return array<string, mixed> Identity boundary journal record
     */
    private static function boundary(string $token, string $kind, int $ts, int $userId): array
    {
        return AnalyticsJournalRecord::personEvent(
            new AnalyticsPersonEvent($token, $userId, null, 8, $kind, null, null, null, null, $ts),
        );
    }

    /**
     * @param string $token Persisted browser session token
     * @return int Persisted numeric browser session id
     */
    private static function sessionId(string $token): int
    {
        $id = Database::sql('SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ?', [$token])->field('id');
        self::assertNotNull($id);

        return (int)$id;
    }

    /**
     * @param int $index Positive fixture number
     * @return string Deterministic 32-hex action key
     */
    private static function numberedKey(int $index): string
    {
        return sprintf('%032x', $index);
    }

    /** @param AnalyticsVisitPublisher $pass Publisher pass that has already staged its version */
    private static function loseStagedVersion(AnalyticsVisitPublisher $pass): void
    {
        Database::sql(
            'DELETE FROM `hilos_analytics_visit_snapshot` WHERE `from_generation` = ?',
            [$pass->buildGeneration],
            index: self::PEER,
        );
        try {
            $pass->step();
            self::fail('Losing a staged version must fail the pass.');
        } catch (ValidationException $failure) {
            self::assertStringContainsString('incomplete', $failure->getMessage());
        }
    }
}

/** Real analytics agent capturing error logs for visit probe assertions. */
final class AnalyticsVisitProbeAgent extends AbstractHilosAnalyticsAgent
{
    /** @var list<string> Read failures logged during the current command */
    public array $errors = [];

    /** @param string $message Read failure to capture */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }
}

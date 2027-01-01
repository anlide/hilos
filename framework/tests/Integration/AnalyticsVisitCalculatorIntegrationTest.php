<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Closure;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsJournalDirectory;
use Hilos\Core\Analytics\AnalyticsJournalLoader;
use Hilos\Core\Analytics\AnalyticsJournalLoadOutcome;
use Hilos\Core\Analytics\AnalyticsJournalRecord;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsPresenceCalculator;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Analytics\AnalyticsVisit;
use Hilos\Core\Analytics\AnalyticsVisitBoundary;
use Hilos\Core\Analytics\AnalyticsVisitCalculator;
use Hilos\Core\Analytics\AnalyticsVisitEnd;
use Hilos\Core\Analytics\AnalyticsVisitEvent;
use Hilos\Core\Analytics\AnalyticsVisitEventKind;
use Hilos\Core\Analytics\AnalyticsVisitFact;
use Hilos\Core\Analytics\AnalyticsVisitFactPage;
use Hilos\Core\Analytics\AnalyticsVisitFactReader;
use Hilos\Core\Analytics\AnalyticsVisitParticipant;
use Hilos\Core\Analytics\AnalyticsVisitTimeline;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedFact;
use Hilos\Core\Analytics\AnalyticsVisitUnassignedReason;
use Hilos\Core\Analytics\AnalyticsWsConnectionReader;
use Hilos\Database\Database;
use Hilos\Tests\Fixtures\FixtureCleanup;
use WeakMap;

/** Reconstructs visits from source journal files loaded into the delivered analytics schema. */
final class AnalyticsVisitCalculatorIntegrationTest extends AnalyticsSchemaIntegrationTestCase
{
    private const string NODE = 'node-a';
    private const string OTHER_NODE = 'node-b';
    private const string TOKEN = 'visit-browser-token';
    private const string ROTATED_TOKEN = 'visit-rotated-token';
    private const string SEPARATE_TOKEN = 'visit-separate-token';
    private const string TAB = 'visit-tab-accept';
    private const string NEXT_TAB = 'visit-next-tab-accept';
    private const string SEPARATE_TAB = 'visit-separate-tab-accept';
    private const string PAGE = 'chat';
    private const string PAGE_KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string NEXT_PAGE_KEY = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string SEPARATE_PAGE_KEY = 'cccccccccccccccccccccccccccccccc';
    private const string ACTION_KEY = 'dddddddddddddddddddddddddddddddd';
    private const string NEXT_ACTION_KEY = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private const string EXTRA_ACTION_KEY = 'ffffffffffffffffffffffffffffffff';
    private const string CONFLICT_ACTION_KEY = '12341234123412341234123412341234';
    private const string ACTION = 'send';
    private const string ADDRESS = '192.0.2.1';
    private const string USER_AGENT = 'fixture-browser-agent';
    private const string ACCEPT_LANGUAGE = 'en-US';
    private const string ROOM = 'fixture-room-initial';
    private const string PAYLOAD = 'fixture-message-body';
    private const int USER_ID = 42;
    private const int TAKEOVER_TARGET_ID = 43;
    private const int APPLICATION_SESSION_ID = 7;
    private const int FILE_TS = 1_800_000_000_000;

    private string $journalRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journalRoot = sys_get_temp_dir() . '/hilos-visit-journal-' . bin2hex(random_bytes(6));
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

    public function testIndependentFilesGiveTheSameEventsAfterMergingTokensInEitherLoadOrder(): void
    {
        $baseFiles = [
            self::NODE => $this->writeFile(
                self::NODE,
                ...[
                    ...self::openTab(self::TOKEN, self::TAB, -20),
                    ...self::openTab(self::SEPARATE_TOKEN, self::SEPARATE_TAB, -30),
                    self::subscribe(self::SEPARATE_TAB, self::SEPARATE_PAGE_KEY, self::SEPARATE_PAGE_KEY, -15),
                    AnalyticsJournalRecord::wsConnectionClose(self::SEPARATE_TAB, 30),
                ],
            ),
            self::OTHER_NODE => $this->writeFile(self::OTHER_NODE, ...self::openTab(self::ROTATED_TOKEN, self::NEXT_TAB, -10)),
        ];

        // Both connections are known before either file arrives. Each file supplies evidence for the other's attempt.
        $files = [
            self::NODE => $this->writeFile(
                self::NODE,
                self::subscribe(self::TAB, self::PAGE_KEY, self::PAGE_KEY, 0),
                self::attempt(self::ACTION_KEY, self::TAB, self::PAGE_KEY, 0),
                self::actor(self::NEXT_ACTION_KEY, AnalyticsActionActorKind::Guest, 10),
            ),
            self::OTHER_NODE => $this->writeFile(
                self::OTHER_NODE,
                self::actor(self::ACTION_KEY, AnalyticsActionActorKind::Guest, 11),
                self::subscribe(self::NEXT_TAB, self::NEXT_PAGE_KEY, self::NEXT_PAGE_KEY, 0),
                self::attempt(self::NEXT_ACTION_KEY, self::NEXT_TAB, self::NEXT_PAGE_KEY, 0),
                self::attempt(self::EXTRA_ACTION_KEY, self::NEXT_TAB, null, 2),
            ),
        ];
        $mergeFile = $this->writeFile(
            self::OTHER_NODE,
            AnalyticsJournalRecord::browserSessionRename(self::TOKEN, self::ROTATED_TOKEN, 1),
            AnalyticsJournalRecord::wsConnectionClose(self::NEXT_TAB, 20),
        );
        $closeFile = $this->writeFile(self::NODE, AnalyticsJournalRecord::wsConnectionClose(self::TAB, 15));

        $forward = $this->loadMergedSession($baseFiles, $files, $mergeFile, $closeFile);
        $this->rebuildAnalyticsSchema();
        $reverse = $this->loadMergedSession($baseFiles, array_reverse($files, true), $mergeFile, $closeFile);

        $this->assertSame($forward, $reverse);
        $this->assertSame([
            ['incomplete' => false, 'periods' => [
                [-20, 20, 20, 20, AnalyticsVisitEnd::CLOSED, AnalyticsVisitBoundary::FIRST, [AnalyticsActionActorKind::Guest, null, null],
                    2, 2, false, false, false],
            ], 'events' => [[
                [self::PAGE_KEY . ':0', 0, 0, self::view(AnalyticsVisitEventKind::PageOpen, 0, self::PAGE_KEY, 0, self::PAGE_KEY)],
                [self::ACTION_KEY, 0, 1, self::action(0, self::ACTION_KEY, self::PAGE_KEY, self::PAGE, AnalyticsActionActorKind::Guest)],
                [self::NEXT_PAGE_KEY . ':0', 0, 2, self::view(AnalyticsVisitEventKind::PageOpen, 0, self::NEXT_PAGE_KEY, 0, self::NEXT_PAGE_KEY)],
                [self::NEXT_ACTION_KEY, 0, 3,
                    self::action(0, self::NEXT_ACTION_KEY, self::NEXT_PAGE_KEY, self::PAGE, AnalyticsActionActorKind::Guest)],
            ]], 'unassigned' => [
                [AnalyticsVisitUnassignedReason::UNKNOWN_ACTOR, self::EXTRA_ACTION_KEY, 0, self::action(2, self::EXTRA_ACTION_KEY)],
            ]],
            ['incomplete' => false, 'periods' => [
                [-30, 30, 30, 30, AnalyticsVisitEnd::CLOSED, AnalyticsVisitBoundary::FIRST, null, 1, 0, false, false, false],
            ], 'events' => [[
                [self::SEPARATE_PAGE_KEY . ':0', 0, 0,
                    self::view(AnalyticsVisitEventKind::PageOpen, -15, self::SEPARATE_PAGE_KEY, 0, self::SEPARATE_PAGE_KEY)],
            ]], 'unassigned' => []],
        ], $forward);
    }

    public function testViewsAndAttemptsKeepTheirSourcePageAndParticipantAcrossSignIn(): void
    {
        $file = $this->writeFile(
            self::NODE,
            ...[
                ...self::openTab(self::TOKEN, self::TAB, 0),
                ...self::openTab(self::TOKEN, self::NEXT_TAB, 5),
                self::subscribe(self::TAB, self::PAGE_KEY, self::PAGE_KEY, 10),
                self::attempt(self::ACTION_KEY, self::TAB, self::PAGE_KEY, 10),
                self::actor(self::ACTION_KEY, AnalyticsActionActorKind::Guest, 44),
                AnalyticsJournalRecord::pageSessionUpdate(
                    self::PAGE_KEY, ['room' => 'fixture-room-second'], 20, new AnalyticsPageView(self::PAGE_KEY, AnalyticsPageViewKind::Change, 1),
                ),
                AnalyticsJournalRecord::pageSessionUpdate(
                    self::PAGE_KEY, ['room' => 'fixture-room-second'], 21, new AnalyticsPageView(self::PAGE_KEY, AnalyticsPageViewKind::Repeat, 2),
                ),
                AnalyticsJournalRecord::pageSessionClose(self::PAGE_KEY, 29),
                self::subscribe(self::NEXT_TAB, self::NEXT_PAGE_KEY, self::PAGE_KEY, 30, AnalyticsPageViewKind::Change, 'fixture-room-third'),
                // The recorded page key belongs to a different connection in the same browser session.
                self::attempt(self::EXTRA_ACTION_KEY, self::TAB, self::NEXT_PAGE_KEY, 35),
                self::actor(self::EXTRA_ACTION_KEY, AnalyticsActionActorKind::Guest, 36),
                self::attempt(self::NEXT_ACTION_KEY, self::NEXT_TAB, null, 40),
                self::actor(self::NEXT_ACTION_KEY, AnalyticsActionActorKind::Guest, 41),
                AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                    self::TOKEN, self::USER_ID, null, self::APPLICATION_SESSION_ID, AnalyticsPersonEvent::SIGN_IN,
                    null, null, null, self::ADDRESS, 40,
                )),
                AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
                    self::TOKEN, self::USER_ID, null, self::APPLICATION_SESSION_ID, AnalyticsPersonEvent::ACTION,
                    self::ACTION, null, null, self::ADDRESS, 45, self::ACTION_KEY,
                )),
                AnalyticsJournalRecord::pageSessionUpdate(
                    self::NEXT_PAGE_KEY, ['room' => 'fixture-room-fourth'], 50,
                    new AnalyticsPageView(self::PAGE_KEY, AnalyticsPageViewKind::Change, 1),
                ),
                self::attempt(self::CONFLICT_ACTION_KEY, self::NEXT_TAB, self::NEXT_PAGE_KEY, 60),
                self::actor(self::CONFLICT_ACTION_KEY, AnalyticsActionActorKind::Guest, 61),
                self::actor(self::CONFLICT_ACTION_KEY, AnalyticsActionActorKind::Account, 62, self::USER_ID),
                AnalyticsJournalRecord::wsConnectionClose(self::TAB, 65),
                AnalyticsJournalRecord::wsConnectionClose(self::NEXT_TAB, 70),
            ],
        );
        $this->assertFalse($this->loadFile(self::NODE, $file)->alreadyLoaded);

        // A legacy attempt could carry a numeric page link before either source key was recorded.
        Database::sql(
            'INSERT INTO `hilos_analytics_user_action` (`ws_connection_id`, `page_session_id`, `action_name_id`, `created_ts`)
             SELECT `ws_connection_id`, `page_session_id`, `action_name_id`, ?
             FROM `hilos_analytics_user_action` WHERE `action_key` = UNHEX(?)',
            [55, self::ACTION_KEY],
        );

        $timeline = $this->calculate($this->sessionId(self::TOKEN));
        $this->assertSame([
            'incomplete' => false,
            'periods' => [
                [0, 40, 40, 40, AnalyticsVisitEnd::IDENTITY_CHANGE, AnalyticsVisitBoundary::FIRST, [AnalyticsActionActorKind::Guest, null, null],
                    3, 3, false, false, false],
                [40, 70, 70, 70, AnalyticsVisitEnd::CLOSED, AnalyticsVisitBoundary::SEPARATE,
                    [AnalyticsActionActorKind::Account, self::USER_ID, null], 1, 0, false, false, false],
            ],
            'events' => [
                [
                    [self::PAGE_KEY . ':0', 0, 0, self::view(AnalyticsVisitEventKind::PageOpen, 10, self::PAGE_KEY, 0, self::PAGE_KEY)],
                    [self::ACTION_KEY, 0, 1,
                        self::action(10, self::ACTION_KEY, self::PAGE_KEY, self::PAGE, AnalyticsActionActorKind::Guest)],
                    [self::PAGE_KEY . ':1', 0, 0, self::view(AnalyticsVisitEventKind::PageUpdate, 20, self::PAGE_KEY, 1, self::PAGE_KEY)],
                    [self::NEXT_PAGE_KEY . ':0', 0, 0, self::view(AnalyticsVisitEventKind::PageUpdate, 30, self::NEXT_PAGE_KEY, 0, self::PAGE_KEY)],
                    [self::EXTRA_ACTION_KEY, 0, 0,
                        self::action(35, self::EXTRA_ACTION_KEY, self::NEXT_PAGE_KEY, actor: AnalyticsActionActorKind::Guest)],
                    [self::NEXT_ACTION_KEY, 0, 0, self::action(40, self::NEXT_ACTION_KEY, actor: AnalyticsActionActorKind::Guest)],
                ],
                [
                    ['40:sign_in:' . self::APPLICATION_SESSION_ID . ':' . self::USER_ID . ':', 0, 1, [
                        'ts' => 40,
                        'kind' => AnalyticsVisitEventKind::SignIn,
                        'sessionId' => self::APPLICATION_SESSION_ID,
                        'userId' => self::USER_ID,
                    ]],
                    [self::NEXT_PAGE_KEY . ':1', 0, 0, self::view(AnalyticsVisitEventKind::PageUpdate, 50, self::NEXT_PAGE_KEY, 1, self::PAGE_KEY)],
                ],
            ],
            'unassigned' => [
                [AnalyticsVisitUnassignedReason::UNKNOWN_ACTOR, serialize([55, self::ACTION, null, null]), 0, self::action(55, null)],
                [AnalyticsVisitUnassignedReason::ACTOR_CONFLICT, self::CONFLICT_ACTION_KEY, 0,
                    self::action(60, self::CONFLICT_ACTION_KEY, self::NEXT_PAGE_KEY, self::PAGE, conflict: true)],
            ],
        ], $this->timelineShape($timeline));
    }

    public function testDirectTakeoverExitPairsBoundariesAndRequiresPresenceOnEachTab(): void
    {
        $file = $this->writeFile(
            self::NODE,
            ...[
                ...self::openTab(self::TOKEN, self::TAB, -20),
                self::personBoundary(AnalyticsPersonEvent::SIGN_IN, -20),
                AnalyticsJournalRecord::wsConnectionAttach(self::NEXT_TAB, self::TOKEN, self::USER_AGENT, self::ACCEPT_LANGUAGE, 5),
                self::subscribe(self::TAB, self::PAGE_KEY, self::PAGE_KEY, 10),
                self::subscribe(self::NEXT_TAB, self::NEXT_PAGE_KEY, self::NEXT_PAGE_KEY, 10),
                self::attempt(self::NEXT_ACTION_KEY, self::NEXT_TAB, self::NEXT_PAGE_KEY, 15),
                self::actor(self::NEXT_ACTION_KEY, AnalyticsActionActorKind::Account, 16, self::USER_ID),
                self::personBoundary(AnalyticsPersonEvent::TAKEOVER_START, 40, self::TAKEOVER_TARGET_ID),
                // Direct sign-out records the same administrator, target and session with two source timestamps.
                self::personBoundary(AnalyticsPersonEvent::TAKEOVER_STOP, 70, self::TAKEOVER_TARGET_ID),
                self::personBoundary(AnalyticsPersonEvent::SIGN_OUT, 71, self::TAKEOVER_TARGET_ID),
                AnalyticsJournalRecord::wsConnectionClose(self::TAB, 70),
            ],
        );
        $this->assertFalse($this->loadFile(self::NODE, $file)->alreadyLoaded);

        $sessionId = $this->sessionId(self::TOKEN);
        $reader = new AnalyticsVisitFactReader();
        $views = $this->factPages($reader->views(...), $sessionId, 1);
        $this->assertSame(self::NEXT_PAGE_KEY, $views[1][0]->pageKey);
        $this->assertFalse($views[1][0]->isConnectionOpeningProven);
        $attempts = $this->factPages($reader->actions(...), $sessionId, 1);
        $this->assertSame(self::NEXT_ACTION_KEY, $attempts[0][0]->actionKey);
        $this->assertFalse($attempts[0][0]->isConnectionOpeningProven);
        $this->assertSame([AnalyticsActionActorKind::Account, self::USER_ID, null], self::participant($attempts[0][0]->participant));

        $timeline = $this->calculate($sessionId);
        $this->assertSame([
            'incomplete' => true,
            'periods' => [
                [-20, 40, 40, 40, AnalyticsVisitEnd::IDENTITY_CHANGE, AnalyticsVisitBoundary::FIRST,
                    [AnalyticsActionActorKind::Account, self::USER_ID, null], 1, 0, false, false, false],
                [40, 70, 70, 70, AnalyticsVisitEnd::IDENTITY_CHANGE, AnalyticsVisitBoundary::SEPARATE,
                    [AnalyticsActionActorKind::Takeover, self::USER_ID, self::TAKEOVER_TARGET_ID], 0, 0, false, false, false],
            ],
            'events' => [
                [
                    self::boundaryEvent(AnalyticsVisitEventKind::SignIn, -20),
                    [self::PAGE_KEY . ':0', 0, 0, self::view(AnalyticsVisitEventKind::PageOpen, 10, self::PAGE_KEY, 0, self::PAGE_KEY)],
                ],
                [
                    self::boundaryEvent(AnalyticsVisitEventKind::TakeoverStart, 40, self::TAKEOVER_TARGET_ID),
                    self::boundaryEvent(AnalyticsVisitEventKind::TakeoverStop, 70, self::TAKEOVER_TARGET_ID),
                    self::boundaryEvent(AnalyticsVisitEventKind::SignOut, 71, self::TAKEOVER_TARGET_ID),
                ],
            ],
            'unassigned' => [
                [AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE, self::NEXT_PAGE_KEY . ':0', 0, [
                    'ts' => 10,
                    'kind' => AnalyticsVisitEventKind::PageOpen,
                    'pageKey' => self::NEXT_PAGE_KEY,
                    'viewNo' => 0,
                    'pageOpeningKey' => self::NEXT_PAGE_KEY,
                    'pageName' => self::PAGE,
                    'isPageSessionOpening' => true,
                ]],
                [AnalyticsVisitUnassignedReason::NO_PROVEN_PRESENCE, self::NEXT_ACTION_KEY, 0, [
                    'ts' => 15,
                    'kind' => AnalyticsVisitEventKind::Action,
                    'pageKey' => self::NEXT_PAGE_KEY,
                    'pageName' => self::PAGE,
                    'actionKey' => self::NEXT_ACTION_KEY,
                    'actionName' => self::ACTION,
                    'participant' => [AnalyticsActionActorKind::Account, self::USER_ID, null],
                    'hasPageMatch' => true,
                ]],
            ],
        ], $this->timelineShape($timeline));
    }

    public function testViewsInLaterPortionsContributeToTheEarlierVisit(): void
    {
        $records = [
            ...self::openTab(self::TOKEN, self::TAB, 70_000),
            self::subscribe(self::TAB, self::PAGE_KEY, self::PAGE_KEY, 70_010),
        ];
        for ($viewNo = 1; $viewNo <= 500; ++$viewNo) {
            $records[] = AnalyticsJournalRecord::pageSessionUpdate(
                self::PAGE_KEY,
                ['room' => 'fixture-room-' . $viewNo],
                70_010 + $viewNo,
                new AnalyticsPageView(self::PAGE_KEY, AnalyticsPageViewKind::Change, $viewNo),
            );
        }
        $records[] = AnalyticsJournalRecord::wsConnectionClose(self::TAB, 71_000);
        $laterVisitFile = $this->writeFile(self::NODE, ...$records);
        $earlierVisitFile = $this->writeFile(
            self::OTHER_NODE,
            ...[
                ...self::openTab(self::TOKEN, self::NEXT_TAB, -10),
                self::subscribe(self::NEXT_TAB, self::NEXT_PAGE_KEY, self::NEXT_PAGE_KEY, 0),
                AnalyticsJournalRecord::wsConnectionClose(self::NEXT_TAB, 10),
            ],
        );
        $this->assertFalse($this->loadFile(self::NODE, $laterVisitFile)->alreadyLoaded);
        $this->assertFalse($this->loadFile(self::OTHER_NODE, $earlierVisitFile)->alreadyLoaded);

        $sessionId = $this->sessionId(self::TOKEN);
        $reader = new AnalyticsVisitFactReader();
        $widePages = $this->factPages($reader->views(...), $sessionId, 500);
        $narrowPages = $this->factPages($reader->views(...), $sessionId, 200);
        $this->assertSame([500, 2], array_map(count(...), $widePages));
        $this->assertSame([200, 200, 102], array_map(count(...), $narrowPages));
        $this->assertSame(70_509, $widePages[0][499]->ts);
        $this->assertSame(0, $widePages[1][1]->ts);
        $this->assertSame(self::NEXT_PAGE_KEY, $widePages[1][1]->pageKey);
        $this->assertSame(self::NEXT_PAGE_KEY, $narrowPages[2][101]->pageKey);

        $wide = $this->calculate($sessionId, 500);
        $shape = $this->timelineShape($wide);
        $this->assertSame($shape, $this->timelineShape($this->calculate($sessionId, 200)));
        $this->assertFalse($shape['incomplete']);
        $this->assertSame([], $shape['unassigned']);
        $this->assertSame([
            [-10, 10, 10, 10, AnalyticsVisitEnd::CLOSED, AnalyticsVisitBoundary::FIRST, null, 1, 0, false, false, false],
            [70_000, 71_000, 71_000, 71_000, AnalyticsVisitEnd::CLOSED, AnalyticsVisitBoundary::SEPARATE, null, 501, 0, false, false, false],
        ], $shape['periods']);
        $this->assertSame([
            [self::NEXT_PAGE_KEY . ':0', 0, 0, self::view(AnalyticsVisitEventKind::PageOpen, 0, self::NEXT_PAGE_KEY, 0, self::NEXT_PAGE_KEY)],
        ], $shape['events'][0]);
        $this->assertCount(501, $shape['events'][1]);
        $this->assertSame(
            [self::PAGE_KEY . ':500', 0, 0, self::view(AnalyticsVisitEventKind::PageUpdate, 70_510, self::PAGE_KEY, 500, self::PAGE_KEY)],
            $shape['events'][1][500],
        );
    }

    /**
     * @param array<string, string> $baseFiles Files establishing the connections, keyed by node
     * @param array<string, string> $files Independent activity files in the requested load order, keyed by node
     * @return list<array<string, mixed>> Shapes of the merged session and the independent one
     */
    private function loadMergedSession(array $baseFiles, array $files, string $mergeFile, string $closeFile): array
    {
        foreach ($baseFiles as $node => $file) {
            $this->assertFalse($this->loadFile($node, $file)->alreadyLoaded);
        }
        $oldId = $this->sessionId(self::TOKEN);
        $newId = $this->sessionId(self::ROTATED_TOKEN);
        $separateId = $this->sessionId(self::SEPARATE_TOKEN);
        $this->assertNotSame($oldId, $newId);
        $this->assertNotSame($newId, $separateId);

        $reader = new AnalyticsVisitFactReader();
        foreach ($files as $node => $file) {
            $this->assertFalse($this->loadFile($node, $file)->alreadyLoaded);
            if ($node === array_key_first($files)) {
                $attempts = $reader->actions($oldId)->facts;
                if ($node === self::NODE) {
                    $this->assertCount(1, $attempts);
                    $this->assertSame(self::ACTION_KEY, $attempts[0]->actionKey);
                    $this->assertNull($attempts[0]->participant);
                } else {
                    $this->assertSame([], $attempts);
                }
            }
        }
        $raw = $this->sourceRows();
        foreach ($files as $node => $file) {
            $this->assertTrue($this->loadFile($node, $file)->alreadyLoaded);
        }
        $this->assertSame($raw, $this->sourceRows());

        $this->assertFalse($this->loadFile(self::NODE, $closeFile)->alreadyLoaded);
        $this->assertFalse($this->loadFile(self::OTHER_NODE, $mergeFile)->alreadyLoaded);
        $this->assertSame($newId, $this->sessionId(self::ROTATED_TOKEN));
        $this->assertSame($separateId, $this->sessionId(self::SEPARATE_TOKEN));
        $this->assertSame([], (new AnalyticsWsConnectionReader())->forSession($oldId));
        $this->assertSame([], $reader->actions($oldId)->facts);
        $this->assertSame([], $reader->views($oldId)->facts);

        return [$this->timelineShape($this->calculate($newId)), $this->timelineShape($this->calculate($separateId))];
    }

    /** @return list<array<string, mixed>> Records proving the opening and browser session of a connection */
    private static function openTab(string $token, string $tab, int $ts): array
    {
        return [
            AnalyticsJournalRecord::wsConnectionOpen($tab, self::ADDRESS, $ts),
            AnalyticsJournalRecord::wsConnectionAttach($tab, $token, self::USER_AGENT, self::ACCEPT_LANGUAGE, $ts),
        ];
    }

    /** @return array<string, mixed> A physical subscription carrying the first view of its sequence */
    private static function subscribe(
        string $tab,
        string $pageKey,
        string $openingKey,
        int $ts,
        AnalyticsPageViewKind $kind = AnalyticsPageViewKind::Open,
        string $room = self::ROOM,
    ): array {
        return AnalyticsJournalRecord::pageSessionOpen(
            $pageKey, $tab, self::PAGE, ['room' => $room], $ts, new AnalyticsPageView($openingKey, $kind, 0),
        );
    }

    /** @return array<string, mixed> An attempt as accepted on a connection */
    private static function attempt(string $key, string $tab, ?string $pageKey, int $ts): array
    {
        return AnalyticsJournalRecord::userAction($key, $tab, $pageKey, self::ACTION, ['message' => self::PAYLOAD], $ts);
    }

    /** @return array<string, mixed> The receiving worker's actor evidence */
    private static function actor(string $key, AnalyticsActionActorKind $kind, int $ts, ?int $userId = null): array
    {
        return AnalyticsJournalRecord::actionActor(new AnalyticsActionActor($key, $kind, $userId, null, $ts));
    }

    /** @return array<string, mixed> Identity boundary in the session holder's journal format */
    private static function personBoundary(string $kind, int $ts, ?int $targetId = null): array
    {
        return AnalyticsJournalRecord::personEvent(new AnalyticsPersonEvent(
            self::TOKEN, self::USER_ID, $targetId, self::APPLICATION_SESSION_ID, $kind, null, null, null, self::ADDRESS, $ts,
        ));
    }

    /**
     * @param array<string, mixed> ...$records Source records in their file order
     * @return string The ready file's actual name in the node's journal directory
     */
    private function writeFile(string $node, array ...$records): string
    {
        $journal = new AnalyticsJournalDirectory($this->journalRoot . '/' . $node, $node);
        $journal->start();
        $lines = array_map(AnalyticsJournalRecord::encode(...), $records);
        $this->assertNotContains(null, $lines);
        $file = $journal->append($lines, count($records), self::FILE_TS) ?? $journal->rotate(self::FILE_TS + 1);
        $this->assertNotNull($file);

        return $file;
    }

    /** @return AnalyticsJournalLoadOutcome The writer's result for a ready file */
    private function loadFile(string $node, string $file): AnalyticsJournalLoadOutcome
    {
        $journal = new AnalyticsJournalDirectory($this->journalRoot . '/' . $node, $node);
        $offset = 0;
        $lines = [];
        do {
            $portion = $journal->readPortion($file, $offset);
            $this->assertNotNull($portion);
            $this->assertSame(0, $portion->passedOver);
            array_push($lines, ...$portion->lines);
            $offset = $portion->nextOffset;
        } while (!$portion->complete);

        $outcome = (new AnalyticsJournalLoader(new AnalyticsStore()))->load($node, $file, $lines);
        $this->assertSame([], $outcome->skipped);

        return $outcome;
    }

    private function sessionId(string $token): int
    {
        Database::sql('SELECT `id` FROM `hilos_analytics_browser_session` WHERE `session_token` = ?', [$token]);
        $id = Database::field('id');
        $this->assertNotNull($id);

        return (int)$id;
    }

    /**
     * @param Closure(int, int, int): AnalyticsVisitFactPage $read One stream's reader
     * @return list<list<AnalyticsVisitFact>> Nonempty pages in cursor order
     */
    private function factPages(Closure $read, int $sessionId, int $limit): array
    {
        $pages = [];
        $afterId = 0;
        while (($page = $read($sessionId, $afterId, $limit))->facts !== []) {
            $this->assertGreaterThan($afterId, $page->lastId);
            $pages[] = $page->facts;
            $afterId = $page->lastId;
        }
        $this->assertNull($page->lastId);

        return $pages;
    }

    private function calculate(int $sessionId, int $limit = 1): AnalyticsVisitTimeline
    {
        $raw = $this->sourceRows();
        $connectionReader = new AnalyticsWsConnectionReader();
        $connections = [];
        $afterId = 0;
        while (($page = $connectionReader->forSession($sessionId, $afterId, $limit)) !== []) {
            array_push($connections, ...$page);
            $afterId = $page[array_key_last($page)]->connectionId;
        }
        $actorSources = new WeakMap();
        $reader = new AnalyticsVisitFactReader($actorSources);
        $facts = array_merge(
            ...$this->factPages($reader->boundaries(...), $sessionId, $limit),
            ...$this->factPages($reader->actions(...), $sessionId, $limit),
            ...$this->factPages($reader->views(...), $sessionId, $limit),
        );

        $presence = (new AnalyticsPresenceCalculator())->calculate($sessionId, self::FILE_TS, ...$connections);
        $timeline = (new AnalyticsVisitCalculator($actorSources))->calculate($presence, ...$facts);
        $this->assertSame($raw, $this->sourceRows());
        $this->assertSame($sessionId, $timeline->browserSessionId);
        $this->assertSame(self::FILE_TS, $timeline->coveredThroughTs);
        $this->assertAllowedResultFields($timeline);
        $this->assertNoPrivateValues($timeline);

        return $timeline;
    }

    /** @return array<string, list<array<string, mixed>>> Raw facts, their links and the dictionaries they reference */
    private function sourceRows(): array
    {
        $rows = [];
        foreach ([
            'browser_session', 'browser_session_alias', 'ws_connection', 'page_session', 'page_view', 'person_event',
            'user_action', 'user_action_actor', 'action_name', 'page', 'page_params', 'payload_json', 'journal_file',
            'user_agent', 'accept_language', 'browser_session_user_agent_change', 'browser_session_accept_language_change',
        ] as $table) {
            Database::sql("SELECT * FROM `hilos_analytics_{$table}` ORDER BY `id`");
            $rows[$table] = Database::rows();
        }

        return $rows;
    }

    /** @return array<string, mixed> Periods, attributed events and residual facts without database row ids */
    private function timelineShape(AnalyticsVisitTimeline $timeline): array
    {
        $visits = iterator_to_array($timeline, false);

        return [
            'incomplete' => $timeline->incomplete,
            'periods' => array_map(static fn (AnalyticsVisit $visit): array => [
                $visit->startedTs, $visit->lastPresentTs, $visit->endedByTs, $visit->endedTs, $visit->end, $visit->boundary,
                self::participant($visit->participant), $visit->viewCount, $visit->actionCount, $visit->incomplete,
                $visit->participantUndecided, $visit->hasUndecidedSuccessor,
            ], $visits),
            'events' => array_map(static fn (AnalyticsVisit $visit): array => array_map(
                static fn (AnalyticsVisitEvent $event): array => [
                    $event->sourceKey, $event->occurrence, $event->positionInMillisecond, self::factShape($event->fact),
                ],
                iterator_to_array($visit, false),
            ), $visits),
            'unassigned' => array_map(
                static fn (AnalyticsVisitUnassignedFact $entry): array => [
                    $entry->reason, $entry->sourceKey, $entry->occurrence, self::factShape($entry->fact),
                ],
                iterator_to_array($timeline->unassignedFacts(), false),
            ),
        ];
    }

    /** @return array<string, mixed> All populated fact fields, keyed by field name */
    private static function factShape(AnalyticsVisitFact $fact): array
    {
        $fields = get_object_vars($fact);
        unset($fields['browserSessionId']);
        $fields['participant'] = self::participant($fact->participant);

        return array_filter($fields, static fn (mixed $value): bool => $value !== null && $value !== false);
    }

    /** @return ?array{AnalyticsActionActorKind, ?int, ?int} Kind, author and takeover target when proven */
    private static function participant(?AnalyticsVisitParticipant $participant): ?array
    {
        return $participant === null ? null : [$participant->kind, $participant->userId, $participant->subjectUserId];
    }

    /** @return array{string, int, int, array<string, mixed>} Expected identity event under the administrator's visit */
    private static function boundaryEvent(AnalyticsVisitEventKind $kind, int $ts, ?int $targetId = null): array
    {
        return [implode(':', [$ts, $kind->value, self::APPLICATION_SESSION_ID, self::USER_ID, $targetId]), 0, 0, [
            'ts' => $ts,
            'kind' => $kind,
            'sessionId' => self::APPLICATION_SESSION_ID,
            'userId' => self::USER_ID,
            ...($targetId === null ? [] : ['subjectUserId' => $targetId]),
        ]];
    }

    /** @return array<string, mixed> Expected fields of a view on a proven connection */
    private static function view(AnalyticsVisitEventKind $kind, int $ts, string $pageKey, int $viewNo, string $openingKey): array
    {
        return [
            'ts' => $ts,
            'kind' => $kind,
            'pageKey' => $pageKey,
            'viewNo' => $viewNo,
            'pageOpeningKey' => $openingKey,
            'pageName' => self::PAGE,
            'isConnectionOpeningProven' => true,
            ...($viewNo === 0 ? ['isPageSessionOpening' => true] : []),
        ];
    }

    /** @return array<string, mixed> Expected fields of an attempt on a proven connection */
    private static function action(
        int $ts,
        ?string $key,
        ?string $pageKey = null,
        ?string $pageName = null,
        ?AnalyticsActionActorKind $actor = null,
        bool $conflict = false,
    ): array {
        return [
            'ts' => $ts,
            'kind' => AnalyticsVisitEventKind::Action,
            ...($pageKey === null ? [] : ['pageKey' => $pageKey]),
            ...($pageName === null ? [] : ['pageName' => $pageName]),
            ...($key === null ? [] : ['actionKey' => $key]),
            'actionName' => self::ACTION,
            ...($actor === null ? [] : ['participant' => [$actor, null, null]]),
            ...($conflict ? ['hasActorConflict' => true] : []),
            ...($pageName === null ? [] : ['hasPageMatch' => true]),
            'isConnectionOpeningProven' => true,
        ];
    }

    private function assertNoPrivateValues(AnalyticsVisitTimeline $timeline): void
    {
        $serialized = serialize($timeline);
        foreach ([self::TOKEN, self::ROTATED_TOKEN, self::SEPARATE_TOKEN, self::TAB, self::NEXT_TAB, self::SEPARATE_TAB,
            self::ADDRESS, self::USER_AGENT, self::ACCEPT_LANGUAGE,
            'fixture-room-', self::PAYLOAD] as $privateValue) {
            $this->assertStringNotContainsString($privateValue, $serialized);
        }
    }

    /**
     * Checks both the ordinary result and its cutoff evidence. Private source columns can hold
     * numbers, which a comparison of scalar values alone cannot identify.
     */
    private function assertAllowedResultFields(AnalyticsVisitTimeline $timeline): void
    {
        $this->assertFieldNames($timeline, [
            'browserSessionId', 'coveredThroughTs', 'incomplete', 'slices', 'disputePrefixes',
            "\0" . AnalyticsVisitTimeline::class . "\0visits", "\0" . AnalyticsVisitTimeline::class . "\0unassigned",
        ]);
        $this->assertSame([], $timeline->disputePrefixes);
        foreach ($timeline->slices as $slice) {
            $this->assertFieldNames($slice, [
                'visitSeq', 'startedTs', 'validFromTs', 'validUntilTs', 'participantGroup',
                'endKind', 'endedTs', 'lastPresentTs', 'endedByTs', 'incomplete',
            ]);
        }
        foreach ($timeline as $visit) {
            $this->assertFieldNames($visit, [
                'participant', 'startedTs', 'lastPresentTs', 'endedByTs', 'endedTs', 'end', 'boundary', 'hasUndecidedSuccessor',
                'incomplete', 'participantUndecided', 'viewCount', 'actionCount', 'segments', "\0" . AnalyticsVisit::class . "\0events",
            ]);
            foreach ($visit->segments as $segment) {
                $this->assertFieldNames($segment, ['connectionId', 'startedTs', 'lastPresentTs']);
            }
            $this->assertParticipantFields($visit->participant);
            foreach ($visit as $event) {
                $this->assertFieldNames($event, ['fact', 'sourceKey', 'occurrence', 'positionInMillisecond']);
                $this->assertFactFields($event->fact);
            }
        }
        foreach ($timeline->unassignedFacts() as $entry) {
            $this->assertFieldNames($entry, ['fact', 'reason', 'occurrence', 'sourceKey']);
            $this->assertFactFields($entry->fact);
        }
    }

    private function assertFactFields(AnalyticsVisitFact $fact): void
    {
        $this->assertFieldNames($fact, [
            'browserSessionId', 'ts', 'kind', 'sessionId', 'userId', 'subjectUserId',
            'pageKey', 'viewNo', 'pageOpeningKey', 'pageName', 'actionKey', 'actionName', 'participant',
            'hasActorConflict', 'hasPageMatch', 'isConnectionOpeningProven', 'isPageSessionOpening',
        ]);
        $this->assertParticipantFields($fact->participant);
    }

    private function assertParticipantFields(?AnalyticsVisitParticipant $participant): void
    {
        if ($participant !== null) {
            $this->assertFieldNames($participant, ['kind', 'userId', 'subjectUserId']);
        }
    }

    /** @param list<string> $expected Allowed property names, including the scope of private properties */
    private function assertFieldNames(object $value, array $expected): void
    {
        $this->assertEqualsCanonicalizing($expected, array_keys(get_mangled_object_vars($value)), $value::class);
    }
}

<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Demo\Chat\Agents\Hilos\DataExportAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Demo\Chat\Tests\Fixtures\VisitPublicationFixture;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsActionActor;
use Hilos\Core\Analytics\AnalyticsActionActorKind;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
use Hilos\Core\Analytics\AnalyticsPageView;
use Hilos\Core\Analytics\AnalyticsPageViewKind;
use Hilos\Core\Analytics\AnalyticsPersonEvent;
use Hilos\Core\Analytics\AnalyticsStore;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\DataExport\DataExportState;
use Hilos\Database\Database;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\HilosException;
use JsonException;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveIteratorIterator;
use Throwable;

/** The project seam includes only the author's messages and the rename target's history. */
final class DataExportTest extends IntegrationTestCase
{
    /** Analytics tables written by the fixture, children before their parents. */
    private const array ANALYTICS_CLEANUP_ORDER = [
        'hilos_analytics_visit_anchor', 'hilos_analytics_visit_event', 'hilos_analytics_visit_record',
        'hilos_analytics_visit_snapshot', 'hilos_analytics_visit_head', 'hilos_analytics_visit_input',
        'hilos_analytics_setting_change', 'hilos_analytics_browser_entry', 'hilos_analytics_user_action_actor',
        'hilos_analytics_user_action', 'hilos_analytics_page_session', 'hilos_analytics_ws_connection', 'hilos_analytics_ws_run_end',
        'hilos_analytics_person_event', 'hilos_analytics_api_request', 'hilos_analytics_browser_session',
        'hilos_analytics_page', 'hilos_analytics_page_view', 'hilos_analytics_page_params', 'hilos_analytics_action_name',
        'hilos_analytics_payload_json', 'hilos_analytics_user_agent', 'hilos_analytics_accept_language',
    ];

    /** 2026-10-22T23:30:00Z: a moment whose date in Warsaw or Auckland is already the next day. */
    private const int EVENT_MOMENT_MS = 1792711800000;
    /** 2026-01-01T00:00:00Z in epoch milliseconds, when the cases order their copies. */
    private const int ORDERED_AT = 1767225600000;

    private string $directory;
    private ?FsContext $previousFs;
    private ?SignalRouter $previousRouter;
    private ?DataExportAgent $agent = null;

    /** @var array<string, int> Analytics high water marks owned by this test instance only */
    private array $analyticsBaseline = [];

    /** @var list<int> People created by this case */
    private array $userIds = [];

    /** @var list<int> Feed events created by this case */
    private array $eventIds = [];

    /** @var list<int> Published registry files created by this case */
    private array $fileIds = [];

    /** Creates separate attachment and archive storage for this case. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->previousRouter = Hilos::$sr;
        Hilos::initSignalRouter(new ChatSignalRouter());
        $this->directory = sys_get_temp_dir() . '/chat-export-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        mkdir($this->directory . '/published');
        $this->previousFs = Hilos::$fs;
        Hilos::$fs = new ChatExportTestFs($this->directory);
        Hilos::$fs->configure();
        // Retain the input guard and pre-existing source and dictionary rows.
        foreach (self::ANALYTICS_CLEANUP_ORDER as $table) {
            Database::sql('SELECT COALESCE(MAX(`id`), 0) AS `id` FROM `' . $table . '`');
            $this->analyticsBaseline[$table] = (int)Database::field('id');
        }
    }

    /** Removes owned rows even after a failed assertion, then releases the agent, bindings and files. */
    protected function tearDown(): void
    {
        try {
            $this->removeFixtureRows();
        } finally {
            try {
                if ($this->agent !== null) {
                    $this->underAgent($this->agent, fn () => $this->agent->onStop());
                }
            } finally {
                if ($this->agent !== null) {
                    TruthSourceRegistry::unregisterAgent($this->agent->getId());
                    SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->agent->getId()));
                }
                Hilos::$fs = $this->previousFs;
                Hilos::$sr = $this->previousRouter;
                try {
                    foreach (['published', 'exports'] as $directory) {
                        foreach (glob($this->directory . '/' . $directory . '/*') as $file) {
                            unlink($file);
                        }
                        if (is_dir($this->directory . '/' . $directory)) {
                            rmdir($this->directory . '/' . $directory);
                        }
                    }
                    rmdir($this->directory);
                } finally {
                    parent::tearDown();
                }
            }
        }
    }

    /**
     * @throws HilosException When seeding or the real export agent fails
     * @throws JsonException When the archive's JSON cannot be decoded
     */
    public function testExportsOwnChatRowsAndAttachmentBytes(): void
    {
        $personId = $this->createUser('Exporting');
        $otherId = $this->createUser('Other');
        $this->eventIds[] = (int)Hilos::$db->events->actions->addUserRegistered($personId)->id;
        $this->eventIds[] = (int)$this->feedLineFor(
            Hilos::$db->userRenames->actions->add($personId, $personId, 'Before', 'Exporting'),
        )->id;
        $this->eventIds[] = (int)$this->feedLineFor(
            Hilos::$db->userRenames->actions->add($otherId, $personId, 'Other before', 'Other'),
        )->id;
        $file = $this->keepRegistryFile($personId, 'note.txt', "my attachment\n");
        $this->fileIds[] = (int)$file->id;
        $this->eventIds[] = (int)Hilos::$db->events->actions->addMessage('my message', userId: $personId, fileIds: [(int)$file->id])->id;
        $this->eventIds[] = (int)Hilos::$db->events->actions->addMessage('foreign message', userId: $otherId)->id;
        $agent = $this->agent = new DataExportAgent();
        $this->startAgent($agent);
        ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static function () use ($agent, $personId): void {
            Hilos::$db->dataExports->actions->order($personId, self::ORDERED_AT);
            $agent->onTick();
        });

        $export = Hilos::$db->dataExports->ofUser($personId);
        self::assertNotNull($export);
        self::assertSame(DataExportState::READY, $export->state);
        $archive = new PharData($this->directory . '/exports/' . $export->storedName);
        self::assertSame(
            ['schemaVersion' => 1, 'attribution' => 'authenticated_event_actor', 'parts' => 0],
            json_decode($archive['analytics_person.json']->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        $chat = json_decode($archive['chat.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['name' => 'Exporting'], $chat['profile']);
        self::assertCount(1, $chat['messages']);
        self::assertSame('my message', $chat['messages'][0]['text']);
        // The name and the bytes are the registry row's; the archive path is its stored name (HIL-144).
        self::assertSame([['filename' => 'note.txt', 'file' => 'files/' . $file->storedName]], $chat['messages'][0]['attachments']);
        self::assertSame("my attachment\n", $archive['files/' . $file->storedName]->getContent());
        self::assertNotNull($chat['registeredAt']);
        self::assertArrayNotHasKey('renames', $chat, 'The renames are the framework\'s section');
        $renames = json_decode($archive['renames.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $renames);
        self::assertSame('Before', $renames[0]['from']);
        self::assertSame('Exporting', $renames[0]['to']);
        self::assertStringNotContainsString('Other', $archive['chat.json']->getContent());
        self::assertStringNotContainsString('foreign', $archive['chat.json']->getContent());
    }

    /** @return iterable<string, array{string, string, string}> Mode, the zone it gives Alice, and her page open's moment in it */
    public static function exportZones(): iterable
    {
        yield 'recipient' => ['recipient', 'Europe/Warsaw', '2026-10-23T01:30:00.502+02:00'];
        yield 'project' => ['project', 'Pacific/Auckland', '2026-10-23T12:30:00.502+13:00'];
        yield 'utc' => ['utc', 'UTC', '2026-10-22T23:30:00.502+00:00'];
    }

    /**
     * Checks each archive's complete index and numbered parts. The shared browser supplies events
     * for distinct actors and Alice's merged accounts. The selected zone governs the timestamp
     * notation of the analytics and project sections.
     *
     * @param string $mode Exact server text policy
     * @param string $zone Zone the policy gives Alice
     * @param string $pageOpenedAt Her folded account's page open as the archive must carry it
     * @throws HilosException When event storage or archive creation fails
     * @throws JsonException When an archive part cannot be decoded
     */
    #[DataProvider('exportZones')]
    public function testAnalyticsPartsUseTheExactActorAndIncludeFoldedAccounts(string $mode, string $zone, string $pageOpenedAt): void
    {
        $aliceId = $this->createUser('Alice');
        $bobId = $this->createUser('Bob');
        $adminId = $this->createUser('Administrator');
        $foldedId = $this->createUser('Folded');
        $olderId = $this->createUser('Older');
        Hilos::$db->users[$aliceId]->actions->setTimeZone('Europe/Warsaw');
        Hilos::$db->userMerges->actions->add($foldedId, $aliceId);
        Hilos::$db->userMerges->actions->add($olderId, $foldedId);
        $registration = Hilos::$db->events->actions->addUserRegistered($aliceId);
        $this->eventIds[] = (int)$registration->id;
        $message = Hilos::$db->events->actions->addMessage('my message', userId: $aliceId);
        $this->eventIds[] = (int)$message->id;

        $store = new AnalyticsStore();
        $browserToken = 'shared-browser-' . bin2hex(random_bytes(8));
        $sessionId = $store->ensureBrowserSession($browserToken, null, null, self::EVENT_MOMENT_MS - 600_000);
        $guestSource = $this->storeBrowserEntry($store, $sessionId, 'guest-arrival', self::EVENT_MOMENT_MS - 1);
        $launch = $this->storeEndedLaunch($store, $sessionId, self::EVENT_MOMENT_MS + 600_000);
        $store->setBrowserSessionIdentity($browserToken, 'user_id', (string)$aliceId, self::EVENT_MOMENT_MS);
        // All 501 actions share one moment. The last name makes the id tie-breaker visible in the archive.
        $aliceActionKey = bin2hex(random_bytes(16));
        $aliceLastAction = new AnalyticsPersonEvent(
            $browserToken, $aliceId, null, 11, AnalyticsPersonEvent::ACTION, 'alice_last_action',
            null, null, '127.0.0.1', self::EVENT_MOMENT_MS + 1, $aliceActionKey,
        );
        for ($row = 1; $row <= 501; $row++) {
            $store->insertPersonEvent($row === 501 ? $aliceLastAction : new AnalyticsPersonEvent(
                $browserToken, $aliceId, null, 11, AnalyticsPersonEvent::ACTION, 'alice_action',
                null, null, '127.0.0.1', self::EVENT_MOMENT_MS + 1,
            ));
        }
        $keyedAliceRows = 'SELECT `id` FROM `hilos_analytics_person_event` WHERE `action_key` = UNHEX(?)';
        $beforeRepeat = Database::sql($keyedAliceRows, [$aliceActionKey])->rows();
        self::assertCount(1, $beforeRepeat);
        $store->insertPersonEvent($aliceLastAction);
        self::assertSame($beforeRepeat, Database::sql($keyedAliceRows, [$aliceActionKey])->rows());

        $store->insertPersonEvent(new AnalyticsPersonEvent(
            $browserToken, $olderId, null, 12, AnalyticsPersonEvent::PAGE_OPEN,
            null, 'chat', ['room' => 'mine'], '2001:db8::1', self::EVENT_MOMENT_MS + 502,
        ));
        $store->setBrowserSessionIdentity($browserToken, 'user_id', (string)$bobId, self::EVENT_MOMENT_MS + 503);
        $bobActionKey = bin2hex(random_bytes(16));
        $store->insertPersonEvent(new AnalyticsPersonEvent(
            $browserToken, $bobId, $aliceId, 13, AnalyticsPersonEvent::ACTION, 'bob_action',
            null, null, '127.0.0.2', self::EVENT_MOMENT_MS + 503, $bobActionKey,
        ));
        $bobSource = $this->storeBrowserEntry($store, $sessionId, 'bob-arrival', self::EVENT_MOMENT_MS + 504);
        $attemptMarkers = $this->storeActionAttempts($store, $sessionId, $aliceId, $bobId, $aliceActionKey, $bobActionKey);
        $viewMarkers = $this->storePageViews($store, $sessionId);
        $visitMarkers = $this->publishEarlierVisits($store, $browserToken, $sessionId, $aliceId, $bobId, $olderId, $foldedId, $adminId);

        $agent = $this->agent = new DataExportAgent();
        $this->startAgent($agent);
        $people = [$aliceId, $bobId, $adminId];
        $this->withZoneEnvironment($mode, 'Pacific/Auckland', static function () use ($agent, $people): void {
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static function () use ($agent, $people): void {
                foreach ($people as $person) {
                    Hilos::$db->dataExports->actions->order($person, self::ORDERED_AT);
                }
                foreach ($people as $person) {
                    $agent->onTick();
                }
            });
        });

        $alice = Hilos::$db->dataExports->ofUser($aliceId);
        $bob = Hilos::$db->dataExports->ofUser($bobId);
        self::assertSame(DataExportState::READY, $alice?->state);
        self::assertSame(DataExportState::READY, $bob?->state);
        self::assertSame($zone, $alice->timeZone);
        $aliceArchive = new PharData($this->directory . '/exports/' . $alice->storedName);
        $bobArchive = new PharData($this->directory . '/exports/' . $bob->storedName);
        [$first, $second] = self::readAnalyticsParts($aliceArchive, [
            'analytics_person_000001.json' => 500,
            'analytics_person_000002.json' => 2,
        ]);
        self::assertSame(array_fill(0, 500, 'alice_action'), array_column($first, 'name'));
        self::assertSame('alice_last_action', $second[0]['name']);
        self::assertSame('chat', $second[1]['page']);
        self::assertSame(['room' => 'mine'], $second[1]['params']);
        self::assertSame('2001:db8::1', $second[1]['address']);
        self::assertSame($pageOpenedAt, $second[1]['at']);
        $chat = json_decode($aliceArchive['chat.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        foreach ([[$message->timestamp, $chat['messages'][0]['sentAt']], [$registration->timestamp, $chat['registeredAt']]] as [$stored, $written]) {
            self::assertSame(DateTimeImmutable::createFromTimestamp($stored / TimeConstants::MS_PER_SECOND)
                ->setTimezone(new DateTimeZone($zone))->format('Y-m-d\\TH:i:s.vP'), $written);
        }
        self::assertStringNotContainsString('shared-browser', $aliceArchive['analytics_person_000001.json']->getContent());
        self::assertStringNotContainsString('bob_action', $aliceArchive['analytics_person_000002.json']->getContent());

        [$bobPart] = self::readAnalyticsParts($bobArchive, ['analytics_person_000001.json' => 1]);
        self::assertSame('bob_action', $bobPart[0]['name']);
        self::assertSame($aliceId, $bobPart[0]['subjectUserId']);
        self::assertStringNotContainsString('alice_action', $bobArchive['analytics_person_000001.json']->getContent());
        $admin = Hilos::$db->dataExports->ofUser($adminId);
        self::assertSame(DataExportState::READY, $admin?->state);
        $adminArchive = new PharData($this->directory . '/exports/' . $admin->storedName);
        [$adminPart] = self::readAnalyticsParts($adminArchive, ['analytics_person_000001.json' => 1]);
        self::assertSame(['admin_action', $aliceId], [$adminPart[0]['name'], $adminPart[0]['subjectUserId']]);
        foreach ([$second[0], $bobPart[0], $adminPart[0]] as $linkedAction) {
            self::assertNull($linkedAction['page']);
            self::assertNull($linkedAction['params']);
        }
        foreach ([...$first, ...$second, ...$bobPart, ...$adminPart] as $event) {
            self::assertSame(
                ['at', 'kind', 'name', 'page', 'params', 'address', 'sessionId', 'browserSessionId', 'subjectUserId'],
                array_keys($event),
            );
        }
        foreach ([$aliceArchive, $bobArchive, $adminArchive] as $archive) {
            foreach (new RecursiveIteratorIterator($archive) as $file) {
                $contents = $file->getContent();
                if ($archive !== $adminArchive) {
                    self::assertStringNotContainsString('admin_action', $contents, $file->getFilename());
                }
                foreach ([...$guestSource, ...$bobSource, ...$launch, ...$attemptMarkers, ...$viewMarkers, ...$visitMarkers] as $marker) {
                    self::assertStringNotContainsStringIgnoringCase($marker, $contents, $file->getFilename());
                }
                foreach ([
                    'entryKey', 'entry_key', 'referrerDomain', 'referrer_domain',
                    'utmSource', 'utmMedium', 'utmCampaign', 'utmTerm', 'utmContent',
                    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
                    'acceptKey', 'accept_key', 'nodeId', 'node_id', 'runKey', 'run_key',
                    'lastPresentTs', 'last_present_ts', 'endedByTs', 'ended_by_ts',
                    'actionKey', 'action_key', 'pageKey', 'page_key', 'pageSessionId', 'page_session_id',
                    'pageOpeningKey', 'page_opening_key', 'pageViewKind', 'page_view_kind', 'viewNo', 'view_no',
                    'actorKind', 'actor_kind', 'userActionId', 'user_action_id',
                    'visitNo', 'visit_no', 'participantKind', 'participant_kind', 'snapshotId', 'snapshot_id',
                    'ownerKey', 'owner_key', 'throughInputId', 'through_input_id', 'publishedGeneration', 'published_generation',
                    'payload', 'payloadJson', 'payload_json', 'payloadJsonId', 'payload_json_id', 'body',
                ] as $field) {
                    self::assertStringNotContainsString('"' . $field . '"', $contents, $file->getFilename());
                }
            }
        }
    }

    /**
     * A request without a session belongs to nobody, even when it came from the address of the person's own event.
     *
     * @throws HilosException When event storage or archive creation fails
     * @throws JsonException When an archive part cannot be decoded
     */
    public function testArchiveOmitsARequestWithoutSessionFromThePersonsAddress(): void
    {
        $personId = $this->createUser('Exporting');
        new AnalyticsStore()->insertPersonEvent(new AnalyticsPersonEvent(
            'person-browser-' . bin2hex(random_bytes(8)), $personId, null, 11, AnalyticsPersonEvent::ACTION, 'person_action',
            null, null, '203.0.113.7', self::EVENT_MOMENT_MS,
        ));
        $markers = $this->storeRequestWithoutSession('203.0.113.7', self::EVENT_MOMENT_MS + 1);
        self::assertSame($markers, array_values(Database::sql(
            'SELECT LOWER(HEX(r.`request_key`)) AS `request_key`, TRIM(LEADING \'/\' FROM r.`path`) AS `path`,
                a.`value` AS `user_agent`, l.`value` AS `accept_language`
             FROM `hilos_analytics_person_event` e
             JOIN `hilos_analytics_api_request` r ON r.`ipv4` = e.`ipv4` AND r.`browser_session_id` IS NULL
             JOIN `hilos_analytics_user_agent` a ON a.`id` = r.`user_agent_id`
             JOIN `hilos_analytics_accept_language` l ON l.`id` = r.`accept_language_id`
             WHERE e.`user_id` = ?',
            [$personId],
        )->row() ?? []));

        $agent = $this->agent = new DataExportAgent();
        $this->startAgent($agent);
        ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static function () use ($agent, $personId): void {
            Hilos::$db->dataExports->actions->order($personId, self::ORDERED_AT);
            $agent->onTick();
        });

        $export = Hilos::$db->dataExports->ofUser($personId);
        self::assertSame(DataExportState::READY, $export?->state);
        $archive = new PharData($this->directory . '/exports/' . $export->storedName);
        $events = json_decode($archive['analytics_person_000001.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([['person_action', '203.0.113.7']], array_map(
            static fn (array $event): array => [$event['name'], $event['address']],
            $events,
        ));
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            foreach ($markers as $marker) {
                self::assertStringNotContainsStringIgnoringCase($marker, $file->getContent(), $file->getFilename());
            }
        }
    }

    /**
     * A setting change is recorded without an author: the copy of the person who made it holds their own events
     * and nothing of the change.
     *
     * @throws HilosException When event storage or archive creation fails
     * @throws JsonException When an archive part cannot be decoded
     */
    public function testArchiveOmitsTheSettingChangeMadeBesideThePersonsEvent(): void
    {
        $personId = $this->createUser('Administrator');
        new AnalyticsStore()->insertPersonEvent(new AnalyticsPersonEvent(
            'admin-browser-' . bin2hex(random_bytes(8)), $personId, null, 11, AnalyticsPersonEvent::ACTION, 'admin_action',
            null, null, '203.0.113.7', self::EVENT_MOMENT_MS,
        ));
        $markers = $this->storeSettingChange(self::EVENT_MOMENT_MS + 1);

        $agent = $this->agent = new DataExportAgent();
        $this->startAgent($agent);
        ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static function () use ($agent, $personId): void {
            Hilos::$db->dataExports->actions->order($personId, self::ORDERED_AT);
            $agent->onTick();
        });

        $export = Hilos::$db->dataExports->ofUser($personId);
        self::assertSame(DataExportState::READY, $export?->state);
        $archive = new PharData($this->directory . '/exports/' . $export->storedName);
        $events = json_decode($archive['analytics_person_000001.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['admin_action'], array_column($events, 'name'));
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            foreach ($markers as $marker) {
                self::assertStringNotContainsStringIgnoringCase($marker, $file->getContent(), $file->getFilename());
            }
        }
    }

    /**
     * Written with raw SQL: the export must ignore the row whatever part of the analytics writes it.
     *
     * @param string $ipv4 Address the request came from
     * @param int $ts Start moment in Unix milliseconds
     * @return list<string> Request key, path without its slash, User-Agent and language to look for in the archive
     * @throws HilosException When the request or its dictionary rows cannot be stored
     */
    private function storeRequestWithoutSession(string $ipv4, int $ts): array
    {
        $key = bin2hex(random_bytes(16));
        $path = 'guest-path-' . $key;
        $userAgent = 'guest-agent-' . $key;
        $acceptLanguage = 'guest-language-' . $key;
        $dictionaryIds = [];
        foreach (['hilos_analytics_user_agent' => $userAgent, 'hilos_analytics_accept_language' => $acceptLanguage] as $table => $value) {
            Database::sql(
                "INSERT INTO `{$table}` (`sha1_hash`, `value`, `created_ts`) VALUES (UNHEX(SHA1(?)), ?, ?)",
                [$value, $value, $ts],
            );
            $dictionaryIds[] = Database::lastInsertId();
        }
        Database::sql(
            'INSERT INTO `hilos_analytics_api_request`
                (`request_key`, `method`, `path`, `status_code`, `duration_ms`, `started_ts`, `finished_ts`,
                 `ipv4`, `user_agent_id`, `accept_language_id`)
             VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?, INET_ATON(?), ?, ?)',
            [$key, 'GET', '/' . $path, 200, 15, $ts, $ts + 15, $ipv4, ...$dictionaryIds],
        );

        return [$key, $path, $userAgent, $acceptLanguage];
    }

    /**
     * Written with raw SQL: the export must ignore the row whatever part of the analytics writes it.
     *
     * @param int $ts Moment of the change in Unix milliseconds
     * @return list<string> Change key and setting key to look for in the archive
     * @throws HilosException When the change cannot be stored or read back
     */
    private function storeSettingChange(int $ts): array
    {
        $key = bin2hex(random_bytes(16));
        $settingKey = 'export-setting-' . $key;
        Database::sql(
            'INSERT INTO `hilos_analytics_setting_change` (`change_key`, `setting_key`, `operation`, `changed_ts`)
             VALUES (UNHEX(?), ?, ?, ?)',
            [$key, $settingKey, 'update', $ts],
        );
        $stored = Database::sql(
            'SELECT LOWER(HEX(`change_key`)) AS `change_key`, `setting_key`
             FROM `hilos_analytics_setting_change` WHERE `change_key` = UNHEX(?)',
            [$key],
        )->row();
        $expected = [$key, $settingKey];
        self::assertNotNull($stored);
        self::assertSame($expected, array_values($stored));

        return $expected;
    }

    /**
     * Checks the index and the archive entries independently before reading the numbered parts.
     *
     * @param PharData $archive The person's completed archive
     * @param array<string, int> $expectedParts Numbered filenames and their row counts in part order
     * @return list<list<array<string, mixed>>> Event rows in each numbered part
     * @throws JsonException When the index or a part contains invalid JSON
     */
    private static function readAnalyticsParts(PharData $archive, array $expectedParts): array
    {
        $index = json_decode($archive['analytics_person.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['schemaVersion' => 1, 'attribution' => 'authenticated_event_actor', 'parts' => count($expectedParts)], $index);

        $filenames = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            if (fnmatch('analytics_person_*.json', $file->getFilename())) {
                $filenames[] = $file->getFilename();
            }
        }
        self::assertSame(array_keys($expectedParts), $filenames);

        $parts = [];
        foreach ($filenames as $filename) {
            $part = json_decode($archive[$filename]->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertCount($expectedParts[$filename], $part, $filename);
            $parts[] = $part;
        }
        return $parts;
    }

    /**
     * Publishes visits on the shared browser with a view and an unconfirmed attempt in each.
     * The administrator's takeover also records a personal event.
     *
     * @param AnalyticsStore $store Analytics fixture writer
     * @param string $token Shared browser token for the personal event
     * @param int $sessionId Browser session shared by the visits
     * @param int $aliceId Account receiving the merged history and targeted by the takeover
     * @param int $bobId Account using the same browser
     * @param int $olderId Earlier account merged through the folded account
     * @param int $foldedId Account merged directly into Alice
     * @param int $adminId Actor of the takeover
     * @return list<string> Visit-only names and technical keys excluded from all copies
     * @throws Throwable When the fixture facts or their publication cannot be prepared or verified
     */
    private function publishEarlierVisits(
        AnalyticsStore $store, string $token, int $sessionId, int $aliceId, int $bobId, int $olderId, int $foldedId, int $adminId,
    ): array {
        $actors = [
            [AnalyticsActionActorKind::Guest, null, null],
            [AnalyticsActionActorKind::Account, $olderId, null],
            [AnalyticsActionActorKind::Account, $foldedId, null],
            [AnalyticsActionActorKind::Account, $aliceId, null],
            [AnalyticsActionActorKind::Account, $bobId, null],
            [AnalyticsActionActorKind::Takeover, $adminId, $aliceId],
        ];
        $markers = [$token, 'visit_only_page', 'visit_only_action', 'visit_unconfirmed'];
        $keys = [];
        foreach ($actors as $index => [$kind, $person, $target]) {
            $ts = self::EVENT_MOMENT_MS - 600_000 + $index * 90_000;
            [$tab, $page, $opening, $key, $unknown] = array_map(static fn (): string => bin2hex(random_bytes(16)), range(1, 5));
            array_push($markers, $tab, $page, $opening, $key, $unknown);
            $keys[] = $key;
            $store->openWsConnection($tab, null, $ts, 'west');
            $store->attachWsConnection($tab, $sessionId, $ts);
            $store->openPageSession('west', $page, $tab, 'visit_only_page', null, $ts + 1,
                new AnalyticsPageView($opening, AnalyticsPageViewKind::Open, 0));
            $store->insertUserAction('west', $unknown, $tab, $page, 'visit_unconfirmed', null, $ts + 2);
            $name = $person === $adminId ? 'admin_action' : 'visit_only_action';
            $store->insertUserAction('west', $key, $tab, $page, $name, null, $ts + 3);
            $store->insertActionActor(new AnalyticsActionActor($key, $kind, $person, $target, $ts + 3));
            if ($person === $adminId) {
                $store->insertPersonEvent(new AnalyticsPersonEvent(
                    $token, $adminId, $aliceId, 14, AnalyticsPersonEvent::ACTION, $name, null, null, null, $ts + 3, $key,
                ));
            }
            $store->closeWsConnection($tab, $ts + 4, 'west');
        }
        $store->flushFacts();
        $result = VisitPublicationFixture::publish();
        foreach ($actors as $index => [$kind, $person, $target]) {
            $visit = $result->records[$sessionId][$index];
            self::assertSame([$kind->value, $person, $target, 1, 1], [
                $visit->participantKind, $visit->userId, $visit->subjectUserId, $visit->viewCount, $visit->actionCount,
            ]);
            $events = $result->events[$visit->id];
            self::assertCount(2, $events);
            self::assertSame(['visit_only_page', $keys[$index]], [$events[0]->pageName, $events[1]->actionKey]);
        }
        return $markers;
    }

    /**
     * @param AnalyticsStore $store Analytics fixture writer
     * @param int $sessionId Browser session shared across the account switch
     * @param string $marker Prefix distinguishing one source from another
     * @param int $ts Receipt moment in Unix milliseconds
     * @return list<string> Stored key, domain and labels to look for in the archives
     * @throws HilosException When the arrival cannot be stored
     */
    private function storeBrowserEntry(AnalyticsStore $store, int $sessionId, string $marker, int $ts): array
    {
        $key = bin2hex(random_bytes(16));
        $domain = $marker . '.example';
        $source = $marker . '-source';
        $medium = $marker . '-medium';
        $campaign = $marker . '-campaign';
        $term = $marker . '-term';
        $content = $marker . '-content';
        $entry = AnalyticsBrowserEntry::fromBrowser('https://chat.example', $key, $domain, $source, $medium, $campaign, $term, $content);
        self::assertNotNull($entry);

        $acceptKey = $marker . '-' . $key;
        $store->openWsConnection($acceptKey, null, $ts);
        $store->attachWsConnection($acceptKey, $sessionId, $ts);
        self::assertNotNull($store->insertBrowserEntry($entry, $acceptKey, $ts));

        $stored = Database::sql(
            'SELECT LOWER(HEX(e.`entry_key`)) AS `entry_key`, e.`referrer_domain`, e.`utm_source`, e.`utm_medium`,
                e.`utm_campaign`, e.`utm_term`, e.`utm_content`
             FROM `hilos_analytics_browser_entry` e
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = e.`ws_connection_id`
             WHERE c.`browser_session_id` = ? AND c.`accept_key` = ?',
            [$sessionId, $acceptKey],
        )->row();
        $expected = [$key, $domain, $source, $medium, $campaign, $term, $content];
        self::assertNotNull($stored);
        self::assertSame($expected, array_values($stored));

        return $expected;
    }

    /**
     * Stores two admitted actions, a guest attempt, an unconfirmed attempt, a refusal and standalone evidence.
     *
     * @param AnalyticsStore $store Analytics fixture writer
     * @param int $sessionId Shared browser session
     * @param int $aliceId Account whose copy includes the replayed action
     * @param int $bobId Actor who acted on behalf of Alice
     * @param string $aliceActionKey Key of Alice's replayed action
     * @param string $bobActionKey Key of Bob's action for Alice
     * @return list<string> Stored keys, excluded names and payload markers to look for in both archives
     */
    private function storeActionAttempts(
        AnalyticsStore $store,
        int $sessionId,
        int $aliceId,
        int $bobId,
        string $aliceActionKey,
        string $bobActionKey,
    ): array {
        $nodeId = 'export-action-test-node';
        $acceptKey = 'action-tab-' . bin2hex(random_bytes(8));
        $pageKey = bin2hex(random_bytes(16));
        $guestKey = bin2hex(random_bytes(16));
        $unconfirmedKey = bin2hex(random_bytes(16));
        $refusedKey = bin2hex(random_bytes(16));
        $evidenceOnlyKey = bin2hex(random_bytes(16));
        $bodyMarker = 'unexported-action-body';
        $roomMarker = 'attempt-only-room';
        $attempts = [
            [$guestKey, 'guest_attempt', AnalyticsActionActorKind::Guest, null, null, null, self::EVENT_MOMENT_MS - 1],
            [$unconfirmedKey, 'unconfirmed_attempt', null, null, null, null, self::EVENT_MOMENT_MS],
            [$refusedKey, 'refused_attempt', AnalyticsActionActorKind::Account, $aliceId, null, null, self::EVENT_MOMENT_MS],
            [$aliceActionKey, 'alice_last_action', AnalyticsActionActorKind::Account, $aliceId, null, $aliceId, self::EVENT_MOMENT_MS + 1],
            [$bobActionKey, 'bob_action', AnalyticsActionActorKind::Takeover, $bobId, $aliceId, $bobId, self::EVENT_MOMENT_MS + 503],
        ];
        $store->openWsConnection($acceptKey, null, self::EVENT_MOMENT_MS - 2);
        $store->attachWsConnection($acceptKey, $sessionId, self::EVENT_MOMENT_MS - 2);

        $expected = [];
        foreach ($attempts as [$key, $name, $kind, $userId, $subjectId, $admittedActorId, $ts]) {
            self::assertNotNull($store->insertUserAction($nodeId, $key, $acceptKey, $pageKey, $name, ['message' => $bodyMarker], $ts));
            if ($kind !== null) {
                $store->insertActionActor(new AnalyticsActionActor($key, $kind, $userId, $subjectId, $ts));
            }
            $expected[] = [
                $key, $name, $pageKey, $pageKey, $roomMarker, $bodyMarker, $kind?->value,
                $userId === null ? null : (string)$userId,
                $subjectId === null ? null : (string)$subjectId,
                $admittedActorId === null ? null : (string)$admittedActorId,
            ];
        }
        // The opening reaches the store after its attempts, on the same connection.
        self::assertNotNull($store->openPageSession($nodeId, $pageKey, $acceptKey, 'chat', ['room' => $roomMarker], self::EVENT_MOMENT_MS - 2));
        $store->insertActionActor(new AnalyticsActionActor(
            $evidenceOnlyKey, AnalyticsActionActorKind::Account, $bobId, null, self::EVENT_MOMENT_MS + 504,
        ));

        $stored = Database::sql(
            'SELECT LOWER(HEX(a.`action_key`)), n.`name`, LOWER(HEX(a.`page_key`)), LOWER(HEX(p.`session_key`)),
                JSON_UNQUOTE(JSON_EXTRACT(pp.`params_json`, "$.room")) AS `room`,
                JSON_UNQUOTE(JSON_EXTRACT(b.`payload_json`, "$.message")) AS `message`,
                w.`actor_kind`, w.`user_id`, w.`subject_user_id`, e.`user_id` AS `admitted_actor_id`
             FROM `hilos_analytics_user_action` a
             JOIN `hilos_analytics_ws_connection` c ON c.`id` = a.`ws_connection_id`
             JOIN `hilos_analytics_action_name` n ON n.`id` = a.`action_name_id`
             JOIN `hilos_analytics_page_session` p ON p.`id` = a.`page_session_id` AND p.`ws_connection_id` = c.`id`
             JOIN `hilos_analytics_page_params` pp ON pp.`id` = p.`page_params_id`
             JOIN `hilos_analytics_payload_json` b ON b.`id` = a.`payload_json_id`
             LEFT JOIN `hilos_analytics_user_action_actor` w ON w.`action_key` = a.`action_key`
             LEFT JOIN `hilos_analytics_person_event` e ON e.`action_key` = a.`action_key`
             WHERE c.`browser_session_id` = ? AND c.`accept_key` = ? ORDER BY a.`id`',
            [$sessionId, $acceptKey],
        )->rows();
        self::assertSame($expected, array_map(array_values(...), $stored));

        $evidenceOnly = Database::sql(
            'SELECT w.`actor_kind`, w.`user_id`, a.`id` AS `attempt_id`, e.`id` AS `event_id`
             FROM `hilos_analytics_user_action_actor` w
             LEFT JOIN `hilos_analytics_user_action` a ON a.`action_key` = w.`action_key`
             LEFT JOIN `hilos_analytics_person_event` e ON e.`action_key` = w.`action_key`
             WHERE w.`action_key` = UNHEX(?)',
            [$evidenceOnlyKey],
        )->rows();
        self::assertSame([['account', (string)$bobId, null, null]], array_map(array_values(...), $evidenceOnly));

        return [
            $acceptKey, $pageKey, $aliceActionKey, $bobActionKey, $evidenceOnlyKey, $bodyMarker, $roomMarker,
            $guestKey, 'guest_attempt', $unconfirmedKey, 'unconfirmed_attempt', $refusedKey, 'refused_attempt',
        ];
    }

    /**
     * Stores the views of one opening: a guest opens the page and changes it, the tab comes back signed in on
     * another connection and changes it twice more. A change of a page whose opening was never loaded stands apart.
     *
     * The last signed-in view carries the very parameters and moment of the person's own page event, so that a copy
     * reading the views too would repeat it.
     *
     * @param AnalyticsStore $store Analytics fixture writer
     * @param int $sessionId Browser session the tabs belong to
     * @return list<string> Stored keys and the room values only the views carry, to look for in the archives
     * @throws HilosException When the views cannot be stored or read back
     */
    private function storePageViews(AnalyticsStore $store, int $sessionId): array
    {
        $nodeId = 'export-view-test-node';
        $guestTab = 'guest-view-tab-' . bin2hex(random_bytes(8));
        $memberTab = 'member-view-tab-' . bin2hex(random_bytes(8));
        [$guestPage, $memberPage, $lostPage, $opening, $lostOpening] = array_map(
            static fn (): string => bin2hex(random_bytes(16)),
            range(1, 5),
        );
        $expected = [
            [$guestPage, '0', $opening, 'open', 'guest-view-first', (string)(self::EVENT_MOMENT_MS - 20), $guestTab, (string)$sessionId],
            [$guestPage, '1', $opening, 'change', 'guest-view-second', (string)(self::EVENT_MOMENT_MS - 10), $guestTab, (string)$sessionId],
            [$memberPage, '1', $opening, 'change', 'signed-in-view', (string)(self::EVENT_MOMENT_MS + 400), $memberTab, (string)$sessionId],
            [$memberPage, '2', $opening, 'change', 'mine', (string)(self::EVENT_MOMENT_MS + 502), $memberTab, (string)$sessionId],
            [$lostPage, '1', $lostOpening, 'change', 'unlinked-view', (string)(self::EVENT_MOMENT_MS + 503), null, null],
        ];

        foreach ([[$guestTab, self::EVENT_MOMENT_MS - 30], [$memberTab, self::EVENT_MOMENT_MS + 300]] as [$acceptKey, $ts]) {
            $store->openWsConnection($acceptKey, null, $ts);
            $store->attachWsConnection($acceptKey, $sessionId, $ts);
        }
        self::assertNotNull($store->openPageSession(
            $nodeId, $guestPage, $guestTab, 'chat', ['room' => 'guest-view-first'], self::EVENT_MOMENT_MS - 20,
            new AnalyticsPageView($opening, AnalyticsPageViewKind::Open, 0),
        ));
        // The return after the sign-in subscribes under the parameters already viewed, which is no view.
        self::assertNotNull($store->openPageSession(
            $nodeId, $memberPage, $memberTab, 'chat', ['room' => 'guest-view-second'], self::EVENT_MOMENT_MS + 300,
            new AnalyticsPageView($opening, AnalyticsPageViewKind::Repeat, 0),
        ));
        foreach ($expected as [$pageKey, $viewNo, $openingKey, $kind, $room, $ts]) {
            if ($kind === AnalyticsPageViewKind::Change->value) {
                $store->updatePageSession(
                    $pageKey, ['room' => $room], (int)$ts, new AnalyticsPageView($openingKey, AnalyticsPageViewKind::Change, (int)$viewNo),
                );
            }
        }
        $store->flushFacts();

        $stored = Database::sql(
            'SELECT LOWER(HEX(v.`page_key`)), v.`view_no`, LOWER(HEX(v.`page_opening_key`)), v.`page_view_kind`,
                JSON_UNQUOTE(JSON_EXTRACT(pp.`params_json`, "$.room")) AS `room`, v.`created_ts`, c.`accept_key`, c.`browser_session_id`
             FROM `hilos_analytics_page_view` v
             JOIN `hilos_analytics_page_params` pp ON pp.`id` = v.`page_params_id`
             LEFT JOIN `hilos_analytics_page_session` p ON p.`session_key` = v.`page_key`
             LEFT JOIN `hilos_analytics_ws_connection` c ON c.`id` = p.`ws_connection_id`
             WHERE v.`page_opening_key` IN (UNHEX(?), UNHEX(?)) ORDER BY v.`created_ts`',
            [$opening, $lostOpening],
        )->rows();
        self::assertSame($expected, array_map(array_values(...), $stored));

        return [
            $guestTab, $memberTab, $guestPage, $memberPage, $lostPage, $opening, $lostOpening,
            'guest-view-first', 'guest-view-second', 'signed-in-view', 'unlinked-view',
        ];
    }

    /**
     * Stores two tabs of the browser: one a master's launch held until it ended, one without a proven opening.
     *
     * @param AnalyticsStore $store Analytics fixture writer
     * @param int $sessionId Browser session the tabs belong to
     * @param int $ts Opening moment in Unix milliseconds
     * @return list<string> Stored keys, address, node and bounds to look for in the archives
     * @throws HilosException When the tabs or the end of the launch cannot be stored
     */
    private function storeEndedLaunch(AnalyticsStore $store, int $sessionId, int $ts): array
    {
        $held = 'held-tab-' . bin2hex(random_bytes(8));
        $unproven = 'unproven-tab-' . bin2hex(random_bytes(8));
        $node = 'export-node-' . bin2hex(random_bytes(8));
        $runKey = bin2hex(random_bytes(16));
        $store->openWsConnection($held, '203.0.113.9', $ts, $node, $runKey);
        $store->attachWsConnection($held, $sessionId, $ts);
        $store->attachWsConnection($unproven, $sessionId, $ts);
        $store->addConnectionPresence($node, $held, $ts + 17);
        $store->flushFacts();
        $store->recordWsRunEnd($node, $runKey, $ts + 29);

        $stored = Database::sql(
            'SELECT c.`accept_key`, INET_NTOA(c.`opened_ipv4`) AS `address`, c.`node_id`, LOWER(HEX(e.`run_key`)) AS `run_key`,
                c.`last_present_ts`, e.`ended_by_ts`
             FROM `hilos_analytics_ws_connection` c
             LEFT JOIN `hilos_analytics_ws_run_end` e ON e.`node_id` = c.`node_id` AND e.`run_key` = c.`run_key`
             WHERE c.`browser_session_id` = ? AND c.`accept_key` IN (?, ?) ORDER BY c.`id`',
            [$sessionId, $held, $unproven],
        )->rows();
        $markers = [$held, '203.0.113.9', $node, $runKey, (string)($ts + 17), (string)($ts + 29)];
        self::assertSame(
            [$markers, [$unproven, null, null, null, null, null]],
            array_map(array_values(...), $stored),
        );

        return [...$markers, $unproven];
    }

    /**
     * @param string $mode Exact server text policy for the call
     * @param string $project Project zone for the call
     * @param callable(): void $build Work done under that policy
     */
    private function withZoneEnvironment(string $mode, string $project, callable $build): void
    {
        $previousMode = getenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name);
        $previousProject = getenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        try {
            putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . '=' . $mode);
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=' . $project);
            $build();
        } finally {
            putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . ($previousMode === false ? '' : '=' . $previousMode));
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . ($previousProject === false ? '' : '=' . $previousProject));
        }
    }

    /**
     * @param string $name Fixture display name
     * @return int Created person, retained for cleanup before any assertion runs
     */
    private function createUser(string $name): int
    {
        $id = (int)Hilos::$db->users->actions->createWithName($name)->id;
        $this->userIds[] = $id;

        return $id;
    }

    /** Removes the case's dependent rows before its files and people, through existing mounted actions. */
    private function removeFixtureRows(): void
    {
        foreach ($this->analyticsBaseline as $table => $id) {
            Database::sqlRun('DELETE FROM `' . $table . '` WHERE `id` > ?', [$id]);
        }
        if ($this->agent !== null) {
            $this->underAgent($this->agent, function (): void {
                foreach ($this->userIds as $userId) {
                    Hilos::$db->dataExports->ofUser($userId)?->actions->delete();
                }
            });
        }
        Hilos::$db->eventAttachments->actions->deleteForMessages($this->eventIds);
        foreach ($this->userIds as $userId) {
            Hilos::$db->eventMessages->actions->deleteByAuthor($userId);
            Hilos::$db->eventUserRegistrations->actions->deleteByTarget($userId);
            Hilos::$db->userRenames->actions->deleteByUser($userId);
            Hilos::$db->userMerges->actions->deleteForUser($userId);
        }
        Hilos::$db->events->actions->deleteByIds($this->eventIds);
        foreach ($this->fileIds as $fileId) {
            Hilos::$db->files[$fileId]->actions->delete();
        }
        foreach ($this->userIds as $userId) {
            Hilos::$db->users[$userId]->actions->delete();
        }
    }
}

final class ChatExportTestFs extends FsContext
{
    /** @param string $directory Private test root */
    public function __construct(private readonly string $directory) { }

    /** Registers the files registry's directory and the export directory. */
    public function configure(): void
    {
        $this->registerDirectory(self::FILES, $this->directory . '/published', DirectoryScope::CLUSTER);
        $this->registerDirectory(self::DATA_EXPORT, $this->directory . '/exports', DirectoryScope::CLUSTER);
    }
}

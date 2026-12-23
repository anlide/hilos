<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Demo\Chat\Agents\Hilos\DataExportAgent;
use Demo\Chat\Core\Router\ChatSignalRouter;
use Demo\Chat\Hilos;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Core\Analytics\AnalyticsBrowserEntry;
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

/** The project seam includes only the author's messages and the rename target's history. */
final class DataExportTest extends IntegrationTestCase
{
    /** Analytics tables written by the fixture, children before their parents. */
    private const array ANALYTICS_CLEANUP_ORDER = [
        'hilos_analytics_browser_entry', 'hilos_analytics_ws_connection',
        'hilos_analytics_person_event', 'hilos_analytics_browser_session',
        'hilos_analytics_page', 'hilos_analytics_page_params', 'hilos_analytics_action_name',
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
        // AnalyticsStore's tables have no mounted DbCollection; retain pre-existing dictionary rows.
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
     * The last user of a shared browser does not own the earlier actor's facts, whichever zone the
     * copy is written in: the zone changes only the notation of the analytics and project sections.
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
        $sessionId = $store->ensureBrowserSession($browserToken, null, null, self::EVENT_MOMENT_MS - 1);
        $guestSource = $this->storeBrowserEntry($store, $sessionId, 'guest-arrival', self::EVENT_MOMENT_MS - 1);
        $store->setBrowserSessionIdentity($browserToken, 'user_id', (string)$aliceId, self::EVENT_MOMENT_MS);
        // Every Alice row has the same source moment: the second part needs the id tie-breaker.
        for ($row = 1; $row <= 501; $row++) {
            $store->insertPersonEvent(new AnalyticsPersonEvent(
                $browserToken, $aliceId, null, 11, AnalyticsPersonEvent::ACTION, 'alice_action',
                null, null, '127.0.0.1', self::EVENT_MOMENT_MS + 1,
            ));
        }
        $store->insertPersonEvent(new AnalyticsPersonEvent(
            $browserToken, $olderId, null, 12, AnalyticsPersonEvent::PAGE_OPEN,
            null, 'chat', ['room' => 'mine'], '2001:db8::1', self::EVENT_MOMENT_MS + 502,
        ));
        $store->setBrowserSessionIdentity($browserToken, 'user_id', (string)$bobId, self::EVENT_MOMENT_MS + 503);
        $store->insertPersonEvent(new AnalyticsPersonEvent(
            $browserToken, $bobId, $aliceId, 13, AnalyticsPersonEvent::ACTION, 'bob_action',
            null, null, '127.0.0.2', self::EVENT_MOMENT_MS + 503,
        ));
        $bobSource = $this->storeBrowserEntry($store, $sessionId, 'bob-arrival', self::EVENT_MOMENT_MS + 504);

        $agent = $this->agent = new DataExportAgent();
        $this->startAgent($agent);
        $this->withZoneEnvironment($mode, 'Pacific/Auckland', static function () use ($agent, $aliceId, $bobId): void {
            ExecutionContext::run(new ExecutionFrame(agentId: $agent->getId()), static function () use ($agent, $aliceId, $bobId): void {
                Hilos::$db->dataExports->actions->order($aliceId, self::ORDERED_AT);
                Hilos::$db->dataExports->actions->order($bobId, self::ORDERED_AT);
                $agent->onTick();
                $agent->onTick();
            });
        });

        $alice = Hilos::$db->dataExports->ofUser($aliceId);
        $bob = Hilos::$db->dataExports->ofUser($bobId);
        self::assertSame(DataExportState::READY, $alice?->state);
        self::assertSame(DataExportState::READY, $bob?->state);
        self::assertSame($zone, $alice->timeZone);
        $aliceArchive = new PharData($this->directory . '/exports/' . $alice->storedName);
        $bobArchive = new PharData($this->directory . '/exports/' . $bob->storedName);
        $aliceIndex = json_decode($aliceArchive['analytics_person.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['schemaVersion' => 1, 'attribution' => 'authenticated_event_actor', 'parts' => 2], $aliceIndex);
        $first = json_decode($aliceArchive['analytics_person_000001.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $second = json_decode($aliceArchive['analytics_person_000002.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(500, $first);
        self::assertCount(2, $second);
        self::assertSame('alice_action', $first[0]['name']);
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

        $bobIndex = json_decode($bobArchive['analytics_person.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(1, $bobIndex['parts']);
        $bobPart = json_decode($bobArchive['analytics_person_000001.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $bobPart);
        self::assertSame('bob_action', $bobPart[0]['name']);
        self::assertSame($aliceId, $bobPart[0]['subjectUserId']);
        self::assertStringNotContainsString('alice_action', $bobArchive['analytics_person_000001.json']->getContent());
        foreach ([$aliceArchive, $bobArchive] as $archive) {
            foreach (new RecursiveIteratorIterator($archive) as $file) {
                $contents = $file->getContent();
                foreach ([...$guestSource, ...$bobSource] as $marker) {
                    self::assertStringNotContainsStringIgnoringCase($marker, $contents, $file->getFilename());
                }
                foreach ([
                    'entryKey', 'entry_key', 'referrerDomain', 'referrer_domain',
                    'utmSource', 'utmMedium', 'utmCampaign', 'utmTerm', 'utmContent',
                    'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
                ] as $field) {
                    self::assertStringNotContainsString('"' . $field . '"', $contents, $file->getFilename());
                }
            }
        }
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

<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Hilos\Cluster\ClusterContext;
use Hilos\Constants\EnvConstants;
use Hilos\Constants\TimeConstants;
use Hilos\Auth\WebAuthn\PasskeyAlgorithm;
use Hilos\DataExport\DataExportHttp;
use Hilos\DataExport\DataExportNotificationType;
use Hilos\Constants\HilosSignalConstants;
use Hilos\Constants\SignalConstants;
use Hilos\Constants\SignalPayloadConstants;
use Hilos\Constants\SignalTypeConstants;
use Hilos\Core\Agent\Config\AgentRegistryKey;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Page\ActionRouteConfig;
use Hilos\Core\Page\DTO\PageResponseSignalData;
use Hilos\Core\Page\HilosPageFactory;
use Hilos\Core\Page\PageRouteParams;
use Hilos\Core\Page\PageSignalRouter;
use Hilos\Core\Router\AgentSignalData;
use Hilos\Core\Router\Destination\AgentDestination;
use Hilos\Core\Router\DTO\SignalDTO;
use Hilos\Core\Router\SignalRouter;
use Hilos\Core\Router\SignalSource;
use Hilos\Core\Router\WebSocketSignalData;
use Hilos\DataExport\DataExportGroup;
use Hilos\DataExport\DTO\DataExportOrderActionDTO;
use Hilos\DataExport\DTO\DataExportStateSignalData;
use Hilos\Notification\DTO\NotificationEmitSignalData;
use Hilos\Notification\HilosNotifier;
use Hilos\Socket\Http\DTO\HttpReplyDTO;
use Hilos\Socket\Http\DTO\HttpRequestDTO;
use Closure;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Source\SourceChangeBus;
use Hilos\Core\Source\Subscriber\ViewCacheSubscriber;
use Hilos\DataExport\AbstractDataExportAgent;
use Hilos\DataExport\DataExportState;
use Hilos\DataExport\DataExportStateProjector;
use Hilos\DataExport\DataExportWriter;
use Hilos\Database\Database;
use Hilos\Database\Identity\IdentityType;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Fs\ClusterDirectoryMarker;
use Hilos\Fs\Context\FsContext;
use Hilos\Fs\DirectoryScope;
use Hilos\Fs\FsException;
use Hilos\Hilos;
use Hilos\HilosException;
use Hilos\Legal\LegalCatalogStub;
use Hilos\Pages\AbstractHilosProfileDataPage;
use Hilos\Socket\WebSocket\DTO\WebSocketActionSignalDTO;
use Hilos\Socket\WebSocket\DTO\WebSocketPageSubscribeSignalDTO;
use Hilos\Tests\Fixtures\WireContract;
use Hilos\Tests\Fixtures\WireContractCase;
use Hilos\Tests\Fixtures\WireContractServer;
use Hilos\Tests\Unit\Fixtures\IdentityTestBrowser;
use Hilos\Tests\Unit\WebSocketClientTestProbe;
use Hilos\Utils\Helpers\TimeHelper;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;

/** Real queue and archive lifecycle, including a deletion whose sync is still waiting. */
final class DataExportIntegrationTest extends HilosSessionIntegrationTestCase
{
    private const int PHOTO_FILE_ID = 9001;

    /** 2026-01-01T00:00:00Z in epoch milliseconds, when the sessions of the fixtures begin. */
    private const int SESSION_CREATED_AT = 1767225600000;
    /** 2026-01-01T00:00:00Z in epoch milliseconds, when the fixtures order their copies. */
    private const int ORDERED_AT = 1767225600000;
    /** 2026-10-22T23:00:00Z in epoch milliseconds, half an hour before the moments the zone cases carry. */
    private const int OCTOBER_ORDERED_AT = 1792710000000;
    private const int MINUTE = TimeConstants::SECONDS_PER_MINUTE * TimeConstants::MS_PER_SECOND;
    private const int DAY = TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND;

    private const int WIRE_USER_ID = 7;
    private const string WIRE_ACCEPT_KEY = 'export-tab';
    private const int WIRE_FINISHED_AT = self::ORDERED_AT + self::MINUTE + 123;
    private const int WIRE_EXPIRES_AT = self::WIRE_FINISHED_AT + self::DAY;
    private const int WIRE_SIZE_BYTES = 456;

    private const array EXTRA_TABLES = [
        'hilos_passkey_credential', 'hilos_push_subscription', 'hilos_notification', 'hilos_notification_preference',
        'hilos_file', 'hilos_user_photo',
    ];
    /** Cluster env values the cluster case sets, and tearDown removes. */
    private const array CLUSTER_ENV = ['CLUSTER_ENABLED', 'CLUSTER_NODE_ID', 'CLUSTER_NODE_NAME', 'CLUSTER_NODE_ROLE'];
    private string $directory;
    private ?FsContext $previousFs;
    private ?SignalRouter $previousRouter;
    private ?HilosNotifier $previousNotify;
    private ?ClusterContext $previousCluster;

    /**
     * @throws HilosException When the fixture cannot be mounted
     */
    protected function setUp(): void
    {
        parent::setUp();
        Database::sqlRun(
            "INSERT INTO hilos_user (id, name) VALUES (7, 'Person'), (8, 'Stranger'), "
            . "(9, 'Old account'), (10, 'Other'), (11, 'Queued')",
        );
        $this->previousRouter = Hilos::$sr;
        $this->previousNotify = Hilos::$notify;
        $this->previousCluster = Hilos::$cluster;
        Hilos::$sr = new SignalRouter();
        Hilos::$notify = new HilosNotifier();
        foreach (array_reverse(self::EXTRA_TABLES) as $table) {
            Database::sqlRun('DROP TABLE IF EXISTS `' . $table . '`');
        }
        foreach (self::EXTRA_TABLES as $table) {
            Database::sqlRun(file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_' . $table . '.sql'));
        }
        Schema::reset();
        Schema::initialize();
        $this->directory = sys_get_temp_dir() . '/hilos-data-export-build-' . bin2hex(random_bytes(8));
        $this->previousFs = Hilos::$fs;
        Hilos::$fs = new DataExportTestFs($this->directory);
        Hilos::$fs->configure();
        DataExportTestHilos::initBrowser();
        SourceChangeBus::reset();
        SourceChangeBus::subscribe(new ViewCacheSubscriber());
    }

    /**
     * @throws HilosException When fixture tables cannot be dropped
     */
    protected function tearDown(): void
    {
        SourceChangeBus::reset();
        foreach (self::CLUSTER_ENV as $key) {
            putenv($key);
        }
        Hilos::$cluster = $this->previousCluster;
        Hilos::$sr = $this->previousRouter;
        Hilos::$notify = $this->previousNotify;
        Hilos::$fs = $this->previousFs;
        Hilos::initBrowser();
        Hilos::resetBrowser();
        foreach (glob($this->directory . '/*') as $path) {
            unlink($path);
        }
        if (is_file(ClusterDirectoryMarker::pathIn($this->directory))) {
            unlink(ClusterDirectoryMarker::pathIn($this->directory));
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
        foreach (array_reverse(self::EXTRA_TABLES) as $table) {
            Database::sqlRun('DROP TABLE IF EXISTS `' . $table . '`');
        }
        Schema::reset();
        parent::tearDown();
    }

    /** @return iterable<string, array{?int, ?string}> Unused and used credentials keep distinct export values */
    public static function exportedPasskeyUseMoments(): iterable
    {
        yield 'unused' => [null, null];
        yield 'used with milliseconds' => [1735776000123, '2025-01-02T00:00:00.123+00:00'];
    }

    /**
     * @param ?int $lastUsedAt Stored last-use milliseconds, absent for a new key
     * @param ?string $expectedLastUsedAt Exported last-use text with its millisecond precision
     */
    #[DataProvider('exportedPasskeyUseMoments')]
    public function testSignInAndPasskeyExportsPreserveMillisecondsAndNull(?int $lastUsedAt, ?string $expectedLastUsedAt): void
    {
        self::seedIdentity(7, IdentityType::PASSKEY, 'export-passkey');
        Database::sqlRun('UPDATE `hilos_identity` SET `created_at` = 1735689600123 WHERE `user_id` = 7');
        $identityId = (int)Database::sql('SELECT `id` FROM `hilos_identity` WHERE `user_id` = 7')->field('id');
        Database::sqlRun(
            'INSERT INTO `hilos_passkey_credential` '
            . '(`identity_id`, `user_id`, `credential_id`, `public_key`, `algorithm`, `user_handle`, `label`, `created_at`, `last_used_at`) '
            . "VALUES (?, 7, 'export-passkey', 'PUBLIC_KEY', ?, 'user-handle', 'My key', 1735689600123, ?)",
            [$identityId, PasskeyAlgorithm::Es256->value, $lastUsedAt],
        );
        $request = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();

        self::assertSame(DataExportState::READY, $request->state);
        $archive = new PharData($this->directory . '/' . $request->storedName);
        self::assertSame(['id' => 7, 'since' => '2025-01-01T00:00:00.123+00:00'], self::section($archive, 'account'));
        self::assertSame('2025-01-01T00:00:00.123+00:00', self::section($archive, 'sign_in_methods')[0]['createdAt']);
        self::assertSame([[
            'label' => 'My key',
            'createdAt' => '2025-01-01T00:00:00.123+00:00',
            'lastUsedAt' => $expectedLastUsedAt,
        ]], self::section($archive, 'passkeys'));
    }

    /** @return iterable<string, array{?int}> Optional exported notification and device moments */
    public static function notificationMoments(): iterable
    {
        yield 'absent' => [null];
        yield 'millisecond remainder' => [1767225600123];
    }

    /**
     * JSON sections include this person's complete set and omit both secrets and foreign rows.
     *
     * @param ?int $optionalMoment Optional notification and device epoch milliseconds
     *
     * @throws HilosException When a fixture or archive write fails
     */
    #[DataProvider('notificationMoments')]
    public function testBuildsOnlyPortableFieldsAndProcessesOneRequestPerTick(?int $optionalMoment): void
    {
        self::seedIdentity(7, 'password', 'person@example.test');
        self::seedIdentity(7, 'magic_link', 'person@example.test');
        self::seedIdentity(8, 'magic_link', 'foreign@example.test');
        Database::sqlRun("UPDATE hilos_identity SET secret = 'PASSWORD_SECRET', created_at = 1735689600000 WHERE user_id = 7");
        self::seedSession('PERSON_SESSION_TOKEN', 7, self::SESSION_CREATED_AT, null);
        self::seedSession('FOREIGN_SESSION_TOKEN', 8, self::SESSION_CREATED_AT, null);
        self::seedSession('IMPERSONATED_SESSION_TOKEN', 7, self::SESSION_CREATED_AT, null, 8);
        Database::sqlRun("UPDATE hilos_session SET ip_address = '192.0.2.7' WHERE token = 'PERSON_SESSION_TOKEN'");
        Database::sqlRun("UPDATE hilos_session SET ip_address = '192.0.2.8' WHERE token <> 'PERSON_SESSION_TOKEN'");
        Database::sqlRun("INSERT INTO hilos_access_log (user_id, event, ip_address, occurred_at) VALUES "
            . "(7, 'new_address', '2001:db8::7', 1767312000456), (7, 'sign_in', '192.0.2.7', 1767225600123), "
            . "(8, 'sign_in', '192.0.2.8', 1767225600123)");
        Database::sqlRun('INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, last_used_at, created_at) '
            . "VALUES (7, 'My app', 'TOTP_SECRET', 1767312000000, NULL, 1767225600000)");
        Database::sqlRun('INSERT INTO hilos_second_factor_backup_code (user_id, code, created_at) '
            . "VALUES (7, 'BACKUP_CODE', 1767225600000)");
        Database::sqlRun("INSERT INTO hilos_push_subscription (user_id, endpoint, p256dh, auth, endpoint_hash, "
            . "device_name, user_agent, `created_at`, `revision`) VALUES "
            . "(7, 'https://SECRET_ENDPOINT', 'P256DH_SECRET', 'AUTH_SECRET', REPEAT('a', 64), 'My device', 'RAW_USER_AGENT', 1767225600123, 1)");
        Database::sqlRun("INSERT INTO hilos_notification (user_id, type, severity, title, body, `created_at`) VALUES "
            . "(7, 'notice', 'info', 'My notification', 'My body', 1767225600123), "
            . "(8, 'notice', 'info', 'Foreign notification', 'Foreign body', 1767225600123)");
        Database::sqlRun("INSERT INTO hilos_notification_preference (user_id, channel, enabled, `created_at`, `updated_at`) "
            . "VALUES (7, 'email', 0, 1767225600123, 1767225600123), (8, 'sms', 0, 1767225600123, 1767225600123)");
        Database::sqlRun("INSERT INTO hilos_user_merge (user_id, survivor_user_id, merged_at) VALUES "
            . "(7, 8, 1767484800123), (9, 7, NULL), (10, 8, 1767484800123)");
        Database::sqlRun("INSERT INTO hilos_user_rename (user_id, renamed_by_user_id, old_name, new_name, renamed_at) VALUES "
            . "(7, 8, 'Old me', 'New me', 1767398400123), (8, 7, 'Foreign old', 'Foreign new', 1767398400123)");
        Database::sqlRun("INSERT INTO hilos_legal_acceptance (user_id, document, revision_id, accepted_at) VALUES "
            . "(7, 'terms', '2026-01-05', 1767571200000), "
            . "(7, 'terms', '2026-09-17', 1789898400000), "
            . "(7, 'privacy', '2026-09-17', 1789898401000), "
            . "(8, 'terms', '2026-09-17', 1789948800000)");
        Database::sql('UPDATE hilos_notification SET read_at = ? WHERE user_id = 7', [$optionalMoment]);
        Database::sql('UPDATE hilos_push_subscription SET last_seen_at = ?, gone_at = ? WHERE user_id = 7',
            [$optionalMoment, $optionalMoment]);
        $first = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        Hilos::$db->dataExports->actions->order(8, self::ORDERED_AT + self::DAY);
        $agent = new DataExportTestAgent();
        $declarations = [];
        $agent->bindLongOperation(static function (string $what, float $seconds) use (&$declarations): void {
            $declarations[] = [$what, $seconds];
        });
        $agent->onStart();
        $agent->onTick();

        self::assertSame([['build data export', 3600.0]], $declarations);
        self::assertSame(DataExportState::READY, $first->state);
        self::assertSame(DataExportState::PREPARING, Hilos::$db->dataExports->ofUser(8)?->state);
        self::assertSame(7 * TimeConstants::SECONDS_PER_DAY * TimeConstants::MS_PER_SECOND, $first->expiresAt - $first->finishedAt);
        $archive = new PharData($this->directory . '/' . $first->storedName);
        self::assertFalse(isset($archive['analytics_person.json']));
        self::assertSame(['id' => 7, 'since' => '2025-01-01T00:00:00.000+00:00'], self::section($archive, 'account'));
        self::assertSame([['from' => 'Old me', 'to' => 'New me', 'at' => '2026-01-03T00:00:00.123+00:00']], self::section($archive, 'renames'));
        self::assertSame(
            [['account' => 7, 'into' => 8, 'at' => '2026-01-04T00:00:00.123+00:00'], ['account' => 9, 'into' => 7, 'at' => null]],
            self::section($archive, 'merges'),
        );
        self::assertCount(2, self::section($archive, 'sign_in_methods'));
        self::assertNull(self::section($archive, 'sign_in_methods')[0]['identifier']);
        self::assertCount(1, self::section($archive, 'sessions'));
        self::assertSame('192.0.2.7', self::section($archive, 'sessions')[0]['address']);
        self::assertSame(
            [
                ['at' => '2026-01-01T00:00:00.123+00:00', 'address' => '192.0.2.7', 'event' => 'sign_in'],
                ['at' => '2026-01-02T00:00:00.456+00:00', 'address' => '2001:db8::7', 'event' => 'new_address'],
            ],
            self::section($archive, 'access_log'),
        );
        self::assertSame([
            'connected' => true,
            'since' => '2026-01-02T00:00:00.000+00:00',
            'lastUsedAt' => null,
            'backupCodesLeft' => 1,
        ], self::section($archive, 'second_factor'));
        self::assertCount(1, self::section($archive, 'notifications'));
        self::assertSame('My notification', self::section($archive, 'notifications')[0]['title']);
        self::assertSame('2026-01-01T00:00:00.123+00:00', self::section($archive, 'notifications')[0]['createdAt']);
        self::assertSame($optionalMoment === null ? null : '2026-01-01T00:00:00.123+00:00',
            self::section($archive, 'notifications')[0]['readAt']);
        self::assertSame([['channel' => 'email', 'enabled' => false]], self::section($archive, 'notification_preferences'));
        self::assertSame('My device', self::section($archive, 'push_subscriptions')[0]['device']);
        self::assertSame('2026-01-01T00:00:00.123+00:00', self::section($archive, 'push_subscriptions')[0]['createdAt']);
        self::assertSame($optionalMoment === null ? null : '2026-01-01T00:00:00.123+00:00',
            self::section($archive, 'push_subscriptions')[0]['lastSeenAt']);
        self::assertSame($optionalMoment === null ? null : '2026-01-01T00:00:00.123+00:00',
            self::section($archive, 'push_subscriptions')[0]['goneAt']);
        $acceptances = self::section($archive, 'legal_acceptances');
        self::assertCount(3, $acceptances);
        self::assertSame([
            'document' => 'terms',
            'revisionId' => '2026-01-05',
            'acceptedAt' => '2026-01-05T00:00:00.000+00:00',
            'inCode' => false,
            'publishedOn' => null,
            'effectiveOn' => null,
            'significance' => null,
            'clauses' => null,
        ], $acceptances[0]);
        self::assertSame([
            'document' => 'terms',
            'revisionId' => '2026-09-17',
            'acceptedAt' => '2026-09-20T10:00:00.000+00:00',
            'inCode' => true,
            'publishedOn' => '2026-09-17',
            'effectiveOn' => '2026-09-17',
            'significance' => 'substantial',
        ], array_diff_key($acceptances[1], ['clauses' => true]));
        self::assertCount(6, $acceptances[1]['clauses']);
        self::assertSame([
            'clauseKey' => 'standard.retention',
            'standardStatement' => 'Content is kept for 12 months.',
            'source' => 'deviation',
            'statement' => 'Content is kept for 30 days',
            'direction' => 'looser',
        ], array_diff_key($acceptances[1]['clauses'][1], ['text' => true]));
        self::assertSame(
            trim(file_get_contents(dirname(__DIR__, 2) . '/backend/Legal/Stub/terms/standard.retention.2026-09-17.txt')),
            $acceptances[1]['clauses'][1]['text'],
        );
        self::assertSame([
            'document' => 'privacy',
            'revisionId' => '2026-09-17',
            'acceptedAt' => '2026-09-20T10:00:01.000+00:00',
            'inCode' => false,
            'publishedOn' => null,
            'effectiveOn' => null,
            'significance' => null,
            'clauses' => null,
        ], $acceptances[2]);
        self::assertNull(self::section($archive, 'account_deletion'));
        self::assertTrue(isset($archive['README.txt']));
        self::assertStringContainsString('legal_acceptances:', $archive['README.txt']->getContent());
        foreach ($archive as $entry) {
            $text = $entry->getContent();
            foreach (['SECRET', 'BACKUP_CODE', 'SESSION_TOKEN', 'RAW_USER_AGENT', 'Foreign', 'foreign@'] as $forbidden) {
                self::assertStringNotContainsString($forbidden, $text);
            }
            foreach (['secret', 'code', 'code_hash', 'endpoint', 'auth', 'user_agent', 'token', 'p256dh', 'renamedByUserId'] as $key) {
                self::assertStringNotContainsString('"' . $key . '"', $text);
            }
        }
        self::assertSame('ready', $agent->published[0]['state']);
        $announcements = $this->announcements();
        self::assertCount(1, $announcements);
        self::assertSame(DataExportNotificationType::READY, $announcements[0]->type);
        self::assertSame(7, $announcements[0]->userId);
        self::assertSame('info', $announcements[0]->severity);
        self::assertSame('Your copy of your data is ready', $announcements[0]->title);
        self::assertSame('It is kept for 7 days. Open Profile › Your data to download it.', $announcements[0]->body);
        self::assertSame(['url' => '/profile/data'], $announcements[0]->data);
        self::assertNull($announcements[0]->channels);
    }

    /**
     * An unconfirmed factor is an absent moment in the export, and epoch zero is a recorded moment.
     */
    public function testSecondFactorExportSeparatesAbsenceFromEpochZero(): void
    {
        Database::sqlRun(
            'INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, last_used_at, created_at) '
            . "VALUES (7, 'Unconfirmed', 'TOTP_SECRET', NULL, NULL, 1767225600123)",
        );
        $absent = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();

        self::assertSame(DataExportState::READY, $absent->state);
        $absentArchive = new PharData($this->directory . '/' . $absent->storedName);
        self::assertSame([
            'connected' => false,
            'since' => null,
            'lastUsedAt' => null,
            'backupCodesLeft' => 0,
        ], self::section($absentArchive, 'second_factor'));

        Database::sqlRun(
            'INSERT INTO hilos_second_factor (user_id, label, secret, confirmed_at, last_used_at, created_at) '
            . 'VALUES (8, \'Epoch\', \'TOTP_SECRET\', 0, 0, 1767225600123)',
        );
        $epoch = Hilos::$db->dataExports->actions->order(8, self::ORDERED_AT + self::DAY);
        $agent->onTick();

        self::assertSame(DataExportState::READY, $epoch->state);
        $epochArchive = new PharData($this->directory . '/' . $epoch->storedName);
        self::assertSame([
            'connected' => true,
            'since' => '1970-01-01T00:00:00.000+00:00',
            'lastUsedAt' => '1970-01-01T00:00:00.000+00:00',
            'backupCodesLeft' => 0,
        ], self::section($epochArchive, 'second_factor'));
    }

    /** @return iterable<string, array{string, string, string}> Mode, the zone it gives person 7, and 23:30 UTC in that zone */
    public static function exportZones(): iterable
    {
        yield 'recipient' => ['recipient', 'Europe/Warsaw', '2026-10-23T01:30:00.123+02:00'];
        yield 'project' => ['project', 'Pacific/Auckland', '2026-10-23T12:30:00.123+13:00'];
        yield 'utc' => ['utc', 'UTC', '2026-10-22T23:30:00.123+00:00'];
    }

    /**
     * The zone is chosen once when the build starts: the sections and the README are written in it,
     * and the queue keeps its name beside the ready file.
     *
     * @param string $mode Exact server text policy
     * @param string $zone Zone the policy gives this person
     * @param string $renamedAt The rename moment as the archive must carry it
     * @throws HilosException When a fixture or archive write fails
     */
    #[DataProvider('exportZones')]
    public function testArchiveIsWrittenInTheZoneChosenWhenItsBuildStarts(string $mode, string $zone, string $renamedAt): void
    {
        Database::sqlRun("UPDATE hilos_user SET time_zone = 'Europe/Warsaw', last_browser_time_zone = 'Asia/Tokyo' WHERE id = 7");
        Database::sqlRun("INSERT INTO hilos_user_rename (user_id, renamed_by_user_id, old_name, new_name, renamed_at) VALUES "
            . "(7, 8, 'Old me', 'New me', 1792711800123)");
        $this->withZoneEnvironment($mode, 'Pacific/Auckland', function () use ($zone, $renamedAt): void {
            $export = Hilos::$db->dataExports->actions->order(7, self::OCTOBER_ORDERED_AT);
            $agent = new DataExportTestAgent();
            $agent->onStart();
            $agent->onTick();

            self::assertSame(DataExportState::READY, $export->state);
            self::assertSame($zone, $export->timeZone);
            Database::sql('SELECT `state`, `time_zone` FROM hilos_data_export WHERE user_id = 7');
            self::assertSame(['state' => DataExportState::READY, 'time_zone' => $zone], Database::row());
            $archive = new PharData($this->directory . '/' . $export->storedName);
            self::assertSame([['from' => 'Old me', 'to' => 'New me', 'at' => $renamedAt]], self::section($archive, 'renames'));
            $readme = $archive['README.txt']->getContent();
            self::assertStringContainsString(
                "Dates are ISO 8601 in the time zone {$zone}, each with its UTC offset written explicitly.\n",
                $readme,
            );
            self::assertSame(1, preg_match('/^Your data copy, prepared at (\S+)\.\n/', $readme, $prepared));
            $preparedAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', $prepared[1]);
            self::assertNotFalse($preparedAt);
            self::assertSame($preparedAt->setTimezone(new DateTimeZone($zone))->format('Y-m-d\TH:i:s.vP'), $prepared[1]);
        });
    }

    /** A live deletion exports its exact milliseconds and preserves the absent cancellation. */
    public function testAccountDeletionExportsMillisecondsAndNullCancellation(): void
    {
        Database::sqlRun(
            'INSERT INTO hilos_account_deletion (user_id, requested_at, effective_at) VALUES (?, ?, ?)',
            [7, 1792711800123, 1792798200456],
        );
        $this->withZoneEnvironment('utc', 'UTC', function (): void {
            $order = Hilos::$db->dataExports->actions->order(7, self::OCTOBER_ORDERED_AT);
            $agent = new DataExportTestAgent();
            $agent->onStart();
            $agent->onTick();
            $archive = new PharData($this->directory . '/' . $order->storedName);

            self::assertSame([
                'requestedAt' => '2026-10-22T23:30:00.123+00:00',
                'effectiveAt' => '2026-10-23T23:30:00.456+00:00',
                'canceledAt' => null,
            ], self::section($archive, 'account_deletion'));
        });
    }

    /** An acceptance exports its exact milliseconds, turned into the zone of the file once. */
    public function testLegalAcceptanceExportsItsMillisecondsOnce(): void
    {
        Database::sqlRun(
            'INSERT INTO hilos_legal_acceptance (user_id, document, revision_id, accepted_at) VALUES (?, ?, ?, ?)',
            [7, 'terms', '2026-09-17', 1792711800123],
        );
        $this->withZoneEnvironment('project', 'Pacific/Auckland', function (): void {
            $order = Hilos::$db->dataExports->actions->order(7, self::OCTOBER_ORDERED_AT);
            $agent = new DataExportTestAgent();
            $agent->onStart();
            $agent->onTick();
            $archive = new PharData($this->directory . '/' . $order->storedName);

            self::assertSame(
                ['2026-10-23T12:30:00.123+13:00'],
                array_column(self::section($archive, 'legal_acceptances'), 'acceptedAt'),
            );
        });
    }

    /**
     * The README names the moment the copy was prepared with its milliseconds, turned into the zone of
     * the file once: read back, it falls inside the tick that built the archive.
     */
    public function testReadmeWritesThePreparedMomentWithItsMillisecondsOnce(): void
    {
        $this->withZoneEnvironment('project', 'Pacific/Auckland', function (): void {
            $order = Hilos::$db->dataExports->actions->order(7, self::OCTOBER_ORDERED_AT);
            $agent = new DataExportTestAgent();
            $agent->onStart();
            $before = TimeHelper::nowMs();
            $agent->onTick();
            $after = TimeHelper::nowMs();
            $readme = new PharData($this->directory . '/' . $order->storedName)['README.txt']->getContent();

            self::assertSame(1, preg_match('/^Your data copy, prepared at (\S+)\.\n/', $readme, $prepared));
            $preparedAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.vP', $prepared[1]);
            self::assertNotFalse($preparedAt);
            self::assertSame($preparedAt->setTimezone(new DateTimeZone('Pacific/Auckland'))->format('Y-m-d\TH:i:s.vP'), $prepared[1]);
            $preparedMs = $preparedAt->getTimestamp() * TimeConstants::MS_PER_SECOND + (int)$preparedAt->format('v');
            self::assertGreaterThanOrEqual($before, $preparedMs);
            self::assertLessThanOrEqual($after, $preparedMs);
        });
    }

    /**
     * A preparing copy has neither an end nor an expiry yet, and the state says null; a ready one
     * carries both moments as the stored numbers, without a second conversion.
     *
     * @throws HilosException When the fixture or the queue write fails
     */
    public function testStateIsNullWhilePreparingAndMillisecondsOnceReady(): void
    {
        $order = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        self::assertSame([
            'state' => DataExportState::PREPARING,
            'requestedAt' => self::ORDERED_AT,
            'finishedAt' => null,
            'expiresAt' => null,
            'sizeBytes' => null,
        ], DataExportStateProjector::stateFor(7)->dataExport);

        $finishedAt = self::ORDERED_AT + self::MINUTE + 123;
        self::assertTrue($order->actions->finishReady('ready.zip', 4, $finishedAt, $finishedAt + self::DAY, 'UTC'));
        self::assertSame([
            'state' => DataExportState::READY,
            'requestedAt' => self::ORDERED_AT,
            'finishedAt' => $finishedAt,
            'expiresAt' => $finishedAt + self::DAY,
            'sizeBytes' => 4,
        ], DataExportStateProjector::stateFor(7)->dataExport);
    }

    /** The browser's order is handled by the registered agent and replies to the issuing tab. */
    public function testAnswersDataExportOrderWireContract(): void
    {
        $userId = ProfileIntegrationTestCase::USER_ID;
        $acceptKey = ProfileIntegrationTestCase::ACCEPT_KEY;
        self::seedSession(ProfileIntegrationTestCase::SESSION_TOKEN, $userId, self::SESSION_CREATED_AT, null);

        $previousRt = Hilos::$rt;
        $rt = new ProfileIntegrationRtContext();
        $rt->configure();
        $rt->bindStateCollectionNames();
        Hilos::$rt = $rt;
        try {
            $agent = new DataExportWireAgent();
            $agent->onStart();
            DataExportWireHilos::initBrowser(new IdentityTestBrowser($userId, false));
            Hilos::$sr = new DataExportWireRouter();
            $router = new PageSignalRouter(new HilosPageFactory($agent, DataExportWireHilos::class), new ActionRouteConfig());
            $request = null;
            WireContract::read('action/hilos_data_export_order.json')->prove([
                'request' => function (WireContractCase $case) use ($agent, $acceptKey, &$request): void {
                    $client = WebSocketClientTestProbe::createSocketless();
                    $client->acceptKey = $acceptKey;
                    $client->acceptedActions = array_keys($agent::AGENT_ACTIONS);
                    $client->acceptJson($case->json());

                    $signal = Hilos::$sr->getNextQueuedSignal();
                    self::assertNotNull($signal);
                    self::assertSame(SignalTypeConstants::ACTION, $signal->signalType->getType());
                    self::assertInstanceOf(WebSocketActionSignalDTO::class, $signal->data);
                    $request = $signal->data;
                    self::assertSame($acceptKey, $request->acceptKey);
                    self::assertSame($case->frame[SignalPayloadConstants::FIELD_ACTION], $request->action);
                    self::assertSame('1', $request->requestId);

                    $destinations = Hilos::$sr->getDestinations($signal);
                    self::assertCount(1, $destinations);
                    self::assertInstanceOf(AgentDestination::class, $destinations[0]);
                    self::assertSame($agent->getType(), $destinations[0]->agentType);
                    $dto = Hilos::$sr->createAgentActionPayloadDTO($request->action, $request->data, $destinations[0]->agentType);
                    self::assertInstanceOf(DataExportOrderActionDTO::class, $dto);
                    self::assertSame($case->frame[SignalPayloadConstants::FIELD_DATA], $dto->toArray());
                },
                'success' => function (WireContractCase $case) use ($router, $userId, &$request): void {
                    self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
                    $router->dispatchAction($request, SignalSource::WEBSOCKET);
                    self::assertSame(DataExportState::PREPARING, Hilos::$db->dataExports->ofUser($userId)?->state);
                    $this->assertWireOrderReply($case, $request->acceptKey);
                },
                'refused' => function (WireContractCase $case) use ($router, &$request): void {
                    self::assertInstanceOf(WebSocketActionSignalDTO::class, $request);
                    Hilos::$rt = null;
                    DataExportWireHilos::initBrowser(new IdentityTestBrowser(null, false));
                    $router->dispatchAction($request, SignalSource::WEBSOCKET);
                    $this->assertWireOrderReply($case, $request->acceptKey);
                },
            ]);
        } finally {
            Hilos::$rt = $previousRt;
        }
    }

    /** The signed-in page subscription sends the existing copy together with the common profile snapshot and head. */
    public function testAnswersProfileDataPageWireContract(): void
    {
        DataExportWireHilos::initBrowser(new IdentityTestBrowser(self::WIRE_USER_ID, false));
        Hilos::$sr = new DataExportWireRouter();
        $order = Hilos::$db->dataExports->actions->order(self::WIRE_USER_ID, self::ORDERED_AT);
        self::assertTrue($order->actions->finishReady('copy.zip', self::WIRE_SIZE_BYTES, self::WIRE_FINISHED_AT, self::WIRE_EXPIRES_AT, 'UTC'));

        WireContract::read('page/hilos_profile_data.json')->prove([
            'ready' => function (WireContractCase $case): void {
                $page = new DataExportWireProfilePage(new DataExportWireAgent());
                Hilos::$sr->subscribeToPage($page::PAGE, new WebSocketPageSubscribeSignalDTO(self::WIRE_ACCEPT_KEY, $page::PAGE));
                ExecutionContext::run(
                    new ExecutionFrame(acceptKey: self::WIRE_ACCEPT_KEY),
                    fn () => $page->onSubscribe(self::WIRE_ACCEPT_KEY, new PageRouteParams([])),
                );

                $signal = $this->takeWireSignal(SignalTypeConstants::PAGE_RESPONSE);
                self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
                self::assertSame(self::WIRE_ACCEPT_KEY, $signal->data->targetAcceptKey);
                self::assertInstanceOf(PageResponseSignalData::class, $signal->data->data);
                $case->assertSent(WireContractServer::frame($signal));
            },
        ]);
    }

    /** The same group carries the three persisted states and the absence published when a copy expires. */
    public function testPublishesDataExportStateWireContract(): void
    {
        $agent = new DataExportWireAgent();
        WireContract::read('frame/hilos_data_export_state.json')->prove([
            'preparing' => function (WireContractCase $case) use ($agent): void {
                Hilos::$db->dataExports->actions->order(self::WIRE_USER_ID, self::ORDERED_AT);
                $agent->publishState(self::WIRE_USER_ID);
                $this->assertWireExportState($case);
            },
            'ready' => function (WireContractCase $case) use ($agent): void {
                $order = Hilos::$db->dataExports->ofUser(self::WIRE_USER_ID);
                self::assertNotNull($order);
                self::assertTrue(
                    $order->actions->finishReady('copy.zip', self::WIRE_SIZE_BYTES, self::WIRE_FINISHED_AT, self::WIRE_EXPIRES_AT, 'UTC'),
                );
                $agent->publishState(self::WIRE_USER_ID);
                $this->assertWireExportState($case);
            },
            'failed' => function (WireContractCase $case) use ($agent): void {
                $order = Hilos::$db->dataExports->actions->order(self::WIRE_USER_ID, self::ORDERED_AT);
                self::assertTrue($order->actions->finishFailed(self::WIRE_FINISHED_AT, self::WIRE_EXPIRES_AT));
                $agent->publishState(self::WIRE_USER_ID);
                $this->assertWireExportState($case);
            },
            'absent' => function (WireContractCase $case) use ($agent): void {
                $agent->onStart();
                self::assertNull(Hilos::$db->dataExports->ofUser(self::WIRE_USER_ID));
                $this->assertWireExportState($case);
            },
        ]);
    }

    /**
     * The download is named by the zone saved with the ready file, never by the person's or the
     * policy's zone of the moment, and a ready file older than the saved zone is named in UTC.
     *
     * @throws HilosException When seeding or HTTP delivery fails
     */
    public function testDownloadNameKeepsTheZoneSavedWithTheReadyFile(): void
    {
        $expiresAt = TimeHelper::nowMs() + self::DAY;
        Database::sqlRun("UPDATE hilos_user SET time_zone = 'America/Los_Angeles' WHERE id = 7");
        Database::sqlRun("UPDATE hilos_user SET time_zone = 'Europe/Warsaw' WHERE id = 8");
        Database::sqlRun(
            'INSERT INTO hilos_data_export (user_id, state, requested_at, finished_at, expires_at, stored_name, size_bytes, time_zone) '
            . "VALUES (8, 'ready', ?, ?, ?, 'older.zip', 4, NULL)",
            [self::OCTOBER_ORDERED_AT, self::OCTOBER_ORDERED_AT + 30 * self::MINUTE, $expiresAt],
        );
        self::seedSession('owner', 7, self::SESSION_CREATED_AT, null);
        self::seedSession('older', 8, self::SESSION_CREATED_AT, null);
        Hilos::$db->dataExports->actions->order(7, self::OCTOBER_ORDERED_AT)->actions->finishReady(
            'snapshot.zip', 4, self::OCTOBER_ORDERED_AT + 30 * self::MINUTE, $expiresAt, 'Europe/Warsaw',
        );
        mkdir($this->directory);
        file_put_contents($this->directory . '/snapshot.zip', 'PK..');
        file_put_contents($this->directory . '/older.zip', 'PK..');
        $names = [];
        foreach (['recipient', 'utc'] as $mode) {
            $this->withZoneEnvironment($mode, 'America/Los_Angeles', function () use (&$names): void {
                $agent = new DataExportTestAgent();
                $agent->onStart();
                foreach (['owner', 'older'] as $token) {
                    $agent->onSignalHttpRequest(
                        new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, [], $token, null), '', '',
                    );
                    self::assertSame(200, $agent->httpReply?->status, $token);
                    $names[] = $agent->httpReply->headers['Content-Disposition'];
                }
            });
        }
        self::assertSame([
            'attachment; filename="your-data-2026-10-23.zip"; filename*=UTF-8\'\'your-data-2026-10-23.zip',
            'attachment; filename="your-data-2026-10-22.zip"; filename*=UTF-8\'\'your-data-2026-10-22.zip',
            'attachment; filename="your-data-2026-10-23.zip"; filename*=UTF-8\'\'your-data-2026-10-23.zip',
            'attachment; filename="your-data-2026-10-22.zip"; filename*=UTF-8\'\'your-data-2026-10-22.zip',
        ], $names);
    }

    /** A personal data copy carries the published picture and its set moment. */
    public function testProfilePhotoSectionIncludesItsPicture(): void
    {
        $filesPath = sys_get_temp_dir() . '/hilos-photo-export-files-' . bin2hex(random_bytes(8));
        mkdir($filesPath);
        try {
            file_put_contents($filesPath . '/photo.jpg', 'JPEG');
            Hilos::$fs = new DataExportTestFs($this->directory, $filesPath);
            Hilos::$fs->configure();
            DataExportPhotoTestHilos::initBrowser();
            Database::sqlRun(
                'INSERT INTO `hilos_file` (`id`, `stored_name`, `filename`, `mime_type`, `size`, `content_hash`, '
                . '`owner_user_id`, `visibility`, `bound`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [self::PHOTO_FILE_ID, 'photo.jpg', 'photo.jpg', 'image/jpeg', 4, str_repeat('a', 64), 7, 'public', 1, TimeHelper::nowMs()],
            );
            Database::sqlRun(
                'INSERT INTO `hilos_user_photo` (`user_id`, `file_id`, `set_at`) VALUES (?, ?, ?)',
                [7, self::PHOTO_FILE_ID, 1767398400123],
            );
            $order = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
            $agent = new DataExportTestAgent();
            $agent->onStart();
            $agent->onTick();

            self::assertSame(DataExportState::READY, $order->state);
            $archive = new PharData($this->directory . '/' . $order->storedName);
            self::assertSame(
                ['file' => 'files/photo.jpg', 'setAt' => '2026-01-03T00:00:00.123+00:00'],
                self::section($archive, 'profile_photo'),
            );
            self::assertSame('JPEG', $archive['files/photo.jpg']->getContent());
        } finally {
            unlink($filesPath . '/photo.jpg');
            rmdir($filesPath);
        }
    }

    /** A person without a photo still receives a complete archive with a null photo section. */
    public function testProfilePhotoSectionIsNullWithoutAPhotoRow(): void
    {
        DataExportPhotoTestHilos::initBrowser();
        self::assertArrayNotHasKey(7, Hilos::$db->userPhotos);
        $order = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();

        self::assertSame(DataExportState::READY, $order->state);
        $archive = new PharData($this->directory . '/' . $order->storedName);
        self::assertNull(self::section($archive, 'profile_photo'));
    }

    /** A restored photo row with no original file cannot make the whole copy fail. */
    public function testProfilePhotoSectionIsNullWhenOriginalIsMissing(): void
    {
        $filesPath = sys_get_temp_dir() . '/hilos-photo-export-files-' . bin2hex(random_bytes(8));
        mkdir($filesPath);
        try {
            Hilos::$fs = new DataExportTestFs($this->directory, $filesPath);
            Hilos::$fs->configure();
            DataExportPhotoTestHilos::initBrowser();
            Database::sqlRun(
                'INSERT INTO `hilos_file` (`id`, `stored_name`, `filename`, `mime_type`, `size`, `content_hash`, '
                . '`owner_user_id`, `visibility`, `bound`, `created_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [self::PHOTO_FILE_ID, 'missing.jpg', 'missing.jpg', 'image/jpeg', 4, str_repeat('a', 64), 7, 'public', 1, TimeHelper::nowMs()],
            );
            Database::sqlRun(
                'INSERT INTO `hilos_user_photo` (`user_id`, `file_id`, `set_at`) VALUES (?, ?, ?)',
                [7, self::PHOTO_FILE_ID, 1767398400123],
            );
            $order = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
            $agent = new DataExportTestAgent();
            $agent->onStart();
            $agent->onTick();

            self::assertSame(DataExportState::READY, $order->state);
            $archive = new PharData($this->directory . '/' . $order->storedName);
            self::assertNull(self::section($archive, 'profile_photo'));
        } finally {
            rmdir($filesPath);
        }
    }

    /**
     * Only this person's current browser can download; neither a guest nor an impersonator can.
     *
     * @throws HilosException When seeding or HTTP delivery fails
     */
    public function testHttpDownloadUsesSessionIdentityAndEnforcesExpiry(): void
    {
        self::seedSession('owner', 7, self::SESSION_CREATED_AT, null);
        self::seedSession('blocked', null, self::SESSION_CREATED_AT, null);
        Hilos::$db->sessions->findByToken('blocked')->actions->holdBlockedNotice(7, true);
        self::seedSession('guest', null, self::SESSION_CREATED_AT, null);
        self::seedSession('other', 8, self::SESSION_CREATED_AT, null);
        self::seedSession('impersonated', 7, self::SESSION_CREATED_AT, null, 8);
        self::seedSession('expired', 7, self::SESSION_CREATED_AT, 1767225660000);
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();
        foreach ([
            'owner' => 200, 'blocked' => 200, 'guest' => 401, 'other' => 404, 'impersonated' => 403, 'expired' => 401,
        ] as $token => $status) {
            $agent->onSignalHttpRequest(new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, [], $token, null), '', '');
            self::assertSame($status, $agent->httpReply?->status, $token);
            self::assertStringContainsString('no-store', $agent->httpReply->headers['Cache-Control']);
            if ($status === 200) {
                self::assertStringStartsWith('PK', $agent->httpReply->body);
            }
        }
        $agent->onSignalHttpRequest(
            new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, ['token' => 'owner'], null, null), '', '',
        );
        self::assertSame(401, $agent->httpReply?->status, 'A query-string token is never an identity');
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT)->actions->finishReady(
            'expired.zip', 10, self::ORDERED_AT + self::MINUTE, self::ORDERED_AT + self::MINUTE + self::DAY, 'UTC',
        );
        file_put_contents($this->directory . '/expired.zip', 'expired bytes');
        $agent->onSignalHttpRequest(new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, [], 'owner', null), '', '');
        self::assertSame(404, $agent->httpReply?->status, 'An expired copy is not served before the hourly sweep');
    }

    /**
     * Once the person's erasure has begun, neither their own browser nor the "Access closed" card
     * downloads the copy that is still on disk; somebody else's browser is answered as before.
     *
     * @throws HilosException When seeding or HTTP delivery fails
     */
    public function testHttpDownloadIsForbiddenOnceTheErasureHasBegun(): void
    {
        self::seedSession('owner', 7, self::SESSION_CREATED_AT, null);
        self::seedSession('blocked', null, self::SESSION_CREATED_AT, null);
        Hilos::$db->sessions->findByToken('blocked')->actions->holdBlockedNotice(7, true);
        self::seedSession('other', 8, self::SESSION_CREATED_AT, null);
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();
        self::assertSame(DataExportState::READY, Hilos::$db->dataExports->ofUser(7)?->state);
        self::beginErasure(7);
        foreach (['owner' => 403, 'blocked' => 403, 'other' => 404] as $token => $status) {
            $agent->onSignalHttpRequest(new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, [], $token, null), '', '');
            self::assertSame($status, $agent->httpReply?->status, $token);
            self::assertStringContainsString('no-store', $agent->httpReply->headers['Cache-Control']);
        }
    }

    /**
     * Without nginx the daemon's own body reaches only a browser this node holds; the journal names
     * the node and the env value the operator has to set.
     *
     * @throws HilosException When seeding or HTTP delivery fails
     */
    public function testHttpDownloadToABrowserOnAnotherNodeNeedsNginx(): void
    {
        self::seedSession('owner', 7, self::SESSION_CREATED_AT, null);
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();
        putenv('CLUSTER_ENABLED=true');
        putenv('CLUSTER_NODE_ID=node-a');
        putenv('CLUSTER_NODE_NAME=Local node');
        putenv('CLUSTER_NODE_ROLE=master');
        Hilos::$cluster = new ClusterContext();

        $agent->onSignalHttpRequest(new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, [], 'owner', 'node-b'), '', '');
        self::assertSame(500, $agent->httpReply?->status);
        self::assertSame([
            "Data export is not sent by the daemon: the browser's connection is on node node-b"
            . " and the daemon's own body does not travel between nodes; set HILOS_DATA_EXPORT_XACCEL_LOCATION",
        ], $agent->errors);

        $agent->onSignalHttpRequest(new HttpRequestDTO('request', 'GET', DataExportHttp::DOWNLOAD_PATH, [], 'owner', 'node-a'), '', '');
        self::assertSame(200, $agent->httpReply?->status);
        self::assertStringStartsWith('PK', $agent->httpReply->body);
    }

    /**
     * A project without notifications has no push table, which must not prevent its export.
     *
     * @throws HilosException When a fixture or archive write fails
     */
    public function testBuildsForAProjectWithoutNotifications(): void
    {
        DataExportWithoutNotificationsTestHilos::initBrowser();
        Database::sqlRun('DROP TABLE hilos_push_subscription');
        Database::sqlRun('DROP TABLE hilos_notification_preference');
        Database::sqlRun('DROP TABLE hilos_notification');
        Schema::reset();
        Schema::initialize();
        $export = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();
        self::assertSame(DataExportState::READY, $export->state);
        $archive = new PharData($this->directory . '/' . $export->storedName);
        self::assertSame([], self::section($archive, 'push_subscriptions'));
        self::assertFalse(isset($archive['notifications.json']));
        self::assertFalse(isset($archive['notification_preferences.json']));
        self::assertSame([], self::section($archive, 'legal_acceptances'));
    }

    /**
     * Startup discards missing/expired copies and orphan files, retaining live ready and queued rows.
     *
     * The cluster directory marker is no orphan: it is the framework's file, and a sweep that took it
     * would split a cluster on the next restart of a node (HIL-1242). `glob('/*')` does not list a
     * dot file, so the marker is asserted on its own.
     *
     * @throws HilosException When fixture or reconciliation fails
     */
    public function testStartupCleansOrphansMissingFilesAndExpiredCopies(): void
    {
        mkdir($this->directory);
        $future = TimeHelper::nowMs() + self::DAY;
        foreach ([7 => 'kept.zip', 8 => 'missing.zip', 9 => 'expired.zip'] as $userId => $name) {
            $row = Hilos::$db->dataExports->actions->order($userId, self::ORDERED_AT);
            $row->actions->finishReady($name, 4, self::ORDERED_AT + self::MINUTE, $userId === 9 ? self::ORDERED_AT + self::DAY : $future, 'UTC');
        }
        Hilos::$db->dataExports->actions->order(10, self::ORDERED_AT)->actions->finishFailed(
            self::ORDERED_AT + self::MINUTE, self::ORDERED_AT + self::DAY,
        );
        Hilos::$db->dataExports->actions->order(11, self::ORDERED_AT);
        foreach (['kept.zip', 'expired.zip', 'abandoned.building.zip', 'orphan.zip', ClusterDirectoryMarker::FILE_NAME] as $name) {
            file_put_contents($this->directory . '/' . $name, 'file');
        }
        $agent = new DataExportTestAgent();
        $agent->onStart();
        self::assertSame(['kept.zip'], array_map('basename', glob($this->directory . '/*')));
        self::assertFileExists(ClusterDirectoryMarker::pathIn($this->directory));
        foreach ([8, 9, 10] as $userId) {
            self::assertNull(Hilos::$db->dataExports->ofUser($userId));
        }
        self::assertSame(DataExportState::PREPARING, Hilos::$db->dataExports->ofUser(11)?->state);
        self::assertSame([null, null, null], $agent->published);
        $agent->onTick();
        self::assertSame(DataExportState::READY, Hilos::$db->dataExports->ofUser(11)?->state);
    }

    /**
     * An idle tick does not ask the database for requests: only an order through the agent or a start
     * sends it there. A request written behind the agent's back, which nothing in production does,
     * waits for the next start.
     *
     * @throws HilosException When the fixture or build fails
     */
    public function testAnIdleTickLeavesTheQueueUnreadUntilTheNextStart(): void
    {
        $agent = new DataExportTestAgent();
        $agent->onStart();
        $agent->onTick();
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent->onTick();
        $agent->onTick();
        self::assertSame(DataExportState::PREPARING, Hilos::$db->dataExports->ofUser(7)?->state);

        $restarted = new DataExportTestAgent();
        $restarted->onStart();
        $restarted->onTick();
        self::assertSame(DataExportState::READY, Hilos::$db->dataExports->ofUser(7)?->state);
    }

    /**
     * Erasure commits during the project export, while the worker cannot consume its sync frame.
     *
     * @throws HilosException When the fixture or build fails
     */
    public function testErasureDuringBuildDiscardsEverythingWithoutPublication(): void
    {
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->duringExport = static function (): void {
            Database::sqlRun("INSERT INTO hilos_account_deletion (user_id, requested_at, effective_at, completed_at) "
                . "VALUES (7, 1767225600000, 1767312000000, 1767312060000)");
        };
        $agent->onStart();
        $agent->onTick();
        self::assertNull(Hilos::$db->dataExports->ofUser(7));
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([], $agent->published);
        self::assertSame([], $this->announcements());
    }

    /**
     * An order whose person's erasure has begun before the build is discarded without being built.
     *
     * @throws HilosException When the fixture or the tick fails
     */
    public function testErasureBegunBeforeBuildDiscardsTheOrderUnbuilt(): void
    {
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        self::beginErasure(7);
        $agent = new DataExportTestAgent();
        $agent->duringExport = static function (): void {
            self::fail('The copy of a person whose erasure has begun was built');
        };
        $agent->onStart();
        $agent->onTick();
        self::assertNull(Hilos::$db->dataExports->ofUser(7));
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([], $agent->published);
        self::assertSame([], $this->announcements());
    }

    /**
     * Erasure begins during the project export: the build is discarded as for a completed one.
     *
     * @throws HilosException When the fixture or build fails
     */
    public function testErasureBegunDuringBuildDiscardsEverythingWithoutPublication(): void
    {
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->duringExport = static function (): void {
            self::beginErasure(7);
        };
        $agent->onStart();
        $agent->onTick();
        self::assertNull(Hilos::$db->dataExports->ofUser(7));
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([], $agent->published);
        self::assertSame([], $this->announcements());
    }

    /**
     * A completion for a replaced request cannot publish the old archive.
     *
     * @throws HilosException When the fixture or build fails
     */
    public function testReplacedRequestCannotPublishLateCompletion(): void
    {
        Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->duringExport = static function (): void {
            Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT + self::DAY);
        };
        $agent->onStart();
        $agent->onTick();
        self::assertSame(self::ORDERED_AT + self::DAY, Hilos::$db->dataExports->ofUser(7)?->requestedAt);
        self::assertSame(DataExportState::PREPARING, Hilos::$db->dataExports->ofUser(7)?->state);
        self::assertSame([], glob($this->directory . '/*'));
        self::assertSame([], $agent->published);
        self::assertSame([], $this->announcements());
    }

    /**
     * A failed project contribution discards partial bytes, records failure and waits for a new order.
     *
     * @throws HilosException When the fixture or build fails
     */
    public function testFailureDoesNotRetryItself(): void
    {
        $export = Hilos::$db->dataExports->actions->order(7, self::ORDERED_AT);
        $agent = new DataExportTestAgent();
        $agent->duringExport = static function (): void { throw new FsException('Missing project attachment'); };
        $agent->onStart();
        $agent->onTick();
        self::assertSame(DataExportState::FAILED, $export->state);
        self::assertNull($export->storedName);
        self::assertSame([], glob($this->directory . '/*'));
        $agent->onTick();
        self::assertCount(1, $agent->published);
        self::assertSame('failed', $agent->published[0]['state']);
        $announcements = $this->announcements();
        self::assertCount(1, $announcements);
        self::assertSame(DataExportNotificationType::FAILED, $announcements[0]->type);
        self::assertSame(7, $announcements[0]->userId);
        self::assertSame('warning', $announcements[0]->severity);
        self::assertSame('We could not prepare your copy of your data', $announcements[0]->title);
        self::assertSame('Open Profile › Your data to try again.', $announcements[0]->body);
        self::assertSame(['url' => '/profile/data'], $announcements[0]->data);
        self::assertNull($announcements[0]->channels);
    }

    /**
     * @param WireContractCase $case Success or refusal to compare with the correlated reply
     * @param string $acceptKey Order's issuing tab
     */
    private function assertWireOrderReply(WireContractCase $case, string $acceptKey): void
    {
        $signal = $this->takeWireSignal(SignalConstants::ACTION_SUCCESS, SignalConstants::ACTION_ERROR);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame($acceptKey, $signal->data->targetAcceptKey);
        $case->assertSent(WireContractServer::frame($signal));
    }

    /** @param WireContractCase $case State publication expected by the person's tabs */
    private function assertWireExportState(WireContractCase $case): void
    {
        $signal = $this->takeWireSignal(HilosSignalConstants::HILOS_DATA_EXPORT_STATE);
        self::assertInstanceOf(WebSocketSignalData::class, $signal->data);
        self::assertSame(DataExportGroup::forUser(self::WIRE_USER_ID), $signal->data->targetGroup);
        self::assertInstanceOf(DataExportStateSignalData::class, $signal->data->data);
        $case->assertSent(WireContractServer::frame($signal));
    }

    /**
     * @param string ...$names Signal names of interest alongside DB syncs and group joins
     * @return SignalDTO The single matching queued signal
     */
    private function takeWireSignal(string ...$names): SignalDTO
    {
        $matching = [];
        while (($signal = Hilos::$sr->getNextQueuedSignal()) !== null) {
            if (in_array($signal->signalName->getName(), $names, true)) {
                $matching[] = $signal;
            }
        }
        self::assertCount(1, $matching);

        return $matching[0];
    }

    /**
     * @param string $mode Exact server text policy for the call
     * @param string $project Project zone for the call
     * @param Closure(): void $assertions Work done under that policy
     */
    private function withZoneEnvironment(string $mode, string $project, Closure $assertions): void
    {
        $previousMode = getenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name);
        $previousProject = getenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name);
        try {
            putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . '=' . $mode);
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . '=' . $project);
            $assertions();
        } finally {
            putenv(EnvConstants::HILOS_SERVER_TEXT_TIME_ZONE_MODE->name . ($previousMode === false ? '' : '=' . $previousMode));
            putenv(EnvConstants::HILOS_PROJECT_TIME_ZONE->name . ($previousProject === false ? '' : '=' . $previousProject));
        }
    }

    /**
     * Writes the start of the person's erasure on a standing deletion request (HIL-1939).
     *
     * @param int $userId Person whose erasure begins
     * @throws HilosException When the row cannot be written
     */
    private static function beginErasure(int $userId): void
    {
        Database::sqlRun(
            'INSERT INTO `hilos_account_deletion` (`user_id`, `requested_at`, `effective_at`, `started_at`) VALUES (?, ?, ?, ?)',
            [$userId, 1767225600000, 1767312000000, 1767225660000],
        );
    }

    /** @return list<NotificationEmitSignalData> Completion notices queued for the notification owner */
    private function announcements(): array
    {
        $notices = [];
        while (($signal = Hilos::$sr?->getNextQueuedSignal()) !== null) {
            if ($signal->signalName->getName() !== HilosSignalConstants::HILOS_NOTIFICATION_EMIT) {
                continue;
            }
            self::assertInstanceOf(AgentSignalData::class, $signal->data);
            self::assertInstanceOf(NotificationEmitSignalData::class, $signal->data->data);
            $notices[] = $signal->data->data;
        }

        return $notices;
    }

    /**
     * @param PharData $archive Prepared ZIP
     * @param string $name Section name
     * @return mixed Decoded JSON for assertions
     */
    private static function section(PharData $archive, string $name): mixed
    {
        return json_decode($archive[$name . '.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}

final class DataExportTestFs extends FsContext
{
    /**
     * @param string $path Private test directory
     * @param ?string $filesPath Optional published-files directory
     */
    public function __construct(private readonly string $path, private readonly ?string $filesPath = null) { }

    /** Registers a fresh directory for each test. */
    public function configure(): void
    {
        $this->registerDirectory(self::DATA_EXPORT, $this->path, DirectoryScope::CLUSTER);
        if ($this->filesPath !== null) {
            $this->registerDirectory(self::FILES, $this->filesPath, DirectoryScope::CLUSTER);
        }
    }
}

class DataExportTestHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::NOTIFICATIONS];
    protected const ?string LEGAL_CATALOG = LegalCatalogStub::class;

    /** @return HilosDbContext Framework collections used by the fixture */
    protected static function createDb(): HilosDbContext
    {
        return new HilosSessionTestDbContext();
    }
}

final class DataExportPhotoTestHilos extends DataExportTestHilos
{
    protected const array FEATURES = [HilosFeature::NOTIFICATIONS, HilosFeature::PROFILE_PHOTO];
}

final class DataExportWithoutNotificationsTestHilos extends DataExportTestHilos
{
    protected const array FEATURES = [];
}

/** Mounts the export agent's inherited action and the profile data page. */
abstract class DataExportWireHilos extends DataExportTestHilos
{
    public const array AGENTS = [DataExportWireAgent::AGENT_TYPE => [AgentRegistryKey::WORKER => DataExportWireAgent::class]];
    public const array PAGES = [DataExportWireProfilePage::PAGE => DataExportWireProfilePage::class];
}

final class DataExportWireRouter extends SignalRouter
{
    /** @return class-string<Hilos> Fixture project serving the data export contracts */
    protected function hilosClass(): string
    {
        return DataExportWireHilos::class;
    }
}

final class DataExportWireProfilePage extends AbstractHilosProfileDataPage
{
    public const string SUBSCRIPTION_AGENT_TYPE = DataExportWireAgent::AGENT_TYPE;
}

/** Allows a persisted export state to be published through its real group route. */
final class DataExportWireAgent extends AbstractDataExportAgent
{
    /** @param int $userId Owner whose persisted state to publish */
    public function publishState(int $userId): void
    {
        parent::publishState($userId);
    }
}

final class DataExportTestAgent extends AbstractDataExportAgent
{
    /** @var list<?array<string, mixed>> State publications captured at the group boundary */
    public array $published = [];
    public ?Closure $duringExport = null;
    public ?HttpReplyDTO $httpReply = null;
    /** @var list<string> Error lines */
    public array $errors = [];

    /** @param HttpReplyDTO $reply Captured HTTP response */
    public function replyToHttpRequest(HttpReplyDTO $reply): void
    {
        $this->httpReply = $reply;
    }

    /** @param string $message Message the export agent logged */
    protected function logAgentError(string $message): void
    {
        $this->errors[] = $message;
    }

    /**
     * @param int $userId Export owner
     * @param DataExportWriter $writer Real archive writer
     * @throws HilosException When the test simulates a project failure
     */
    protected function applyAccountExport(int $userId, DataExportWriter $writer): void
    {
        $writer->section('project', ['id' => $userId]);
        ($this->duringExport)?->__invoke();
    }

    /**
     * @param int $userId Export owner
     * @throws HilosException When the published state cannot be read
     */
    protected function publishState(int $userId): void
    {
        $this->published[] = DataExportStateProjector::stateFor($userId)->dataExport;
    }
}

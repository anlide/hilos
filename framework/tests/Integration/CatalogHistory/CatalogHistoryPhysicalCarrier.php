<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration\CatalogHistory;

use Hilos\Database\CatalogHistoryCommitDriver;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Database\Schema\Schema;
use JsonException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Assert;
use stdClass;

/** An explicit carrier supplies this invocation's fresh schema and direct server addresses. */
final readonly class CatalogHistoryPhysicalCarrier
{
    public const array OPENING = [
        'open-commit', 'open-rollback', 'pk1-live', 'pk1-ended', 'begin-reply', 'begin-diagnostic',
        'commit-drain', 'commit-before-send',
    ];
    public const array MIXED = ['mixed-commit', 'mixed-rollback'];
    public const array GALERA = ['galera-ab', 'galera-ba', 'galera-holder-ab', 'galera-holder-ba'];
    private const array VARIANTS = [...self::OPENING, ...self::MIXED, ...self::GALERA];
    private const string VARIANT_ENV = 'HILOS_TEST_CATALOG_VARIANT';
    private const string CARRIER_ENV = 'HILOS_TEST_CATALOG_CARRIER';

    /**
     * @param array{host: string, port: int, member: string, serverId: string} $first Writer endpoint after applying the variant order
     * @param array{host: string, port: int, member: string, serverId: string} $second Contender endpoint after applying the variant order
     */
    private function __construct(
        public string $variant,
        private string $schema,
        private string $user,
        private string $password,
        public array $first,
        public array $second,
    ) {
    }

    /** @return ?string Known variant, or null when no physical run was requested */
    public static function requestedVariant(): ?string
    {
        $variant = getenv(self::VARIANT_ENV);
        if ($variant === false && getenv(self::CARRIER_ENV) === false) {
            return null;
        }
        Assert::assertTrue(in_array($variant, self::VARIANTS, true), 'Select a known ' . self::VARIANT_ENV . '.');

        return $variant;
    }

    /**
     * Reads the designated manifest before any connection. The manifest maps variant names to
     * fresh test schemas, credentials, and direct endpoints with expected server identities.
     * Every Galera profile declares first=A and second=B. The ba variants swap the pair for the run.
     */
    public static function selected(string $variant): self
    {
        Assert::assertSame('test', getenv('APP_ENV'), 'Physical catalog history requires APP_ENV=test.');
        $path = getenv(self::CARRIER_ENV);
        Assert::assertTrue(
            is_string($path) && is_file($path) && is_readable($path),
            'Set ' . self::CARRIER_ENV . ' to a readable carrier manifest.',
        );
        // warning-suppressed: a failed read is diagnosed without disclosing the path.
        $contents = @file_get_contents($path);
        Assert::assertNotFalse($contents, 'Could not read the physical catalog history carrier manifest.');
        try {
            $manifest = json_decode($contents, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Assert::fail('The physical catalog history carrier manifest must contain valid JSON.');
        }
        Assert::assertTrue(
            $manifest instanceof stdClass && ($manifest->environment ?? null) === 'test'
                && ($manifest->profiles ?? null) instanceof stdClass,
            'The carrier manifest must declare the test environment and a profiles object.',
        );
        $profiles = $manifest->profiles;
        Assert::assertTrue(isset($profiles->{$variant}), 'The manifest has no profile for ' . $variant . '.');

        $schemas = [];
        $galeraPair = null;
        foreach ($profiles as $name => $profile) {
            Assert::assertTrue(in_array($name, self::VARIANTS, true), 'Carrier profile names must be known variants.');
            Assert::assertTrue(
                $profile instanceof stdClass && is_string($profile->schema ?? null)
                    && preg_match('/^[a-zA-Z0-9_-]+$/D', $profile->schema) === 1,
                'The carrier profile for ' . $name . ' requires a valid schema name.',
            );
            Assert::assertFalse(in_array($profile->schema, $schemas, true), 'Each physical variant needs its own fresh schema.');
            $schemas[] = $profile->schema;
            if (in_array($name, self::GALERA, true)) {
                $first = self::endpoint($profile->first ?? null);
                $second = self::endpoint($profile->second ?? null);
                Assert::assertTrue(
                    [$first['host'], $first['port']] !== [$second['host'], $second['port']]
                        && $first['member'] !== $second['member'] && $first['serverId'] !== $second['serverId'],
                    'Galera requires two direct addresses with distinct physical server identities.',
                );
                $galeraPair ??= [$first, $second];
                Assert::assertTrue($galeraPair === [$first, $second], 'Galera profiles must declare the same ordered pair of endpoints.');
            }
        }

        $profile = $profiles->{$variant};
        Assert::assertTrue(
            is_string($profile->user ?? null) && $profile->user !== '' && is_string($profile->password ?? null),
            'The selected carrier profile requires database credentials.',
        );
        if (in_array($variant, self::GALERA, true)) {
            [$first, $second] = str_ends_with($variant, '-ba') ? array_reverse($galeraPair) : $galeraPair;
        } else {
            $first = self::endpoint($profile->first ?? null);
            $second = self::endpoint($profile->second ?? null);
            Assert::assertTrue($first === $second, 'The single-primary variants require two sessions on the same endpoint.');
        }

        return new self($variant, $profile->schema, $profile->user, $profile->password, $first, $second);
    }

    /** @return array{host: string, port: int, member: string, serverId: string} Validated direct endpoint */
    private static function endpoint(mixed $endpoint): array
    {
        Assert::assertTrue(
            $endpoint instanceof stdClass && is_string($endpoint->host ?? null)
                && preg_match('/^[a-zA-Z0-9_.:-]+$/D', $endpoint->host) === 1 && $endpoint->host !== 'localhost',
            'A carrier endpoint requires a direct TCP host.',
        );
        Assert::assertTrue(
            is_string($endpoint->member ?? null) && $endpoint->member !== ''
                && is_string($endpoint->serverId ?? null) && ctype_digit($endpoint->serverId),
            'A carrier endpoint requires the expected hostname and numeric server ID.',
        );
        Assert::assertTrue(
            is_int($endpoint->port ?? null) && $endpoint->port > 0 && $endpoint->port <= 65535,
            'A carrier endpoint requires a TCP port in range.',
        );

        return ['host' => $endpoint->host, 'port' => $endpoint->port, 'member' => $endpoint->member, 'serverId' => $endpoint->serverId];
    }

    public function connectPrimary(array $endpoint): mysqli
    {
        Database::configure(
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
            host: $endpoint['host'],
            user: $this->user,
            password: $this->password,
            database: $this->schema,
            port: $endpoint['port'],
        );
        try {
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
        } catch (DatabaseException $failure) {
            Assert::fail('Could not connect the carrier PRIMARY for ' . $this->variant . ' (database error ' . $failure->getCode() . ').');
        }
        $link = self::primaryLink();
        $this->assertEndpoint($endpoint, self::identity($link));
        Schema::initialize();

        return $link;
    }

    public static function primaryLink(): mysqli
    {
        $link = null;
        CatalogHistoryCommitDriver::$multiQuery = static function (mysqli $native, string $sql) use (&$link): bool {
            $link = $native;

            return $native->multi_query($sql);
        };
        try {
            Database::sql('SELECT 1 AS physical_primary');
        } finally {
            CatalogHistoryCommitDriver::$multiQuery = null;
        }
        Assert::assertInstanceOf(mysqli::class, $link);

        return $link;
    }

    public function connectObserver(array $endpoint): mysqli
    {
        try {
            $link = new mysqli($endpoint['host'], $this->user, $this->password, $this->schema, $endpoint['port']);
        } catch (mysqli_sql_exception $failure) {
            Assert::fail('Could not open a carrier observer for ' . $this->variant . ' (database error ' . $failure->getCode() . ').');
        }
        $this->assertEndpoint($endpoint, self::identity($link));

        return $link;
    }

    public function assertEndpoint(array $endpoint, array $identity): void
    {
        Assert::assertTrue(
            $endpoint['member'] === $identity['member'] && $endpoint['serverId'] === $identity['server_id'],
            'The carrier reached a different physical server for ' . $this->variant . '.',
        );
        Assert::assertTrue($this->schema === $identity['schema_name'], 'The carrier reached a different schema.');
        Assert::assertGreaterThan(0, (int)$identity['session_id'], 'The carrier must use a real server session.');
        Assert::assertSame(0, (int)$identity['read_only'], 'The carrier must connect to a writable member.');
    }

    public static function identity(mysqli $link): array
    {
        return self::rows(
            $link,
            'SELECT @@hostname AS member, CAST(@@server_id AS CHAR) AS server_id, CONNECTION_ID() AS session_id,'
                . ' DATABASE() AS schema_name, @@read_only AS read_only',
        )[0];
    }

    public static function assertCausalRead(mysqli $link): string
    {
        $flags = self::rows($link, 'SELECT @@wsrep_sync_wait AS sync_wait, @@wsrep_dirty_reads AS dirty_reads')[0];
        Assert::assertSame(1, (int)$flags['sync_wait'] & 1);
        Assert::assertSame(0, (int)$flags['dirty_reads']);
        $status = array_column(self::rows(
            $link,
            "SHOW GLOBAL STATUS WHERE Variable_name IN
            ('wsrep_cluster_state_uuid', 'wsrep_cluster_status', 'wsrep_ready', 'wsrep_local_state_comment')",
        ), 'Value', 'Variable_name');
        Assert::assertSame('Primary', $status['wsrep_cluster_status']);
        Assert::assertSame('ON', $status['wsrep_ready']);
        Assert::assertSame('Synced', $status['wsrep_local_state_comment']);
        Assert::assertMatchesRegularExpression('/^[a-f0-9-]{36}$/D', $status['wsrep_cluster_state_uuid']);

        return $status['wsrep_cluster_state_uuid'];
    }

    /** The observation runs on a distinct link, or at a native boundary on the same link. */
    public static function snapshot(mysqli $link): array
    {
        return [
            'history' => self::rows($link, 'SELECT * FROM hilos_i18n_catalog_update ORDER BY id'),
            'writes' => self::rows($link, 'SELECT * FROM hilos_i18n_catalog_write ORDER BY id'),
        ];
    }

    public static function rows(mysqli $link, string $sql): array
    {
        $result = $link->query($sql);
        Assert::assertInstanceOf(mysqli_result::class, $result);
        try {
            return $result->fetch_all(MYSQLI_ASSOC);
        } finally {
            $result->free();
        }
    }

    public static function transactionEvent(mysqli $observer, int $sessionId): array
    {
        return array_values(array_filter(
            self::transactionState($observer, $sessionId),
            static fn (array $row): bool => $row['STATE'] === 'ACTIVE' && $row['END_EVENT_ID'] === null,
        ));
    }

    public static function transactionState(mysqli $observer, int $sessionId): array
    {
        return self::rows(
            $observer,
            'SELECT t.PROCESSLIST_ID, e.THREAD_ID, e.EVENT_ID, e.STATE, e.END_EVENT_ID
            FROM performance_schema.threads t
            JOIN performance_schema.events_transactions_current e ON e.THREAD_ID = t.THREAD_ID
            WHERE t.PROCESSLIST_ID = ' . $sessionId . " AND e.AUTOCOMMIT = 'NO'",
        );
    }

    public static function queryCount(mysqli $link): int
    {
        Assert::assertTrue(filter_var(ini_get('mysqlnd.collect_statistics'), FILTER_VALIDATE_BOOL));
        $count = mysqli_get_connection_stats($link)['com_query'];
        Assert::assertMatchesRegularExpression('/^[0-9]+$/D', $count);

        return (int)$count;
    }
}

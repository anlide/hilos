<?php

declare(strict_types=1);

namespace Demo\EcommerceShop\Tests\Integration;

use Demo\EcommerceShop\Database\Entity\Item\SessionProductCart;
use Demo\EcommerceShop\Database\Entity\Item\ShopGuestCartTransfer;
use Hilos\Backup\Anonymization\AnonymizationCompatibilityValidator;
use Hilos\Backup\Anonymization\AnonymizationCoverageValidator;
use Hilos\Backup\Anonymization\AnonymizationSqlBuilder;
use Hilos\Backup\Anonymization\AnonymizationStartupGuard;
use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Backup\Exception\AnonymizationConfigException;
use Hilos\Backup\Exception\UnclassifiedLiveSchemaException;
use Hilos\Database\Database;
use Hilos\Database\DatabaseException;
use Hilos\Database\Entity\Item\Session;
use Hilos\Database\SqlParamCollection;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * Integration test: the collected PII registry against the demo's live schema.
 *
 * The registry is collected out of what each table declares about itself, and the two
 * ways it goes wrong are invisible to a unit test. It can fall behind the schema - a
 * migration adds a table or a column and nobody classifies it - and it can name a strategy
 * the column cannot carry. The first is what the coverage gates refuse, and the cases here
 * ask both of them the same question against the database the demo actually creates: the
 * archive gate the way a restore asks it, the startup gate the way a daemon does. The
 * second no gate can see, because it is the database's opinion of an `UPDATE`, so the last
 * case builds the whole pass and runs it.
 *
 * Runs on top of the test database raised by composer run test:db-reset; it neither
 * creates nor drops schema, reads information_schema, and rolls back everything it writes.
 *
 * The same test chat, tasks and binance-btc-tracker keep, because the obligation comes with
 * the feature and not with the demo: this one declares backup too (HIL-1225), and its node
 * refuses to start on a schema the startup gate below would refuse.
 */
final class PiiRegistryCoverageTest extends IntegrationTestCase
{
    /** The demo runs on the single primary connection. */
    private const int CONNECTION_INDEX = 0;

    /**
     * Lower bound on the tables read out of the live schema, so an introspection query
     * that returned nothing cannot pass as a covered schema. The demo carries many more
     * today, every one of them the framework's but `warehouse`, `category`, `category_slug`,
     * `product`, `product_slug`, `product_warehouse_stock`, `session_product_cart`,
     * `user_product_cart` and `voucher`, the shop's own; this is a floor, because adding a table is allowed
     * and adding a row for it is what the coverage gate then demands.
     */
    private const int MIN_LIVE_TABLE_COUNT = 21;

    /**
     * Lower bound on the statements the pass builds, for the same reason: a registry whose
     * rows all lost their columns would still validate (an empty column map is a legal
     * classification) and would then execute nothing at all.
     */
    private const int MIN_PASS_STATEMENT_COUNT = 17;

    /**
     * Salt the statements under test are built with. Fixed rather than minted, because a
     * test that fails only on some runs is worse than one that never exercises a random
     * salt; the salt's own randomness is the restore's business ({@see AnonymizationSqlBuilder}).
     */
    private const string TEST_SALT = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    /** Name the probe row is written with, so the pass has a row to rewrite. */
    private const string PROBE_USER_NAME = 'PII coverage probe';

    /** Personal preference the pass must clear from the probe row. */
    private const string PROBE_USER_TIME_ZONE = 'Europe/Warsaw';

    /** Last usable zone a browser of the person named (HIL-1582); the pass must clear it from the probe row. */
    private const string PROBE_USER_LAST_BROWSER_TIME_ZONE = 'America/New_York';

    /** Personal preference the pass must clear from the probe row (HIL-2298). */
    private const int PROBE_USER_LANGUAGE_ID = 1;

    /** Personal preference the pass must clear from the probe row (HIL-2298). */
    private const int PROBE_USER_LOCALE_ID = 1;

    /** Token the probe session is written with, so the pass has a session row to purge. */
    private const string PROBE_SESSION_TOKEN = 'pii-coverage-probe-session';

    /** Zone the probe session carries; the table is purged whole, so the row itself must be gone. */
    private const string PROBE_SESSION_BROWSER_TIME_ZONE = 'Asia/Tokyo';

    /**
     * Every table the demo creates must carry a classification, and every column it
     * classifies must be able to carry its strategy.
     *
     * The assertions are the real gates, not comparisons written here: the gates a restore
     * trips are the only judges whose verdict means anything, and a second implementation
     * of them would be free to be more forgiving than the first. The coverage gate is fed
     * the live table names, which for a restore into this demo is what the archive would
     * carry; the compatibility gate is fed the live schema, which is what it is for.
     *
     * @throws AnonymizationConfigException When a table is unclassified, or a declared column
     *     is absent or cannot carry its strategy
     * @throws DatabaseException When an introspection query fails
     */
    public function testRegistryCoversLiveSchema(): void
    {
        $schemas = LiveSchemaReader::read(self::CONNECTION_INDEX);

        $this->assertGreaterThanOrEqual(
            self::MIN_LIVE_TABLE_COUNT,
            count($schemas),
            'The live schema read back fewer tables than the demo creates; the introspection '
            . 'query, not the registry, is what to look at first',
        );

        $registry = PiiRegistry::collect();
        foreach ([Session::_table, SessionProductCart::_table, ShopGuestCartTransfer::_table] as $table) {
            $this->assertTrue($registry->isPurged(self::CONNECTION_INDEX, $table), $table);
        }
        AnonymizationCoverageValidator::validateArchiveTables(
            $registry,
            [self::CONNECTION_INDEX => array_keys($schemas)],
        );
        AnonymizationCompatibilityValidator::validate(
            $registry,
            self::CONNECTION_INDEX,
            $schemas,
            self::maxPrimaryKey(...),
        );
    }

    /**
     * The demo's own node must be able to start: the gate the daemon asks says nothing.
     *
     * The one place the startup gate is exercised over a real schema, and it is asked the way
     * a daemon asks it - its own entry point, its own walk over the configured connections,
     * its own registry. The ways it can refuse are covered by unit cases over built schemas;
     * what only a live database can answer is whether this demo, today, is classified down to
     * the column.
     *
     * @throws UnclassifiedLiveSchemaException When a table or column of the demo carries no
     *     verdict, or the schema cannot be read
     */
    public function testTheStartupGateLetsThisDemoStart(): void
    {
        AnonymizationStartupGuard::assertLiveSchemaClassified();

        $this->expectNotToPerformAssertions();
    }

    /**
     * Every statement the pass would run must be one the database accepts.
     *
     * What no gate can know, because it reads a schema rather than asks the server: a value
     * the column refuses for a reason its declaration does not show. A purge held back by an
     * incoming key is no longer among those (P-070) - the compatibility gate reads the keys
     * and refuses the declaration, whatever order the pass would meet the tables in. The
     * statements are built exactly as a restore builds them and run in the registry's
     * declaration order.
     *
     * @throws AnonymizationConfigException When a strategy cannot be expressed for its column
     * @throws DatabaseException When a statement of the pass is refused
     */
    public function testPassStatementsExecute(): void
    {
        $registry = PiiRegistry::collect();
        $schemas = LiveSchemaReader::read(self::CONNECTION_INDEX);
        $builder = new AnonymizationSqlBuilder(self::TEST_SALT);
        $statements = [];
        foreach ($registry->declaredTables(self::CONNECTION_INDEX) as $table) {
            $schema = $schemas[$table] ?? null;
            if ($schema === null) {
                continue;
            }
            if ($registry->isPurged(self::CONNECTION_INDEX, $table)) {
                $statements[] = $builder->purgeStatement($table);

                continue;
            }
            $update = $builder->updateStatement(
                $schema,
                $registry->strategiesFor(self::CONNECTION_INDEX, $table) ?? [],
            );
            if ($update !== null) {
                $statements[] = $update;
            }
        }

        $this->assertGreaterThanOrEqual(
            self::MIN_PASS_STATEMENT_COUNT,
            count($statements),
            'The pass built fewer statements than the registry declares work for',
        );

        Database::transactionStart();
        try {
            $probeId = self::insertProbeUser();
            $sessionId = self::insertProbeSession();
            Database::sqlRun(
                'INSERT INTO `shop_guest_cart_transfer` (`session_id`, `cart_epoch`, `user_id`) VALUES (?, 0, ?)',
                SqlParamCollection::fromArray([$sessionId, $probeId]),
            );
            $this->assertSame(self::PROBE_USER_TIME_ZONE, self::probeUserTimeZone($probeId));
            $this->assertSame(self::PROBE_USER_LAST_BROWSER_TIME_ZONE, self::probeUserLastBrowserTimeZone($probeId));
            $this->assertSame(self::PROBE_USER_LANGUAGE_ID, self::probeUserLanguageId($probeId));
            $this->assertSame(self::PROBE_USER_LOCALE_ID, self::probeUserLocaleId($probeId));
            $this->assertSame(1, self::probeSessionCount());
            $this->assertSame(1, self::probeTransferCount($probeId));
            foreach ($statements as $statement) {
                Database::sqlRun($statement);
            }
            // Executing on an empty table proves only that the statement parses, and most of
            // this schema is empty after a reset. One row of the demo's own is enough to also
            // prove the pass rewrites rather than passes over.
            $this->assertSame('User ' . $probeId, self::probeUserName($probeId));
            $this->assertNull(self::probeUserTimeZone($probeId));
            $this->assertNull(self::probeUserLastBrowserTimeZone($probeId));
            $this->assertNull(self::probeUserLanguageId($probeId));
            $this->assertNull(self::probeUserLocaleId($probeId));
            $this->assertSame(0, self::probeSessionCount());
            $this->assertSame(0, self::probeTransferCount($probeId));
        } finally {
            Database::transactionRollback();
        }
    }

    /**
     * Reads the largest primary key a table holds, the way a restore reads it.
     *
     * @param string $table Table to read
     * @param string $column Its single primary key column
     * @return int Largest key value, or 0 when the table holds no rows
     * @throws DatabaseException When the query fails
     */
    private static function maxPrimaryKey(string $table, string $column): int
    {
        Database::sql(AnonymizationSqlBuilder::maxPrimaryKeyStatement($table, $column));

        return (int)Database::field(AnonymizationSqlBuilder::MAX_PRIMARY_KEY_ALIAS);
    }

    /**
     * Writes one row the pass has something to do to, inside the caller's transaction.
     *
     * Written with raw SQL rather than through the ORM: the row exists to be rewritten by
     * a statement the database runs, so anything the object layer would put between the
     * two would be measuring itself. The key is read back by name rather than taken from
     * `lastInsertId()`, which a prepared insert leaves at zero.
     *
     * @return int Primary key of the written row
     * @throws DatabaseException When the insert or the read-back fails
     */
    private static function insertProbeUser(): int
    {
        Database::sqlRun(
            'INSERT INTO `hilos_user` (`name`, `time_zone`, `last_browser_time_zone`, `language_id`, `locale_id`) VALUES (?, ?, ?, ?, ?)',
            SqlParamCollection::fromArray([
                self::PROBE_USER_NAME,
                self::PROBE_USER_TIME_ZONE,
                self::PROBE_USER_LAST_BROWSER_TIME_ZONE,
                self::PROBE_USER_LANGUAGE_ID,
                self::PROBE_USER_LOCALE_ID,
            ]),
        );
        Database::sql(
            'SELECT `id` FROM `hilos_user` WHERE `name` = ? ORDER BY `id` DESC LIMIT 1',
            SqlParamCollection::fromArray([self::PROBE_USER_NAME]),
        );

        return (int)Database::field('id');
    }

    /**
     * @param int $probeId Primary key of the probe row
     * @return ?string Name the probe row currently carries, or null when it is gone
     * @throws DatabaseException When the query fails
     */
    private static function probeUserName(int $probeId): ?string
    {
        Database::sql(
            'SELECT `name` FROM `hilos_user` WHERE `id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        );
        $name = Database::field('name');

        return $name === null ? null : (string)$name;
    }

    /**
     * @param int $probeId Primary key of the probe row
     * @return ?int Stored language id, or null after anonymization
     * @throws DatabaseException When the query fails
     */
    private static function probeUserLanguageId(int $probeId): ?int
    {
        Database::sql(
            'SELECT `language_id` FROM `hilos_user` WHERE `id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        );
        $languageId = Database::field('language_id');

        return $languageId === null ? null : (int)$languageId;
    }

    /**
     * @param int $probeId Primary key of the probe row
     * @return ?int Stored locale id, or null after anonymization
     * @throws DatabaseException When the query fails
     */
    private static function probeUserLocaleId(int $probeId): ?int
    {
        Database::sql(
            'SELECT `locale_id` FROM `hilos_user` WHERE `id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        );
        $localeId = Database::field('locale_id');

        return $localeId === null ? null : (int)$localeId;
    }

    private static function probeUserTimeZone(int $probeId): ?string
    {
        Database::sql(
            'SELECT `time_zone` FROM `hilos_user` WHERE `id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        );
        $timeZone = Database::field('time_zone');

        return $timeZone === null ? null : (string)$timeZone;
    }

    /**
     * @param int $probeId Primary key of the probe row
     * @return ?string Stored last browser time zone, or null after anonymization
     * @throws DatabaseException When the query fails
     */
    private static function probeUserLastBrowserTimeZone(int $probeId): ?string
    {
        Database::sql(
            'SELECT `last_browser_time_zone` FROM `hilos_user` WHERE `id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        );
        $timeZone = Database::field('last_browser_time_zone');

        return $timeZone === null ? null : (string)$timeZone;
    }

    /**
     * Writes one session row that carries a browser time zone, inside the caller's transaction.
     *
     * Raw SQL for the same reason as the probe user: the row exists to meet the statement the
     * database runs, not the object layer.
     *
     * @return int ID of the inserted browser session
     * @throws DatabaseException When the insert fails
     */
    private static function insertProbeSession(): int
    {
        $now = TimeHelper::nowMs();
        Database::sqlRun(
            'INSERT INTO `hilos_session` (`token`, `browser_time_zone`, `created_at`, `last_seen_at`) VALUES (?, ?, ?, ?)',
            SqlParamCollection::fromArray([self::PROBE_SESSION_TOKEN, self::PROBE_SESSION_BROWSER_TIME_ZONE, $now, $now]),
        );

        return Database::lastInsertId();
    }

    /**
     * @return int Number of probe session rows the table still holds
     * @throws DatabaseException When the query fails
     */
    private static function probeSessionCount(): int
    {
        Database::sql(
            'SELECT COUNT(*) AS `probe_count` FROM `hilos_session` WHERE `token` = ?',
            SqlParamCollection::fromArray([self::PROBE_SESSION_TOKEN]),
        );

        return (int)Database::field('probe_count');
    }

    /**
     * Counts the probe account's transfer rows.
     *
     * @param int $probeId Probe user ID
     * @return int Number of rows still in the transfer table
     */
    private static function probeTransferCount(int $probeId): int
    {
        return (int)Database::sql(
            'SELECT COUNT(*) AS `probe_count` FROM `shop_guest_cart_transfer` WHERE `user_id` = ?',
            SqlParamCollection::fromArray([$probeId]),
        )->field('probe_count');
    }
}

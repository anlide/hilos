<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Constants\TimeConstants;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Context\HilosDbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseConnectionPolicy;
use Hilos\Database\DatabaseException;
use Hilos\Database\Exception\View\ObjectCollectionNotFoundException;
use Hilos\Hilos;
use Hilos\Utils\Helpers\TimeHelper;

/**
 * Base for the session cases that need the framework session tables and a live Hilos::$db.
 *
 * The session carry-over (HIL-479) is a database mechanism end to end - it reads rows written
 * before a restore and writes rows into the database that replaced it - so it cannot be pinned
 * without a real one. This base raises the framework tables it touches from their migration
 * stubs, mounts a framework database context over them, and takes both down again, so the shared
 * framework test database is left as it was found.
 */
abstract class HilosSessionIntegrationTestCase extends FrameworkIntegrationTestCase
{
    /**
     * @var list<string> Framework tables these cases need. `hilos_setting` is not read by the
     *     carry-over: it is the one framework collection loaded eagerly, so a re-hydration - the
     *     very thing a restore triggers - reaches for it whether the case cares about it or not.
     *     The registration holds join them because the wait a session carries is only half the
     *     story since HIL-833: what the handshake answers depends on whether a hold stands
     *     behind that wait, so the table has to be there to be empty. The second factor's
     *     tables join for the same kind of reason (HIL-494): every sign-in the holder grants
     *     asks first whether the person has a factor to show. The account deletion requests
     *     join because the holder is the one that erases an account when its request falls due
     *     (HIL-302). The people join because the framework asks who the administrators are
     *     from its own table (HIL-1198), and a restore announces its outcome to them beside
     *     the person who asked for it; the table has to be there to be empty. Their rename
     *     journal joins because the export writes a person's renames and the users library
     *     writes the journal with the name (HIL-1195); its keys hold hilos_user, so it comes
     *     after it and is dropped before it. Their merges join for the same two reasons
     *     (HIL-1199): the export writes both sides of a person's merges, and who the
     *     administrators are leaves out a merged account. The access log joins because every
     *     sign-in the holder grants writes a row of it, and every handshake of a signed-in
     *     session from a new address does too (HIL-1174). The restrictions of browser trust
     *     join beside the trusts, because whether a trust still lets a person past the second
     *     factor depends on the shortenings saved after it was granted (HIL-1900). The account
     *     operations join because a merge asks whether either account is in the circle of an open
     *     erasure (HIL-1960); the table has to be there to be empty.
     */
    private const array TABLES = [
        'hilos_user',
        'hilos_user_rename',
        'hilos_user_merge',
        'hilos_account_merge_fence',
        'hilos_session',
        'hilos_identity',
        'hilos_setting',
        'hilos_registration_reservation',
        'hilos_second_factor',
        'hilos_second_factor_backup_code',
        'hilos_second_factor_trust',
        'hilos_second_factor_trust_restriction',
        'hilos_second_factor_reset',
        'hilos_second_factor_setting',
        'hilos_step_up',
        'hilos_legal_acceptance',
        'hilos_account_deletion',
        'hilos_account_operation',
        'hilos_account_operation_assignment',
        'hilos_account_operation_result',
        'hilos_data_export',
        'hilos_access_log',
    ];

    /** @var ?DbContext Database context to restore after the test */
    private ?DbContext $previousDb = null;

    /**
     * @throws DatabaseException When a stub statement or the schema reset fails
     * @throws ObjectCollectionNotFoundException When a framework object collection is missing
     */
    protected function setUp(): void
    {
        parent::setUp();

        self::runStubs(down: true);
        self::runStubs(down: false);

        $this->previousDb = Hilos::$db;
        $db = new HilosSessionTestDbContext();
        $db->configure();
        Hilos::$db = $db;
    }

    /**
     * Ends any open transaction before dropping stub tables and always runs parent teardown.
     *
     * @throws DatabaseException When dropping the stub tables fails
     */
    protected function tearDown(): void
    {
        Hilos::$db = $this->previousDb;
        try {
            Database::handlerEnd();
            if (in_array(DatabaseConnectionDefaults::PRIMARY_INDEX, Database::getConfiguredIndices(), true)) {
                if (!Database::isConnected(DatabaseConnectionDefaults::PRIMARY_INDEX)) {
                    Database::connect(
                        DatabaseConnectionDefaults::PRIMARY_INDEX,
                        retryOnConnectionError: true,
                        maxRetries: DatabaseConnectionPolicy::CONNECT_RETRY_MAX_ATTEMPTS,
                        retryDelaySeconds: DatabaseConnectionPolicy::CONNECT_RETRY_DELAY_SECONDS,
                    );
                }
                Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
                self::runStubs(down: true);
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Inserts an identity row the way the auth layer would have.
     *
     * @param int $userId Owning user id
     * @param string $type Identity type
     * @param string $identifier Normalized identifier
     * @throws DatabaseException When the insert fails
     */
    protected static function seedIdentity(int $userId, string $type, string $identifier): void
    {
        Database::sqlRun(
            "INSERT IGNORE INTO `hilos_user` (`id`, `name`) VALUES (?, 'Fixture person')",
            [$userId],
        );
        Database::sqlRun(
            'INSERT INTO `hilos_identity` (`created_at`, `updated_at`, `user_id`, `type`, `identifier`, `verified`) '
            . 'VALUES (1735689600000, 1735689600000, ?, ?, ?, 1)',
            [$userId, $type, $identifier],
        );
    }

    /**
     * Inserts a session row with an explicit lifetime.
     *
     * @param string $token Session cookie token
     * @param ?int $userId Bound user id, or null for an anonymous session
     * @param int $createdAt Creation moment in epoch milliseconds
     * @param ?int $expiresAt Expiry in epoch milliseconds, or null for an open-ended session
     * @param ?int $impersonatorUserId Real administrator behind a takeover, or null when there is none
     * @throws DatabaseException When the insert fails
     */
    protected static function seedSession(
        string $token,
        ?int $userId,
        int $createdAt,
        ?int $expiresAt,
        ?int $impersonatorUserId = null,
    ): void {
        foreach ([$userId, $impersonatorUserId] as $personId) {
            if ($personId !== null) {
                Database::sqlRun(
                    "INSERT IGNORE INTO `hilos_user` (`id`, `name`) VALUES (?, 'Fixture person')",
                    [$personId],
                );
            }
        }
        Database::sqlRun(
            'INSERT INTO `hilos_session` '
            . '(`token`, `user_id`, `impersonator_user_id`, `created_at`, `last_seen_at`, `expires_at`) '
            . 'VALUES (?, ?, ?, ?, ?, ?)',
            [$token, $userId, $impersonatorUserId, $createdAt, $createdAt, $expiresAt],
        );
    }

    /**
     * Names a moment relative to now, in the form a session row stores it.
     *
     * @param int $seconds Seconds before now; a negative count names a moment ahead
     * @return int That moment in epoch milliseconds
     */
    protected static function secondsAgo(int $seconds): int
    {
        return TimeHelper::nowMs() - $seconds * TimeConstants::MS_PER_SECOND;
    }

    /**
     * Reads a session straight from the database, past every in-memory collection.
     *
     * @param string $token Session cookie token
     * @return ?array<string, mixed> Raw session row with its three moments as integers, or null when the token holds none
     * @throws DatabaseException When the query fails
     */
    protected static function sessionRow(string $token): ?array
    {
        Database::sql(
            'SELECT `user_id`, `impersonator_user_id`, `created_at`, `last_seen_at`, `expires_at` '
            . 'FROM `hilos_session` WHERE `token` = ?',
            [$token],
        );

        $row = Database::row();
        if ($row === null) {
            return null;
        }

        $row['created_at'] = (int)$row['created_at'];
        $row['last_seen_at'] = (int)$row['last_seen_at'];
        $row['expires_at'] = $row['expires_at'] === null ? null : (int)$row['expires_at'];

        return $row;
    }

    /**
     * Runs one direction of the stub file of every table these cases use.
     *
     * The drop runs in reverse order: a table whose foreign key holds an earlier one goes first.
     *
     * @param bool $down Run the down (drop) stubs when true, the create stubs when false
     * @throws DatabaseException When a stub statement fails
     */
    private static function runStubs(bool $down): void
    {
        // external-boundary: the neutral element of the name being built - the up file carries no suffix
        $suffix = $down ? '_down' : '';
        foreach ($down ? array_reverse(self::TABLES) : self::TABLES as $table) {
            $stub = dirname(__DIR__, 2) . "/backend/Database/Migration/Stub/create_{$table}{$suffix}.sql";
            Database::sqlRun((string)file_get_contents($stub));
        }
    }
}

/**
 * A framework database context with nothing but the framework's own collections.
 *
 * The carry-over is framework-owned and reads only framework tables, so the smallest honest
 * context for it is {@see HilosDbContext} with no project collections added.
 */
final class HilosSessionTestDbContext extends HilosDbContext
{
}

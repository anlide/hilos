<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Closure;
use DateTimeImmutable;
use Demo\Chat\Database\ChatDbContext;
use Demo\Chat\Hilos;
use Hilos\Constants\EnvConstants;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\ChangeLogPartitions;
use Hilos\Database\ChangeLog\JournalTriggerFiles;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Context\DbContext;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration;
use Hilos\Database\Schema\Schema;
use Hilos\Database\Seed;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\FixtureCleanup;
use mysqli;
use mysqli_sql_exception;
use ReflectionProperty;
use RuntimeException;

/** Owns a disposable primary and journal pair on the existing Chat test server. */
final class ChatDatabasePair
{
    private const string STAND_ROOT_PASSWORD = 'hilos_root_pass';

    private const int DATABASE_ALREADY_ABSENT = 1008;

    private readonly string $primary;

    private readonly string $journal;

    private ?mysqli $control = null;

    private ?DatabaseConnectionConfig $endpoint = null;

    private ?string $rootPassword = null;

    /** @var array<string, true> Schemas successfully created by this pair */
    private array $acquired = [];

    /** @var array<string, array{string, string, string, string}> Exact schema-grant addresses and quoted accounts */
    private array $grants = [];

    private ?DatabaseFixtureScope $scope = null;

    private ?DbContext $previousDb = null;

    /** @var list<array{ReflectionProperty, mixed}> State held while the pair owns its handler */
    private array $handler = [];

    /** @param ?string $primary Disposable schema name, generated when omitted */
    public function __construct(?string $primary = null)
    {
        $this->primary = $primary ?? 'hilos-chat-fixture-' . bin2hex(random_bytes(6));
        $this->journal = ChangeLogDatabase::name($this->primary);
    }

    /** @return string Root password configured for the Chat test stand */
    public static function rootPassword(): string
    {
        $configured = Hilos::$env[EnvConstants::DB_ROOT_PASSWORD]->string();

        return $configured !== '' ? $configured : self::STAND_ROOT_PASSWORD;
    }

    /**
     * Reads stand metadata without using an incoming Database slot or its result cursor.
     *
     * @template T
     * @param DatabaseConnectionConfig $config Exact app endpoint and identity
     * @param Closure(mysqli): T $read Metadata read on the temporary session
     * @return T Result detached from the temporary session
     */
    public static function withAppProbe(DatabaseConnectionConfig $config, Closure $read): mixed
    {
        $probe = new mysqli($config->host, $config->user, $config->password, $config->database, $config->port, $config->socket);
        $result = null;
        FixtureCleanup::run(
            static function () use ($probe, $config, $read, &$result): void {
                $probe->set_charset($config->charset);
                $result = $read($probe);
            },
            $probe->close(...),
        );
        return $result;
    }

    /**
     * @param ?string $rootPassword Password of the stand's schema administrator, or null to resolve the stand default
     * @param bool $applicationUser Whether to use the incoming connection's application account for case work
     */
    public function open(?string $rootPassword = null, bool $applicationUser = false): void
    {
        $rootPassword ??= self::rootPassword();
        $primary = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $journal = ChangeLogDatabase::CONNECTION_INDEX;
        $config = Database::getConnectionConfig($primary);
        $this->previousDb = Hilos::$db;
        $this->scope = new DatabaseFixtureScope($primary, $journal);
        $this->endpoint = $config;
        $this->rootPassword = $rootPassword;
        $account = $applicationUser
            ? self::withAppProbe($config, static fn (mysqli $probe) => $probe->query('SELECT CURRENT_USER()')->fetch_row()[0])
            : null;
        $control = $this->controlConnection();
        if ($account !== null) {
            $separator = strrpos($account, '@');
            if ($separator === false) {
                throw new RuntimeException('The fixture application account must include its host');
            }
            $user = substr($account, 0, $separator);
            $host = substr($account, $separator + 1);
            $account = "'" . $control->real_escape_string($user) . "'@'" . $control->real_escape_string($host) . "'";
        }
        $options = DatabaseConnectionDefaults::createDatabaseCharsetClause();
        foreach ([$primary => $this->primary, $journal => $this->journal] as $index => $database) {
            $identifier = ChangeLogDatabase::identifier($database);
            $control->query('CREATE DATABASE ' . $identifier . ' ' . $options);
            $this->acquired[$database] = true;
            if ($account !== null) {
                $pattern = strtr($database, ['_' => '\\_', '%' => '\\%']);
                if (self::hasSchemaGrant($control, $pattern, $user, $host)) {
                    throw new RuntimeException('A disposable schema already has a direct grant for the fixture account');
                }
                $grant = strtr($identifier, ['_' => '\\_', '%' => '\\%']);
                $this->grants[$database] = [$pattern, $user, $host, $account];
                $control->query('GRANT ALL PRIVILEGES ON ' . $grant . '.* TO ' . $account);
            }
            Database::configure(
                $index, $config->host, $applicationUser ? $config->user : 'root', $applicationUser ? $config->password : $rootPassword, $database,
                $config->port, $config->charset, $config->socket, $config->reconnectAttempts, $config->reconnectDelay,
            );
            Database::connect($index);
        }
        $failures = new ReflectionProperty(Database::class, 'announcementFailures');
        foreach ([new ReflectionProperty(Database::class, 'handlerOpen'), $failures] as $property) {
            $this->handler[] = [$property, $property->getValue()];
        }
        $failures->setValue(null, []);
        Database::handlerStart();
        Database::setJournalReceiptId(null);
        Database::useConnection($primary);
        Hilos::$db = null;
    }

    /**
     * @param bool $seed Whether to load the project's standard test data on the current schema
     * @param ?int $targetIndex Historical schema level to leave open for direct fixture writes
     * @param ?DateTimeImmutable $at First partition month for a historical installation
     */
    public function migrateProject(bool $seed = false, ?int $targetIndex = null, ?DateTimeImmutable $at = null): void
    {
        $path = dirname(__DIR__, 2) . '/backend/Database/Migration';
        Migration::setMigrationListPath($path);
        Migration::setMigrationName('Schema');
        JournalTriggerFiles::setPath($path . '/Triggers');
        Migration::migrateUp($targetIndex);
        ChangeLogPartitions::ensure($at);
        if ($targetIndex !== null) {
            return;
        }
        if ($seed) {
            $property = new ReflectionProperty(Seed::class, 'seedPath');
            $oldPath = $property->getValue();
            TriggerFixtureState::cleanUp(
                static function () use ($path): void {
                    Seed::setSeedPath($path . '/Seed');
                    Seed::apply();
                },
                static fn () => $property->setValue(null, $oldPath),
            );
        }
        $this->mountProject();
    }

    /** Completes a historical rollout in Chat startup order under its migration claim. */
    public function upgradeProject(): void
    {
        Migration::migrateUp(afterRollout: function (): void {
            ChangeLogPartitions::ensureUnderClaim();
            $this->mountProject();
            JournalTriggerInstaller::apply();
        });
    }

    /**
     * Restores the process once and retries only outstanding physical releases on later calls.
     *
     * @param bool $baselineRestored Whether server state shared with the incoming pair was restored
     */
    public function close(bool $baselineRestored = true): void
    {
        $steps = [];
        if ($this->handler !== []) {
            $steps[] = static function (): void {
                $owed = Database::handlerEnd();
                if ($owed !== []) {
                    throw $owed[0];
                }
            };
        }
        foreach ($this->grants as $database => [$pattern, $user, $host, $account]) {
            $steps[] = function () use ($database, $pattern, $user, $host, $account): void {
                $control = $this->controlConnection();
                if (self::hasSchemaGrant($control, $pattern, $user, $host)) {
                    $identifier = strtr(ChangeLogDatabase::identifier($database), ['_' => '\\_', '%' => '\\%']);
                    $control->query('REVOKE ALL PRIVILEGES ON ' . $identifier . '.* FROM ' . $account);
                }
                unset($this->grants[$database]);
            };
        }
        foreach (array_reverse(array_keys($this->acquired)) as $database) {
            $steps[] = function () use ($database): void {
                try {
                    $this->controlConnection()->query('DROP DATABASE ' . ChangeLogDatabase::identifier($database));
                } catch (mysqli_sql_exception $failure) {
                    if ($failure->getCode() === self::DATABASE_ALREADY_ABSENT) {
                        unset($this->acquired[$database]);
                    }
                    throw $failure;
                }
                unset($this->acquired[$database]);
            };
        }
        $steps[] = function (): void {
            $control = $this->control;
            $this->control = null;
            $control?->close();
        };
        if ($this->scope !== null) {
            $scope = $this->scope;
            $steps[] = function (): void {
                Hilos::$db = $this->previousDb;
                $handler = $this->handler;
                $this->handler = [];
                foreach ($handler as [$property, $value]) {
                    $property->setValue(null, $value);
                }
            };
            $steps[] = static fn () => $scope->restore($baselineRestored);
            if (!$baselineRestored) {
                $steps[] = static fn () => Database::close(DatabaseConnectionDefaults::PRIMARY_INDEX);
                $steps[] = static fn () => Database::close(ChangeLogDatabase::CONNECTION_INDEX);
            }
        }
        $this->scope = null;
        FixtureCleanup::run(...$steps);
    }

    /** Mounts the current schema and its readers on the disposable pair. */
    private function mountProject(): void
    {
        Schema::initialize(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Hilos::$db = new ChatDbContext();
        Hilos::$db->configure();
    }

    /** @return mysqli Control session to the same test server, including on a later close */
    private function controlConnection(): mysqli
    {
        if ($this->control === null) {
            $config = $this->endpoint;
            $this->control = new mysqli($config->host, 'root', $this->rootPassword, '', $config->port, $config->socket);
            $this->control->set_charset(DatabaseConnectionDefaults::CHARSET);
        }
        return $this->control;
    }

    /**
     * @param mysqli $control DBA session for the disposable schema
     * @param string $pattern Exact schema grant pattern
     * @param string $user Actual account name
     * @param string $host Actual MariaDB account host
     * @return bool Whether a direct row exists for this schema and account
     */
    private static function hasSchemaGrant(mysqli $control, string $pattern, string $user, string $host): bool
    {
        return $control->execute_query('SELECT 1 FROM mysql.db WHERE BINARY Db = ? AND User = ? AND Host = ?',
            [$pattern, $user, $host])->num_rows > 0;
    }
}

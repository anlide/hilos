<?php

declare(strict_types=1);

namespace Hilos\Tests\Fixtures\Mcp;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Core\Browser\Context\BrowserContext;
use Hilos\Core\Execution\ExecutionContext;
use Hilos\Core\Execution\ExecutionFrame;
use Hilos\Core\Source\Interest\SourceConsumer;
use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\TruthSource\OwnershipDeclaration;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalReceiptData;
use Hilos\Database\ChangeLog\JournalReceiptScope;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Schema\JournalColumnMode;
use Hilos\Database\Schema\JournalColumnPlacement;
use Hilos\Database\Schema\Schema;
use Hilos\Hilos;
use Hilos\Tests\Fixtures\FixtureCleanup;
use Hilos\Tests\Integration\FrameworkRollbackIntegrationTestCase;
use ReflectionProperty;

/**
 * One journaled record, its owning agent and two people, stood for a single rolled back case.
 *
 * The journal, the record's table and its service triggers stand outside the rollback scope; the
 * people and the record are written inside it. The person and the role come from here and never from
 * an operation's arguments; a guest is the absence of a person. Who is an administrator is answered by
 * the framework's own lookup over those people's rows.
 */
abstract class McpWriteFixtureEnvironment extends FrameworkRollbackIntegrationTestCase
{
    /** Signed-in person without the administrator right */
    protected const int USER_ID = 7;

    /** Signed-in administrator */
    protected const int ADMIN_USER_ID = 8;

    /** Label the record is created with */
    protected const string INITIAL_LABEL = 'Initial label';

    /** Receipt action of the preparing write; no operation of the catalog creates a record */
    private const string CREATE_ACTION = 'fixture-create';

    private const string CREATE_TABLE = 'CREATE TABLE `' . McpWriteFixtureRecordEntity::_table . '` ('
        . '`id` INT NOT NULL AUTO_INCREMENT, `label` VARCHAR(80) NOT NULL, PRIMARY KEY (`id`)) '
        . DatabaseConnectionDefaults::DDL_TABLE_SUFFIX;

    /** Executor of every fixture operation; it owns the record's table while the case stands */
    protected McpWriteFixtureAgent $agent;

    /** Id of the record this case started with */
    protected int $recordId;

    /** @var ?class-string<Hilos> Facade bound before the case, or null while it is still bound */
    private ?string $previousApp = null;

    /** Browser context the case found, null when there was none */
    private ?BrowserContext $previousBrowser = null;

    /** Whether this environment's own browser context is mounted */
    private bool $browserMounted = false;

    /** Whether the parent's connection came up, so this environment's own SQL may run */
    private bool $databaseReady = false;

    /** Adds the journal, the record's table, the test project, its agent and the rights lookup to the parent's schema and context. */
    protected function prepareIntegrationEnvironment(): void
    {
        parent::prepareIntegrationEnvironment();
        $this->databaseReady = true;

        $primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        Database::configure(
            ChangeLogDatabase::CONNECTION_INDEX,
            $primary->host,
            $primary->user,
            $primary->password,
            ChangeLogDatabase::configuredName(),
            $primary->port,
            $primary->charset,
        );
        Database::sqlRun(str_replace(
            JournalTriggerRenderer::DATABASE_TOKEN,
            ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName()),
            (string)file_get_contents(dirname(__DIR__, 3) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));
        Database::sqlRun(self::CREATE_TABLE);
        self::installServiceTriggers();
        Schema::reset();
        Schema::initialize();

        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, McpWriteFixtureHilos::class);
        Hilos::$db = new McpWriteFixtureDb();
        Hilos::$db->configure();
        $this->agent = new McpWriteFixtureAgent();
        OwnershipDeclaration::claimAll($this->agent);

        $browser = new class extends BrowserContext {
        };
        $browser->bindHilosFacade(McpWriteFixtureHilos::class);
        $this->previousBrowser = Hilos::$browser;
        Hilos::$browser = $browser;
        $this->browserMounted = true;
    }

    /**
     * Requires the rolled back record to be gone while its table still stands, then takes down what
     * prepare stood; every step runs after a failed one, and after a partial preparation too.
     */
    protected function releaseIntegrationEnvironment(): void
    {
        FixtureCleanup::run(
            $this->requireRecordRolledBack(...),
            $this->dropTables(...),
            $this->restoreBrowser(...),
            $this->releaseAgent(...),
            $this->restoreApp(...),
            parent::releaseIntegrationEnvironment(...),
        );
    }

    /** Writes the two people, then has the agent create the record under its own frame and receipt. */
    protected function setUpInTransaction(): void
    {
        Database::sqlRun(
            "INSERT INTO hilos_user (id, name, admin) VALUES (?, 'Person', 0), (?, 'Administrator', 1)",
            [self::USER_ID, self::ADMIN_USER_ID],
        );
        $this->recordId = $this->asAgent(fn (): int => JournalReceiptScope::run(
            JournalReceiptData::agent(self::CREATE_ACTION, $this->agent->getId()),
            fn (): int => $this->agent->create(self::INITIAL_LABEL),
        ));
    }

    /**
     * @template T
     * @param callable(): T $work Work performed as the executor
     * @return T Its result
     */
    protected function asAgent(callable $work): mixed
    {
        return ExecutionContext::run(new ExecutionFrame(agentId: $this->agent->getId()), $work);
    }

    /**
     * Reads the stored record past the ORM under test.
     *
     * @param int $id Record to look for
     * @return list<array{id: int, label: string}> The row, or an empty list when there is none
     */
    protected function storedRecord(int $id): array
    {
        return array_map(
            static fn (array $row): array => ['id' => (int)$row['id'], 'label' => $row['label']],
            Database::sql('SELECT id, label FROM ' . McpWriteFixtureRecordEntity::_table . ' WHERE id = ?', [$id])->rows(),
        );
    }

    /**
     * What the release judges the rollback by; a lifecycle test overrides it to see the same answer.
     *
     * @return list<array{id: int, label: string}> This run's record after the rollback and before its table is dropped
     */
    protected function recordAfterRollback(): array
    {
        return $this->storedRecord($this->recordId);
    }

    /** Installs the journal's three triggers on the record's table with the placements written out by hand. */
    private static function installServiceTriggers(): void
    {
        $primaryIndex = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $schema = LiveSchemaReader::read($primaryIndex)[McpWriteFixtureRecordEntity::_table];
        $placements = [
            McpWriteFixtureRecordEntity::id => new JournalColumnPlacement(JournalColumnMode::RECORD_KEY),
            McpWriteFixtureRecordEntity::label => new JournalColumnPlacement(JournalColumnMode::VALUE),
        ];
        foreach (JournalTriggerRenderer::render($schema, $placements, JournalTriggerColumnTypes::read($primaryIndex), 1) as $trigger) {
            Database::sqlRun($trigger->sql(ChangeLogDatabase::configuredName()));
        }
    }

    /** Skipped when the preparation ended before there was a record to lose. */
    private function requireRecordRolledBack(): void
    {
        if (!isset($this->recordId)) {
            return;
        }

        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        self::assertSame([], $this->recordAfterRollback(), 'The record outlived the rollback of its case');
    }

    /** Drops the record's table with its triggers, then the journal tables in the order their keys allow. */
    private function dropTables(): void
    {
        if (!$this->databaseReady) {
            return;
        }

        $this->databaseReady = false;
        Database::useConnection(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $journal = ChangeLogDatabase::identifier(ChangeLogDatabase::configuredName());
        $steps = [static fn () => Database::sqlRun('DROP TABLE IF EXISTS `' . McpWriteFixtureRecordEntity::_table . '`')];
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            $steps[] = static fn () => Database::sqlRun("DROP TABLE IF EXISTS {$journal}.`{$table}`");
        }
        FixtureCleanup::run(...$steps);
    }

    /** Mounts the browser context the case found. */
    private function restoreBrowser(): void
    {
        if (!$this->browserMounted) {
            return;
        }

        Hilos::$browser = $this->previousBrowser;
        $this->previousBrowser = null;
        $this->browserMounted = false;
    }

    /** Takes back the agent's claim and its reader interest. */
    private function releaseAgent(): void
    {
        if (!isset($this->agent)) {
            return;
        }

        TruthSourceRegistry::unregisterAgent($this->agent->getId());
        SourceInterestRegistry::releaseConsumer(SourceConsumer::agent($this->agent->getId()));
    }

    /** Binds the facade the case found. */
    private function restoreApp(): void
    {
        if ($this->previousApp === null) {
            return;
        }

        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        $this->previousApp = null;
    }
}

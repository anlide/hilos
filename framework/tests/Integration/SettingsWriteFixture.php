<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Backup\Anonymization\LiveSchemaReader;
use Hilos\Backup\Anonymization\PiiRegistry;
use Hilos\Core\Feature\HilosFeature;
use Hilos\Core\Table\Context\TableContext;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\ChangeLog\JournalTriggerColumnTypes;
use Hilos\Database\ChangeLog\JournalTriggerRenderer;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Entity\Item\Setting;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Database\Schema\JournalColumnPolicy;
use Hilos\Database\Settings\SettingsAccessor;
use Hilos\Database\Settings\SettingsCatalogStub;
use Hilos\Hilos;
use Hilos\Tables\Settings\HilosSettingsTable;
use ReflectionProperty;

/**
 * What a case needs to write settings through the real settings library: the stub catalog, the
 * settings table, and the change journal with its triggers on `hilos_setting`.
 *
 * The case keeps the rest: its base and lifecycle, the `hilos_setting` table, the router, the
 * database context and the subscribers of the source bus.
 */
final class SettingsWriteFixture
{
    private readonly ?SettingsAccessor $previousSetting;

    private readonly ?TableContext $previousTable;

    private ?string $previousApp = null;

    private ?string $journal = null;

    /** Remembers the facades the fixture replaces; built before anything of the case is set up. */
    public function __construct()
    {
        $this->previousSetting = Hilos::$setting;
        $this->previousTable = Hilos::$table;
    }

    /**
     * Creates the journal over the existing `hilos_setting` table and binds the catalog and the settings table.
     *
     * The database context is mounted before: the triggers read from it which columns hold personal data.
     */
    public function mount(): void
    {
        $journalName = ChangeLogDatabase::configuredName();
        $this->journal = ChangeLogDatabase::identifier($journalName);
        Database::sqlRun(str_replace(
            JournalTriggerRenderer::DATABASE_TOKEN,
            $this->journal,
            (string)file_get_contents(dirname(__DIR__, 2) . '/backend/Database/Migration/Stub/create_hilos_change_log.sql'),
        ));
        $primaryIndex = DatabaseConnectionDefaults::PRIMARY_INDEX;
        $schema = LiveSchemaReader::read($primaryIndex)[Setting::_table];
        foreach (JournalTriggerRenderer::render(
            $schema,
            JournalColumnPolicy::forTable(Setting::class, $schema, PiiRegistry::collect()),
            JournalTriggerColumnTypes::read($primaryIndex),
            1,
        ) as $trigger) {
            Database::sqlRun($trigger->sql($journalName));
        }

        Hilos::$setting = new SettingsAccessor(SettingsCatalogStub::class);
        Hilos::$table = new class extends TableContext {
            public function configure(): void
            {
                $this->register(HilosSettingsTable::TABLE, new HilosSettingsTable());
            }
        };
        Hilos::$table->configure();
    }

    /** Mounts the real journal receipt collection for cases with the journal connection enabled. */
    public function enableJournalReceipts(): void
    {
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
        $this->previousApp = Hilos::appClass();
        new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, SettingsWriteJournalHilos::class);
        $context = Hilos::$db::class;
        Hilos::$db = new $context();
        Hilos::$db->configure();
    }

    /** Drops the journal tables; the triggers go with `hilos_setting`, which the case drops. */
    public function dropJournal(): void
    {
        if ($this->journal === null) {
            return;
        }
        foreach (array_reverse(FrameworkSchemaCatalog::CHANGE_LOG_TABLES) as $table) {
            Database::sqlRun("DROP TABLE IF EXISTS {$this->journal}.`{$table}`");
        }
    }

    /** Puts back the facades that stood when the fixture was built. */
    public function restoreFacades(): void
    {
        if ($this->previousApp !== null) {
            new ReflectionProperty(Hilos::class, 'appClass')->setValue(null, $this->previousApp);
        }
        Hilos::$setting = $this->previousSetting;
        Hilos::$table = $this->previousTable;
    }
}

/** Declares the journal feature so the framework mounts its production collections. */
abstract class SettingsWriteJournalHilos extends Hilos
{
    protected const array FEATURES = [HilosFeature::CHANGE_LOG];
}

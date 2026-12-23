<?php

declare(strict_types=1);

namespace Hilos\Tests\Integration;

use Hilos\Core\Source\Interest\SourceInterestRegistry;
use Hilos\Core\Source\SourceChange;
use Hilos\Core\TruthSource\TruthSourceRegistry;
use Hilos\Database\ChangeLog\ChangeLogDatabase;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionConfig;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\Migration\FrameworkSchemaCatalog;
use Hilos\Hilos;
use Hilos\Testing\IntegrationTest;
use Hilos\Tests\Fixtures\DatabaseFixtureScope;
use Hilos\Tests\Fixtures\IsolatedCaseRun;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureEnvironment;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureRecordEntity;
use Hilos\Tests\Fixtures\Mcp\McpWriteFixtureRecords;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Runs the write fixture's cases one after another and watches what each leaves to the next. */
final class McpWriteFixtureLifecycleIntegrationTest extends TestCase
{
    public function testEveryRunStartsWithItsOwnRecordAndLeavesNothingBehindEvenAfterAnError(): void
    {
        $previousApp = Hilos::appClass();
        $previousBrowser = Hilos::$browser;

        foreach ([false, true, false] as $run => $refuses) {
            $case = new McpWriteFixtureLifecycleCase('exercise');
            $case->refuses = $refuses;
            $result = IsolatedCaseRun::run($case);
            $about = "Run {$run}: " . IsolatedCaseRun::messages($result);

            self::assertSame(1, $result->numberOfTestsRun(), $about);
            self::assertSame(0, $result->numberOfTestFailedEvents(), $about);
            self::assertSame($refuses ? 1 : 0, $result->numberOfTestErroredEvents(), $about);
            if ($refuses) {
                self::assertStringContainsString('primary exception', $about);
            }

            self::assertNotNull($case->ownRecordId, $about);
            self::assertSame([$case->ownRecordId], $case->idsInBody, $about);
            self::assertSame(McpWriteFixtureLifecycleCase::TABLES, $case->tablesInBody, $about);
            self::assertSame([], $case->rowsAfterRollback, $about);

            self::assertSame($previousApp, Hilos::appClass(), $about);
            self::assertSame($previousBrowser, Hilos::$browser, $about);
            self::assertFalse(TruthSourceRegistry::hasTruthSource(McpWriteFixtureRecords::COLLECTION_KEY), $about);
            self::assertSame([], SourceInterestRegistry::consumersOf(SourceChange::KIND_DB, McpWriteFixtureRecords::COLLECTION_KEY), $about);
        }

        $primary = $case->primary;
        self::assertNotNull($primary);
        DatabaseFixtureScope::run(static function () use ($primary): void {
            Database::configure(
                DatabaseConnectionDefaults::PRIMARY_INDEX,
                $primary->host,
                $primary->user,
                $primary->password,
                $primary->database,
                $primary->port,
                $primary->charset,
            );
            Database::connect(DatabaseConnectionDefaults::PRIMARY_INDEX);
            self::assertSame([], McpWriteFixtureLifecycleCase::standingTables());
        });
    }
}

/** One run of the fixture that keeps what it saw for the enclosing test. */
#[IntegrationTest]
final class McpWriteFixtureLifecycleCase extends McpWriteFixtureEnvironment
{
    /** Every table the fixture stands beside the ones of its parent */
    public const array TABLES = [McpWriteFixtureRecordEntity::_table, ...FrameworkSchemaCatalog::CHANGE_LOG_TABLES];

    /** Whether the body ends with an error after the record was created */
    public bool $refuses = false;

    /** Record this run was given */
    public ?int $ownRecordId = null;

    /** @var ?list<int> Every id the record's table held when the body began */
    public ?array $idsInBody = null;

    /** @var ?list<string> Fixture tables found while the body ran */
    public ?array $tablesInBody = null;

    /** @var ?list<array{id: int, label: string}> Answer the release judged the rollback by */
    public ?array $rowsAfterRollback = null;

    /** Primary connection of the run, for a look at the database after the last one */
    public ?DatabaseConnectionConfig $primary = null;

    /** @return list<string> Fixture tables that stand in the primary or the journal database, in TABLES order */
    public static function standingTables(): array
    {
        $standing = [];
        foreach ([
            Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX)->database,
            ChangeLogDatabase::configuredName(),
        ] as $database) {
            foreach (Database::sql('SHOW TABLES FROM ' . ChangeLogDatabase::identifier($database))->rows() as $row) {
                $standing[] = current($row);
            }
        }

        return array_values(array_intersect(self::TABLES, $standing));
    }

    /** Runner-invoked body, deliberately named without the test prefix to avoid suite discovery. */
    public function exercise(): void
    {
        $this->ownRecordId = $this->recordId;
        $this->primary = Database::getConnectionConfig(DatabaseConnectionDefaults::PRIMARY_INDEX);
        $this->idsInBody = array_map(
            intval(...),
            array_column(Database::sql('SELECT id FROM ' . McpWriteFixtureRecordEntity::_table . ' ORDER BY id')->rows(), 'id'),
        );
        $this->tablesInBody = self::standingTables();
        self::assertSame([$this->recordId], $this->idsInBody);
        if ($this->refuses) {
            throw new RuntimeException('primary exception');
        }
    }

    /** @return list<array{id: int, label: string}> The environment's own answer, kept for the enclosing test */
    protected function recordAfterRollback(): array
    {
        return $this->rowsAfterRollback = parent::recordAfterRollback();
    }
}

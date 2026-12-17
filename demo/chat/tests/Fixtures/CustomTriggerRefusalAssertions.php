<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Fixtures;

use Hilos\Database\ChangeLog\JournalTriggerGenerator;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Database;
use Hilos\Database\DatabaseConnectionDefaults;
use Hilos\Database\DatabaseException;
use Hilos\Tests\Fixtures\FixtureCleanup;
use PHPUnit\Framework\Assert;

/** Shared MariaDB preflight refusal assertions for invalid custom trigger files across full and lightweight schemas. */
final class CustomTriggerRefusalAssertions
{
    /**
     * Rejects an invalid custom trigger file before repairing a missing service trigger or running any DDL.
     *
     * @param string $triggerDirectory Isolated per-case trigger file directory
     * @param string $firstPlanTriggerName First generated service trigger name to drop before preflight
     * @param string $filename Invalid trigger filename
     * @param string $content Trigger file content without trailing newline
     * @param string $reason Expected reason in the refusal
     * @param ?string $clientCharset Client character set for a file containing multibyte characters
     * @param ?string $sqlMode Primary session mode for a mode-dependent refusal
     * @param bool $checkPlan Whether to compare the exact journal refusal with generation
     */
    public static function assertInvalidCustomFileRefusesBeforeAnyDdl(
        string $triggerDirectory,
        string $firstPlanTriggerName,
        string $filename,
        string $content,
        string $reason,
        ?string $clientCharset = null,
        ?string $sqlMode = null,
        bool $checkPlan = false,
    ): void {
        JournalTriggerInstaller::apply();
        Database::sql(
            'DROP TRIGGER `' . $firstPlanTriggerName . '`',
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        );
        LightweightTriggerRefusalFixture::writeRawCustomFile($triggerDirectory, $filename, $content . "\n");
        $catalog = LightweightTriggerRefusalFixture::catalog();
        $before = LightweightTriggerRefusalFixture::ddlCounts();
        $originalCharset = Database::sql(
            'SELECT @@SESSION.character_set_client AS charset',
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->field('charset');
        $originalMode = Database::sql(
            'SELECT @@SESSION.sql_mode AS mode',
            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
        )->field('mode');

        FixtureCleanup::run(
            static function () use ($clientCharset, $sqlMode, $filename, $reason, $checkPlan): void {
                try {
                    if ($clientCharset !== null) {
                        Database::sql(
                            'SET SESSION character_set_client = ?',
                            [$clientCharset],
                            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                        );
                    }
                    if ($sqlMode !== null) {
                        Database::sql(
                            'SET SESSION sql_mode = ?',
                            [$sqlMode],
                            index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                        );
                    }
                    JournalTriggerInstaller::apply();
                    Assert::fail('An invalid custom file must refuse before the first DROP or CREATE');
                } catch (DatabaseException $e) {
                    Assert::assertStringStartsWith('Trigger preflight failed: ', $e->getMessage());
                    Assert::assertStringContainsString($filename . ': ', $e->getMessage());
                    Assert::assertStringContainsString($reason, $e->getMessage());
                    if ($checkPlan) {
                        Assert::assertSame(
                            "Trigger preflight failed: Custom trigger writes refused: {$filename}: {$reason}",
                            $e->getMessage(),
                        );
                    }
                }
            },
            static function () use ($clientCharset, $originalCharset): void {
                if ($clientCharset !== null) {
                    Database::sql(
                        'SET SESSION character_set_client = ?',
                        [$originalCharset],
                        tryReconnect: false,
                        index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                    );
                }
            },
            static function () use ($sqlMode, $originalMode): void {
                if ($sqlMode !== null) {
                    Database::sql(
                        'SET SESSION sql_mode = ?',
                        [$originalMode],
                        tryReconnect: false,
                        index: DatabaseConnectionDefaults::PRIMARY_INDEX,
                    );
                }
            },
        );
        Assert::assertSame($before, LightweightTriggerRefusalFixture::ddlCounts());
        Assert::assertSame($catalog, LightweightTriggerRefusalFixture::catalog());

        if ($checkPlan) {
            try {
                JournalTriggerGenerator::plan();
                Assert::fail("Expected custom trigger generation refusal: {$filename}: {$reason}");
            } catch (DatabaseException $e) {
                Assert::assertSame("Custom trigger writes refused: {$filename}: {$reason}", $e->getMessage());
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Constants\ChatEventType;
use Demo\Chat\Hilos;
use Hilos\Database\Database;
use Hilos\Database\Migration;
use Hilos\Database\Schema\Schema;

/** DDL stays outside rollback scopes; the migration level and every pre-existing moment are restored in finally. */
final class EventTimestampMigrationTest extends ChatMigrationTestCase
{
    private const int MIGRATION_INDEX = 142;
    private const int BEFORE_MIGRATION = 141;
    private const int LEGACY_MOMENT_MS = 1767323045000;
    private const string LEGACY_MOMENT = '2026-01-02 03:04:05';

    /** A populated legacy row survives UP, DOWN and a repeated UP with the same UTC instant. */
    public function testPopulatedUpgradeDownAndRepeatedUpgrade(): void
    {
        $latestIndex = Migration::getCurrentIndex();
        self::assertGreaterThanOrEqual(self::MIGRATION_INDEX, $latestIndex);
        self::assertSame($latestIndex - self::BEFORE_MIGRATION, Migration::migrateDown(self::BEFORE_MIGRATION));
        Database::sql('INSERT INTO `event` (`type`, `timestamp`) VALUES (?, ?)',
            [ChatEventType::CHAT_STARTED->value, self::LEGACY_MOMENT]);
        $eventId = Database::lastInsertId();

        self::assertSame(1, Migration::migrateUp(self::MIGRATION_INDEX));
        self::assertSame(self::LEGACY_MOMENT_MS, (int)Database::sql(
            'SELECT `timestamp` FROM `event` WHERE `id` = ?', [$eventId],
        )->field('timestamp'));

        self::assertSame(1, Migration::migrateDown(self::BEFORE_MIGRATION));
        self::assertSame(self::LEGACY_MOMENT, Database::sql(
            'SELECT `timestamp` FROM `event` WHERE `id` = ?', [$eventId],
        )->field('timestamp'));
        self::assertSame(1, Migration::migrateUp(self::MIGRATION_INDEX));
        self::assertSame(self::LEGACY_MOMENT_MS, (int)Database::sql(
            'SELECT `timestamp` FROM `event` WHERE `id` = ?', [$eventId],
        )->field('timestamp'));
    }
}

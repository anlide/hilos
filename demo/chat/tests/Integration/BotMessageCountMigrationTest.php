<?php

declare(strict_types=1);

namespace Demo\Chat\Tests\Integration;

use Demo\Chat\Constants\ChatEventType;
use Hilos\Database\ChangeLog\JournalTriggerInstaller;
use Hilos\Database\Database;
use Hilos\Database\Migration;

/** A populated chat upgrades and rolls back in its own database pair. */
final class BotMessageCountMigrationTest extends ChatMigrationTestCase
{
    private const int BEFORE_MIGRATION = 182;
    private const int MIGRATION_INDEX = 183;

    /** Counts bot authors independently, including after an interrupted upgrade. */
    public function testUpgradeCountsEachBotsHistoryAndCanRepeatAfterDown(): void
    {
        JournalTriggerInstaller::apply();
        $latest = Migration::getCurrentIndex();
        self::assertSame($latest - self::BEFORE_MIGRATION, Migration::migrateDown(self::BEFORE_MIGRATION));
        self::assertSame(['hilos_cl_bot_after_insert'], array_column(Database::sql(
            'SELECT TRIGGER_NAME FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN'
            . " ('chat_bot_message_count', 'chat_bot_message_count_reset',"
            . " 'hilos_cl_bot_after_insert', 'hilos_cl_bot_after_update', 'hilos_cl_bot_after_delete')",
        )->rows(), 'TRIGGER_NAME'));

        $botIds = [];
        foreach (['First author', 'Second author', 'Silent bot'] as $name) {
            Database::sql('INSERT INTO `bot` (`name`) VALUES (?)', [$name]);
            $botIds[] = Database::lastInsertId();
        }
        Database::sql("INSERT INTO `hilos_user` (`name`) VALUES ('Human author')");
        $userId = Database::lastInsertId();
        foreach ([$botIds[0], $botIds[1], $botIds[0], null] as $author) {
            Database::sql('INSERT INTO `event` (`type`, `timestamp`) VALUES (?, 0)', [ChatEventType::MESSAGE_SENT->value]);
            Database::sql('INSERT INTO `event_message` (`event_id`, `author_user_id`, `author_bot_id`, `message`) VALUES (?, ?, ?, ?)',
                [Database::lastInsertId(), $author === null ? $userId : null, $author, 'Historical message']);
        }

        self::assertSame(1, Migration::migrateUp(self::MIGRATION_INDEX));
        $this->assertCounts($botIds);
        self::assertSame(1, Migration::migrateDown(self::BEFORE_MIGRATION));
        self::assertSame([], Database::sql("SHOW COLUMNS FROM `bot` LIKE 'message_count'")->rows());

        // Resume an interrupted UP whose DDL already committed and whose counts need replacing.
        Database::sql('ALTER TABLE `bot` ADD COLUMN `message_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `priority`');
        Database::sql('UPDATE `bot` SET `message_count` = 7');
        self::assertSame(1, Migration::migrateUp(self::MIGRATION_INDEX));
        $this->assertCounts($botIds);
    }

    /** @param list<int> $botIds Authors followed by the bot with no history, in insertion order */
    private function assertCounts(array $botIds): void
    {
        $rows = Database::sql('SELECT `message_count` FROM `bot` WHERE `id` IN (?, ?, ?) ORDER BY `id`', $botIds)->rows();
        self::assertSame([2, 1, 0], array_map('intval', array_column($rows, 'message_count')));
    }
}

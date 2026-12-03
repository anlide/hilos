ALTER TABLE `bot`
    ADD COLUMN IF NOT EXISTS `message_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `priority`;

UPDATE `bot`
LEFT JOIN (
    SELECT `author_bot_id`, COUNT(*) AS `total`
    FROM `event_message`
    WHERE `author_bot_id` IS NOT NULL
    GROUP BY `author_bot_id`
) AS `messages` ON `messages`.`author_bot_id` = `bot`.`id`
SET `bot`.`message_count` = COALESCE(`messages`.`total`, 0);

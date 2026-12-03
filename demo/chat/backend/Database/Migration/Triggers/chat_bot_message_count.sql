-- valid from migration #183
-- writes bot: message_count
CREATE TRIGGER `chat_bot_message_count` AFTER INSERT ON `event_message`
FOR EACH ROW BEGIN
    UPDATE `bot` SET `message_count` = `message_count` + 1 WHERE `id` = NEW.`author_bot_id`;
END;

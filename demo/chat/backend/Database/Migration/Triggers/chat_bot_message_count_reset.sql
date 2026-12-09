-- valid from migration #183
-- writes bot: message_count
CREATE TRIGGER `chat_bot_message_count_reset` AFTER INSERT ON `event`
FOR EACH ROW BEGIN
    IF NEW.`type` = 'chat_cleared' THEN
        UPDATE `bot` SET `message_count` = 0 WHERE `message_count` <> 0;
    END IF;
END;

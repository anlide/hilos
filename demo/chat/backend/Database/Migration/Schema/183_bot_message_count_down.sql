DROP TRIGGER IF EXISTS `chat_bot_message_count`;
DROP TRIGGER IF EXISTS `chat_bot_message_count_reset`;
DROP TRIGGER IF EXISTS `hilos_cl_bot_after_update`;
DROP TRIGGER IF EXISTS `hilos_cl_bot_after_delete`;

ALTER TABLE `bot` DROP COLUMN IF EXISTS `message_count`;

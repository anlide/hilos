ALTER TABLE `hilos_user` ADD COLUMN `language_id` INT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `locale_id` INT UNSIGNED NULL DEFAULT NULL, ADD KEY `idx_user_language` (`language_id`);

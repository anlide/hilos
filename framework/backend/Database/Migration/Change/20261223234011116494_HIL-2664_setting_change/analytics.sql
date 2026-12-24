CREATE TABLE `hilos_analytics_setting_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `change_key` BINARY(16) NOT NULL,
    `setting_key` VARCHAR(100) NOT NULL,
    `operation` VARCHAR(16) NOT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_setting_change_key` (`change_key`),
    KEY `idx_ha_setting_change_setting_ts` (`setting_key`, `changed_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE `hilos_analytics_page_view` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `page_key` BINARY(16) NOT NULL,
    `view_no` INT UNSIGNED NOT NULL,
    `page_opening_key` BINARY(16) NOT NULL,
    `page_view_kind` VARCHAR(16) NOT NULL,
    `page_params_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_page_view_source` (`page_key`, `view_no`),
    KEY `idx_ha_page_view_opening` (`page_opening_key`),
    KEY `idx_ha_page_view_params` (`page_params_id`),
    CONSTRAINT `fk_ha_page_view_params` FOREIGN KEY (`page_params_id`) REFERENCES `hilos_analytics_page_params` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

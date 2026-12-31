ALTER TABLE `hilos_analytics_visit_snapshot`
    ADD COLUMN `user_trace_count` BIGINT UNSIGNED NULL DEFAULT NULL;

CREATE TABLE `hilos_analytics_visit_user_trace` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_user_trace` (`snapshot_id`, `user_id`),
    CONSTRAINT `fk_ha_visit_user_trace_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

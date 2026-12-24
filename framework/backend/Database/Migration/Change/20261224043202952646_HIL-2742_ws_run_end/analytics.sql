ALTER TABLE `hilos_analytics_ws_connection`
    ADD COLUMN `node_id` VARCHAR(64) DEFAULT NULL AFTER `closed_ts`,
    ADD COLUMN `run_key` BINARY(16) DEFAULT NULL AFTER `node_id`,
    ADD COLUMN `last_present_ts` BIGINT DEFAULT NULL AFTER `run_key`,
    ADD KEY `idx_ha_ws_run` (`node_id`, `run_key`);
CREATE TABLE `hilos_analytics_ws_run_end` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `node_id` VARCHAR(64) NOT NULL,
    `run_key` BINARY(16) NOT NULL,
    `ended_by_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_ws_run_end` (`node_id`, `run_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

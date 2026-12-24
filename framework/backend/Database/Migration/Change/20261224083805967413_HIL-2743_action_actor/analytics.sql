CREATE TABLE `hilos_analytics_user_action_actor` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `action_key` BINARY(16) NOT NULL,
    `actor_kind` VARCHAR(16) NOT NULL,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_user_action_actor_key` (`action_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE `hilos_analytics_user_action`
    ADD COLUMN `page_key` BINARY(16) DEFAULT NULL,
    ADD KEY `idx_ha_user_action_page_key` (`page_key`, `ws_connection_id`);

ALTER TABLE `hilos_analytics_person_event`
    ADD COLUMN `action_key` BINARY(16) DEFAULT NULL,
    ADD UNIQUE KEY `uk_ha_person_event_action_key` (`action_key`);

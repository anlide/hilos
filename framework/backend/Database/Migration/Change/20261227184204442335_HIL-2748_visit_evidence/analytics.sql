ALTER TABLE `hilos_analytics_visit_head`
    ADD COLUMN `restore_attempt_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    ADD COLUMN `restore_freeze_id` TEXT NULL;

ALTER TABLE `hilos_analytics_visit_anchor`
    ADD COLUMN `started_ts` BIGINT NULL DEFAULT NULL,
    ADD COLUMN `last_present_ts` BIGINT NULL DEFAULT NULL;

CREATE TABLE `hilos_analytics_visit_hold` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `visit_no` BIGINT UNSIGNED NOT NULL,
    `participant_kind` VARCHAR(24) NOT NULL,
    `user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `connection_id` BIGINT UNSIGNED NULL DEFAULT NULL,
    `started_ts` BIGINT NULL DEFAULT NULL,
    `last_present_ts` BIGINT NULL DEFAULT NULL,
    `source_key` VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_ha_visit_hold_snapshot` (`snapshot_id`, `id`),
    KEY `idx_ha_visit_hold_number` (`visit_no`, `snapshot_id`),
    CONSTRAINT `fk_ha_visit_hold_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261227184204442335_HIL-2748_visit_evidence","unit":"analytics","upSha256":"d232408397581d32cd4f23fa561c4bae7b9d72ce01abcb885517cb30dba63cd7","downSha256":"c55429dab963868cc7078011bd3d4b15361a334a3463e263e841134b362f2276"}],"upSha256":"d232408397581d32cd4f23fa561c4bae7b9d72ce01abcb885517cb30dba63cd7","downSha256":"c55429dab963868cc7078011bd3d4b15361a334a3463e263e841134b362f2276"}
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

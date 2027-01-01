-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261231100349422743_HIL-2844_visit_slice","unit":"analytics","upSha256":"90be30364d3760f0f40bc35a66334f60014206f43067ec44d09e312f86efd33a","downSha256":"b4acfa040cd7f0a5fbd10518837be68cac230061892c4d9e42554517f37cbf8f"}],"upSha256":"90be30364d3760f0f40bc35a66334f60014206f43067ec44d09e312f86efd33a","downSha256":"b4acfa040cd7f0a5fbd10518837be68cac230061892c4d9e42554517f37cbf8f"}
ALTER TABLE `hilos_analytics_visit_snapshot`
    ADD COLUMN `cube_slice_count` BIGINT UNSIGNED NULL DEFAULT NULL;

CREATE TABLE `hilos_analytics_visit_slice` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `visit_seq` BIGINT UNSIGNED NOT NULL,
    `started_ts` BIGINT NOT NULL,
    `valid_from_ts` BIGINT NOT NULL,
    `valid_until_ts` BIGINT NULL DEFAULT NULL,
    `participant_group` VARCHAR(16) NOT NULL,
    `end_kind` VARCHAR(16) NOT NULL,
    `ended_ts` BIGINT NULL DEFAULT NULL,
    `last_present_ts` BIGINT NULL DEFAULT NULL,
    `ended_by_ts` BIGINT NULL DEFAULT NULL,
    `incomplete` TINYINT(1) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_slice_from` (`snapshot_id`, `visit_seq`, `valid_from_ts`),
    KEY `idx_ha_visit_slice_read` (`valid_from_ts`, `id`),
    CONSTRAINT `fk_ha_visit_slice_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

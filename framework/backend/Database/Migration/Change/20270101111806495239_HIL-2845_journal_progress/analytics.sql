CREATE TABLE `hilos_analytics_journal_progress` (
    `node_id` VARCHAR(64) NOT NULL,
    `watch_key` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `covered_through_ts` BIGINT NULL DEFAULT NULL,
    `confirmed_ts` BIGINT NULL DEFAULT NULL,
    `quiet` TINYINT(1) NULL DEFAULT NULL,
    `gap_file` VARCHAR(100) NULL DEFAULT NULL,
    PRIMARY KEY (`node_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE `hilos_analytics_visit_head`
    ADD COLUMN `through_loss_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `covered_through_ts`;

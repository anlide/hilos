-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20270101111806495239_HIL-2845_journal_progress","unit":"analytics","upSha256":"bc15bfb35b29f8b3011524ddfa202754fda04b0c276376d50536afd7d77b6ee9","downSha256":"c3fbc050db79bed010945004ab96b83200eb6ee4493cc7290edd6b9f6f45c6b6"}],"upSha256":"bc15bfb35b29f8b3011524ddfa202754fda04b0c276376d50536afd7d77b6ee9","downSha256":"c3fbc050db79bed010945004ab96b83200eb6ee4493cc7290edd6b9f6f45c6b6"}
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

-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261224043202952646_HIL-2742_ws_run_end","unit":"analytics","upSha256":"105304c0d6b5b73041b663bfa1900a4b017ee15bada2c4a19e34f9db9845b7f1","downSha256":"b33ea35a000082e6b3fb850fa2019f55bc8ca1958e0900e8ce5ccdd9e2adaa17"}],"upSha256":"105304c0d6b5b73041b663bfa1900a4b017ee15bada2c4a19e34f9db9845b7f1","downSha256":"b33ea35a000082e6b3fb850fa2019f55bc8ca1958e0900e8ce5ccdd9e2adaa17"}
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

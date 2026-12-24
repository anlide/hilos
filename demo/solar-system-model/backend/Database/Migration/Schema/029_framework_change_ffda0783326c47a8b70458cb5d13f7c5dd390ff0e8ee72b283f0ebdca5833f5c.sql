-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261223234011116494_HIL-2664_setting_change","unit":"analytics","upSha256":"cbabd640ea81b465a9bf7164392102d16eabe701fc57ae542a0da1ddc0d549e4","downSha256":"9b9ae052057e27d7e0a6b8a571792463ba886b95f61d747eb080a30e1d9d14d5"}],"upSha256":"cbabd640ea81b465a9bf7164392102d16eabe701fc57ae542a0da1ddc0d549e4","downSha256":"9b9ae052057e27d7e0a6b8a571792463ba886b95f61d747eb080a30e1d9d14d5"}
CREATE TABLE `hilos_analytics_setting_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `change_key` BINARY(16) NOT NULL,
    `setting_key` VARCHAR(100) NOT NULL,
    `operation` VARCHAR(16) NOT NULL,
    `changed_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_setting_change_key` (`change_key`),
    KEY `idx_ha_setting_change_setting_ts` (`setting_key`, `changed_ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

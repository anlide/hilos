-- hilos-framework: {"format":1,"kind":"install","units":["i18n_catalog_write"],"parts":[{"changeId":"20261231114842615814_HIL-2953_i18n_catalog_write","unit":"i18n_catalog_write","upSha256":"d38fe4db7768f0d8b3a55aaaf09b16b487a242d8162c05ebebafb1dd79d09927","downSha256":"36aef10a740067a91087297727079879d5ae95effea28d70e62527d1406c9cc9"}],"upSha256":"d38fe4db7768f0d8b3a55aaaf09b16b487a242d8162c05ebebafb1dd79d09927","downSha256":"36aef10a740067a91087297727079879d5ae95effea28d70e62527d1406c9cc9"}
-- Migration: Create hilos_i18n_catalog_write table (stub/reference)
-- Installed in project migration tracks by db:framework:pull (HIL-2953).
CREATE TABLE `hilos_i18n_catalog_write` (
    `id` BIGINT UNSIGNED NOT NULL,
    `operation_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `kind` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `history_id` INT UNSIGNED NULL,
    `holder_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_i18n_catalog_write_operation` (`operation_id`),
    KEY `idx_i18n_catalog_write_history` (`history_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

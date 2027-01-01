-- hilos-framework: {"format":1,"kind":"install","units":["i18n_catalog_update"],"parts":[{"changeId":"20261228103916555525_HIL-2953_i18n_catalog_update","unit":"i18n_catalog_update","upSha256":"efe194de0a6c7bb849450b8685fe32668ad60c123ae85c50b1f30bf276fcf2ee","downSha256":"553e4a7894be669be7b5bf04ed69dbd1fcc02efaaadfb5728e8a7e3e78873d38"}],"upSha256":"efe194de0a6c7bb849450b8685fe32668ad60c123ae85c50b1f30bf276fcf2ee","downSha256":"553e4a7894be669be7b5bf04ed69dbd1fcc02efaaadfb5728e8a7e3e78873d38"}
-- Migration: Create hilos_i18n_catalog_update table (stub/reference)
-- Installed in project migration tracks by db:framework:pull (HIL-2953).
--
-- One row per external update attempt or built-in catalog event.
-- The start and finish are Unix epoch milliseconds.
CREATE TABLE `hilos_i18n_catalog_update` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `kind` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `run_id` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `trigger` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `names` TINYINT(1) NULL,
    `countries` TINYINT(1) NULL,
    `flags` TINYINT(1) NULL,
    `cldr_version` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `flag_icons_version` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `catalog_fingerprint` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `started_at` BIGINT NOT NULL,
    `finished_at` BIGINT NULL,
    `outcome` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `exit_code` TINYINT UNSIGNED NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_i18n_catalog_update_run` (`run_id`),
    KEY `idx_i18n_catalog_update_finished` (`kind`, `finished_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

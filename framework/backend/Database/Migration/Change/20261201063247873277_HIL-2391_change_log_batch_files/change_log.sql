ALTER TABLE {{change_log_database}}.`hilos_change_log_batch`
    ADD COLUMN `file_version` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `file_bytes`,
    ADD COLUMN `file_sha256` CHAR(64) NULL DEFAULT NULL AFTER `file_version`,
    ADD COLUMN `open_receipts` JSON NOT NULL DEFAULT '[]' AFTER `file_sha256`;

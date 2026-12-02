ALTER TABLE {{change_log_database}}.`hilos_change_log_batch`
    ADD COLUMN `return_refusal` ENUM('file_missing', 'file_damaged', 'file_schema', 'database') NULL DEFAULT NULL AFTER `open_receipts`,
    ADD COLUMN `return_manifest_sha256` CHAR(64) NULL DEFAULT NULL AFTER `return_refusal`;

CREATE TABLE {{change_log_database}}.`hilos_change_log_batch_return_chunk` (
    `month` CHAR(7) NOT NULL,
    `file_version` INT UNSIGNED NOT NULL,
    `chunk_number` INT UNSIGNED NOT NULL,
    `keys_json` JSON NOT NULL,
    `rows_sha256` CHAR(64) NOT NULL,
    PRIMARY KEY (`month`, `file_version`, `chunk_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

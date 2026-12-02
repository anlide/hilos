-- hilos-framework: {"format":1,"kind":"change","units":["change_log"],"parts":[{"changeId":"20261202094421928427_HIL-2392_change_log_batch_return_manifest","unit":"change_log","upSha256":"db2f9e2d07466f6080b111e9fcd397acbd0e8dd5205287f12fe96ed78b061754","downSha256":"09ea9fd8904c6ab7474320f0af56171c48f18b7251d51b10a3090430ae6e5d90"}],"upSha256":"db2f9e2d07466f6080b111e9fcd397acbd0e8dd5205287f12fe96ed78b061754","downSha256":"09ea9fd8904c6ab7474320f0af56171c48f18b7251d51b10a3090430ae6e5d90"}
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

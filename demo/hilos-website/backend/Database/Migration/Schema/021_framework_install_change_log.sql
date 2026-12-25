-- hilos-framework: {"format":1,"kind":"install","units":["change_log"],"parts":[{"changeId":"20261110164648748072_HIL-1929_journal_moments","unit":"change_log","upSha256":"b0bb1c36f503c646de4e6a90a0f9de34178ed1a7474bc7ed9fcf77e230c1bce3","downSha256":"a457e8d70960773f80a4c6fd47ff7f999b364197981a0fdcbf9fa647038d1e56"},{"changeId":"20261129233819038309_HIL-2390_change_log_batches","unit":"change_log","upSha256":"b2a3edd2821dff698e98cf59fe364e2420f599b112f7ea95de9fc15157376ff4","downSha256":"641b6d17a45886d104d420c84def8c7e76b31a36416f0f40335a7f5606e3c8b0"},{"changeId":"20261201063247873277_HIL-2391_change_log_batch_files","unit":"change_log","upSha256":"30eab069459070c53cf6c285a4dea383f16b8fb9c702e5ccfdec7a85ec14358f","downSha256":"c9c027aec2fd43a2a9e8f9b91989d655703434861b914e3ea5ac37765b7221a9"},{"changeId":"20261202094421928427_HIL-2392_change_log_batch_return_manifest","unit":"change_log","upSha256":"db2f9e2d07466f6080b111e9fcd397acbd0e8dd5205287f12fe96ed78b061754","downSha256":"09ea9fd8904c6ab7474320f0af56171c48f18b7251d51b10a3090430ae6e5d90"},{"changeId":"20261202201247499197_HIL-2473_change_log_custom_trigger_name","unit":"change_log","upSha256":"1f6f240ba737494ba7bff40e6ad2ad7ddad8c7334bb56e75d55f64bad2277076","downSha256":"0e2ed21648e282492dec9a2eea78c51be6a1d3aa8ac43167d432c4fd21daf153"}],"upSha256":"57d69fb0bd1852b39f34e17cef249169ae5dc1190dfc597277fde8a76ec14877","downSha256":"04d84f34c614ad4505f3ae3713b5b28d67d064b04f61a66ea0fc67e3bff250e2"}
-- HIL-1445: journal tables in the separately provisioned change log database.
-- Keep the primary migration track; the known token is expanded by Migration.

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_table` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `name` VARCHAR(64) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_hcl_table_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_field` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `table_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(64) NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_hcl_field_table_name` (`table_id`, `name`),
    KEY `idx_hcl_field_table` (`table_id`),
    CONSTRAINT `fk_hcl_field_table` FOREIGN KEY (`table_id`)
        REFERENCES {{change_log_database}}.`hilos_change_log_table` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_receipt` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_at` BIGINT NOT NULL,
    `actor_user_id` INT UNSIGNED NULL,
    `subject_user_id` INT UNSIGNED NULL,
    `session_id` INT UNSIGNED NULL,
    `channel` VARCHAR(16) NOT NULL,
    `action` VARCHAR(255) NOT NULL,
    `agent` VARCHAR(255) NULL,
    `source` VARCHAR(512) NULL,
    `open_handovers` INT NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`, `created_at`),
    KEY `idx_hcl_receipt_created` (`created_at`, `id`),
    KEY `idx_hcl_receipt_actor` (`actor_user_id`, `created_at`, `id`),
    KEY `idx_hcl_receipt_channel` (`channel`, `created_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
PARTITION BY RANGE COLUMNS (`created_at`) (
    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
);

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_at` BIGINT NOT NULL,
    `receipt_id` BIGINT UNSIGNED NULL,
    `table_id` INT UNSIGNED NOT NULL,
    `record_key` TEXT NOT NULL,
    `record_key_hash` BINARY(32) NULL,
    `mutation_type` ENUM('create', 'update', 'delete') NOT NULL,
    PRIMARY KEY (`id`, `created_at`),
    KEY `idx_hcl_receipt` (`receipt_id`, `created_at`, `id`),
    KEY `idx_hcl_table_created` (`table_id`, `created_at`, `id`),
    KEY `idx_hcl_table_record` (`table_id`, `record_key_hash`, `created_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
PARTITION BY RANGE COLUMNS (`created_at`) (
    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
);

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_change` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_at` BIGINT NOT NULL,
    `log_id` BIGINT UNSIGNED NOT NULL,
    `field_id` INT UNSIGNED NOT NULL,
    `kind` ENUM('inline', 'fact', 'long') NOT NULL,
    `old_present` TINYINT(1) NOT NULL,
    `new_present` TINYINT(1) NOT NULL,
    `old_value` TEXT NULL,
    `new_value` TEXT NULL,
    `custom_trigger_name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
    PRIMARY KEY (`id`, `created_at`),
    KEY `idx_hcl_change_log` (`log_id`, `created_at`, `id`),
    KEY `idx_hcl_change_field` (`field_id`, `created_at`, `log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
PARTITION BY RANGE COLUMNS (`created_at`) (
    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
);

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_value` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_at` BIGINT NOT NULL,
    `change_id` BIGINT UNSIGNED NOT NULL,
    `old_value` LONGTEXT NULL,
    `new_value` LONGTEXT NULL,
    PRIMARY KEY (`id`, `created_at`),
    UNIQUE KEY `uk_hcl_value_change` (`change_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
PARTITION BY RANGE COLUMNS (`created_at`) (
    PARTITION `p_future` VALUES LESS THAN (MAXVALUE)
);

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_batch` (
    `month` CHAR(7) NOT NULL,
    `state` ENUM('transferring', 'archived', 'returning', 'returned') NOT NULL,
    `protected_from_night` TINYINT(1) NOT NULL DEFAULT 0,
    `entries` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `database_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `file_bytes` BIGINT UNSIGNED NULL DEFAULT NULL,
    `file_version` INT UNSIGNED NOT NULL DEFAULT 0,
    `file_sha256` CHAR(64) NULL DEFAULT NULL,
    `open_receipts` JSON NOT NULL DEFAULT '[]',
    `return_refusal` ENUM('file_missing', 'file_damaged', 'file_schema', 'database') NULL DEFAULT NULL,
    `return_manifest_sha256` CHAR(64) NULL DEFAULT NULL,
    PRIMARY KEY (`month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_batch_return_chunk` (
    `month` CHAR(7) NOT NULL,
    `file_version` INT UNSIGNED NOT NULL,
    `chunk_number` INT UNSIGNED NOT NULL,
    `keys_json` JSON NOT NULL,
    `rows_sha256` CHAR(64) NOT NULL,
    PRIMARY KEY (`month`, `file_version`, `chunk_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

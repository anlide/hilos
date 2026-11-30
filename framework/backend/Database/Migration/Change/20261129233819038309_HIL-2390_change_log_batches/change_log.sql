CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_batch` (
    `month` CHAR(7) NOT NULL,
    `state` ENUM('transferring', 'archived', 'returning', 'returned') NOT NULL,
    `protected_from_night` TINYINT(1) NOT NULL DEFAULT 0,
    `entries` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `database_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `file_bytes` BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (`month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

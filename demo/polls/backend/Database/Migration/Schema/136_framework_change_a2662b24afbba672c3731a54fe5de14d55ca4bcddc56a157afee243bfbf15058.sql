-- hilos-framework: {"format":1,"kind":"change","units":["change_log"],"parts":[{"changeId":"20261129233819038309_HIL-2390_change_log_batches","unit":"change_log","upSha256":"b2a3edd2821dff698e98cf59fe364e2420f599b112f7ea95de9fc15157376ff4","downSha256":"641b6d17a45886d104d420c84def8c7e76b31a36416f0f40335a7f5606e3c8b0"}],"upSha256":"b2a3edd2821dff698e98cf59fe364e2420f599b112f7ea95de9fc15157376ff4","downSha256":"641b6d17a45886d104d420c84def8c7e76b31a36416f0f40335a7f5606e3c8b0"}
CREATE TABLE IF NOT EXISTS {{change_log_database}}.`hilos_change_log_batch` (
    `month` CHAR(7) NOT NULL,
    `state` ENUM('transferring', 'archived', 'returning', 'returned') NOT NULL,
    `protected_from_night` TINYINT(1) NOT NULL DEFAULT 0,
    `entries` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `database_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `file_bytes` BIGINT UNSIGNED NULL DEFAULT NULL,
    PRIMARY KEY (`month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

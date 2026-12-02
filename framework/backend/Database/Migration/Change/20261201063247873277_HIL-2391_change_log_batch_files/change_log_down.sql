ALTER TABLE {{change_log_database}}.`hilos_change_log_batch`
    DROP COLUMN `open_receipts`,
    DROP COLUMN `file_sha256`,
    DROP COLUMN `file_version`;

-- A published return manifest can be the only remaining list of rows to roll back.

DELIMITER $$
CREATE OR REPLACE PROCEDURE `hilos_change_log_return_manifest_drop_guard`()
BEGIN
    IF EXISTS (
        SELECT 1 FROM {{change_log_database}}.`hilos_change_log_batch`
        WHERE `return_manifest_sha256` IS NOT NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A published change log return manifest still exists';
    END IF;
END$$
DELIMITER ;
CALL `hilos_change_log_return_manifest_drop_guard`();
DROP PROCEDURE `hilos_change_log_return_manifest_drop_guard`;

DROP TABLE {{change_log_database}}.`hilos_change_log_batch_return_chunk`;
ALTER TABLE {{change_log_database}}.`hilos_change_log_batch`
    DROP COLUMN `return_manifest_sha256`,
    DROP COLUMN `return_refusal`;

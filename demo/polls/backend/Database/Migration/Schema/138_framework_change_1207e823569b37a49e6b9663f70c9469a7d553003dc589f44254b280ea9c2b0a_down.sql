-- hilos-framework: {"format":1,"kind":"change","units":["change_log"],"parts":[{"changeId":"20261202094421928427_HIL-2392_change_log_batch_return_manifest","unit":"change_log","upSha256":"db2f9e2d07466f6080b111e9fcd397acbd0e8dd5205287f12fe96ed78b061754","downSha256":"09ea9fd8904c6ab7474320f0af56171c48f18b7251d51b10a3090430ae6e5d90"}],"upSha256":"db2f9e2d07466f6080b111e9fcd397acbd0e8dd5205287f12fe96ed78b061754","downSha256":"09ea9fd8904c6ab7474320f0af56171c48f18b7251d51b10a3090430ae6e5d90"}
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

-- hilos-framework: {"format":1,"kind":"change","units":["change_log"],"parts":[{"changeId":"20261129233819038309_HIL-2390_change_log_batches","unit":"change_log","upSha256":"b2a3edd2821dff698e98cf59fe364e2420f599b112f7ea95de9fc15157376ff4","downSha256":"641b6d17a45886d104d420c84def8c7e76b31a36416f0f40335a7f5606e3c8b0"}],"upSha256":"b2a3edd2821dff698e98cf59fe364e2420f599b112f7ea95de9fc15157376ff4","downSha256":"641b6d17a45886d104d420c84def8c7e76b31a36416f0f40335a7f5606e3c8b0"}
DELIMITER $$
BEGIN NOT ATOMIC
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_batch`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_batch is not empty';
    END IF;
END$$
DELIMITER ;

DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_batch`;

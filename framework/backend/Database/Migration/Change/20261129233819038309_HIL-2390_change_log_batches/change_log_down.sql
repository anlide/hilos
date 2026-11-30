DELIMITER $$
BEGIN NOT ATOMIC
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_batch`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_batch is not empty';
    END IF;
END$$
DELIMITER ;

DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_batch`;

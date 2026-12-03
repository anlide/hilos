-- valid from migration #138
CREATE TRIGGER `hilos_cl_voucher_after_update` AFTER UPDATE ON `voucher`
FOR EACH ROW BEGIN
    DECLARE v_created_at BIGINT;
    DECLARE v_table_id INT UNSIGNED;
    DECLARE v_log_id BIGINT UNSIGNED;
    DECLARE v_field_id INT UNSIGNED;
    DECLARE v_change_id BIGINT UNSIGNED;
    DECLARE v_record_key TEXT;
    DECLARE v_custom_before LONGTEXT;
    DECLARE v_custom_update LONGTEXT;
    SET v_custom_before = @hilos_cl_before_update_766f7563686572, @hilos_cl_before_update_766f7563686572 = NULL;
    SET v_created_at = TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6)) DIV 1000;
    IF NOT (OLD.`id` <=> NEW.`id`) THEN
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('voucher');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'voucher');
        SET v_record_key = JSON_ARRAY(OLD.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'delete');
        SET v_log_id = LAST_INSERT_ID();
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'code');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'code');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`code` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'discount_percent');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'discount_percent');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`discount_percent` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'active');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'active');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`active` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('voucher');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'voucher');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'create');
        SET v_log_id = LAST_INSERT_ID();
    ELSEIF NOT (BINARY OLD.`code` <=> BINARY NEW.`code`) OR NOT (OLD.`discount_percent` <=> NEW.`discount_percent`) OR NOT (OLD.`active` <=> NEW.`active`) THEN
        IF BINARY JSON_VALUE(@hilos_cl_custom_update, '$.schema') = BINARY DATABASE() AND BINARY JSON_VALUE(@hilos_cl_custom_update, '$.table') = BINARY 'voucher' THEN
            SET v_custom_update = @hilos_cl_custom_update;
        END IF;
        IF v_custom_before IS NOT NULL AND (BINARY JSON_VALUE(v_custom_before, '$.schema') <> BINARY DATABASE()
            OR NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'voucher'
                  AND (@@lower_case_table_names <> 0 OR (BINARY TRIGGER_SCHEMA = BINARY DATABASE()
                    AND BINARY EVENT_OBJECT_TABLE = BINARY 'voucher'))
                  AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'UPDATE'
                  AND BINARY TRIGGER_NAME = BINARY JSON_VALUE(v_custom_before, '$.name'))) THEN
            SET v_custom_before = NULL;
        END IF;
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('voucher');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'voucher');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'update');
        SET v_log_id = LAST_INSERT_ID();
        IF NOT (BINARY OLD.`code` <=> BINARY NEW.`code`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'code');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'code');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`code` AS CHAR), CAST(NEW.`code` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'code', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'code', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`discount_percent` <=> NEW.`discount_percent`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'discount_percent');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'discount_percent');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`discount_percent` AS CHAR), CAST(NEW.`discount_percent` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'discount_percent', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'discount_percent', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`active` <=> NEW.`active`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'active');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'active');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`active` AS CHAR), CAST(NEW.`active` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'active', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'active', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
    END IF;
END;

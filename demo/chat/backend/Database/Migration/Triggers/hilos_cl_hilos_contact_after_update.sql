-- valid from migration #185
CREATE TRIGGER `hilos_cl_hilos_contact_after_update` AFTER UPDATE ON `hilos_contact`
FOR EACH ROW BEGIN
    DECLARE v_created_at BIGINT;
    DECLARE v_table_id INT UNSIGNED;
    DECLARE v_log_id BIGINT UNSIGNED;
    DECLARE v_field_id INT UNSIGNED;
    DECLARE v_change_id BIGINT UNSIGNED;
    DECLARE v_record_key TEXT;
    DECLARE v_custom_before LONGTEXT;
    DECLARE v_custom_update LONGTEXT;
    SET v_custom_before = @hilos_cl_before_update_68696c6f735f636f6e74616374, @hilos_cl_before_update_68696c6f735f636f6e74616374 = NULL;
    SET v_created_at = TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6)) DIV 1000;
    IF NOT (OLD.`id` <=> NEW.`id`) THEN
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('hilos_contact');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'hilos_contact');
        SET v_record_key = JSON_ARRAY(OLD.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'delete');
        SET v_log_id = LAST_INSERT_ID();
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'block_id');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'block_id');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`block_id` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'type');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'type');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`type` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'label');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'label');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`label` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'value');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'value');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`value` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'position');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'position');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`position` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'visible');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'visible');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`visible` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('hilos_contact');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'hilos_contact');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'create');
        SET v_log_id = LAST_INSERT_ID();
    ELSEIF NOT (OLD.`block_id` <=> NEW.`block_id`) OR NOT (BINARY OLD.`type` <=> BINARY NEW.`type`) OR NOT (BINARY OLD.`label` <=> BINARY NEW.`label`) OR NOT (BINARY OLD.`value` <=> BINARY NEW.`value`) OR NOT (OLD.`position` <=> NEW.`position`) OR NOT (OLD.`visible` <=> NEW.`visible`) THEN
        IF BINARY JSON_VALUE(@hilos_cl_custom_update, '$.schema') = BINARY DATABASE() AND BINARY JSON_VALUE(@hilos_cl_custom_update, '$.table') = BINARY 'hilos_contact' THEN
            SET v_custom_update = @hilos_cl_custom_update;
        END IF;
        IF v_custom_before IS NOT NULL AND (BINARY JSON_VALUE(v_custom_before, '$.schema') <> BINARY DATABASE()
            OR NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'hilos_contact'
                  AND (@@lower_case_table_names <> 0 OR (BINARY TRIGGER_SCHEMA = BINARY DATABASE()
                    AND BINARY EVENT_OBJECT_TABLE = BINARY 'hilos_contact'))
                  AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'UPDATE'
                  AND BINARY TRIGGER_NAME = BINARY JSON_VALUE(v_custom_before, '$.name'))) THEN
            SET v_custom_before = NULL;
        END IF;
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('hilos_contact');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'hilos_contact');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'update');
        SET v_log_id = LAST_INSERT_ID();
        IF NOT (OLD.`block_id` <=> NEW.`block_id`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'block_id');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'block_id');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`block_id` AS CHAR), CAST(NEW.`block_id` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'block_id', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'block_id', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`type` <=> BINARY NEW.`type`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'type');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'type');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`type` AS CHAR), CAST(NEW.`type` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'type', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'type', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`label` <=> BINARY NEW.`label`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'label');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'label');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`label` AS CHAR), CAST(NEW.`label` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'label', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'label', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`value` <=> BINARY NEW.`value`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'value');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'value');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`value` AS CHAR), CAST(NEW.`value` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'value', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'value', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`position` <=> NEW.`position`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'position');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'position');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`position` AS CHAR), CAST(NEW.`position` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'position', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'position', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`visible` <=> NEW.`visible`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'visible');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'visible');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`visible` AS CHAR), CAST(NEW.`visible` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'visible', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'visible', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
    END IF;
END;

-- valid from migration #138
CREATE TRIGGER `hilos_cl_category_after_update` AFTER UPDATE ON `category`
FOR EACH ROW BEGIN
    DECLARE v_created_at BIGINT;
    DECLARE v_table_id INT UNSIGNED;
    DECLARE v_log_id BIGINT UNSIGNED;
    DECLARE v_field_id INT UNSIGNED;
    DECLARE v_change_id BIGINT UNSIGNED;
    DECLARE v_record_key TEXT;
    DECLARE v_custom_before LONGTEXT;
    DECLARE v_custom_update LONGTEXT;
    SET v_custom_before = @hilos_cl_before_update_63617465676f7279, @hilos_cl_before_update_63617465676f7279 = NULL;
    SET v_created_at = TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6)) DIV 1000;
    IF NOT (OLD.`id` <=> NEW.`id`) THEN
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('category');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'category');
        SET v_record_key = JSON_ARRAY(OLD.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'delete');
        SET v_log_id = LAST_INSERT_ID();
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'name');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'name');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`name` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'description');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'description');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`description` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'slug');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'slug');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`slug` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'position');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'position');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`position` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'picture_file_id');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'picture_file_id');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`picture_file_id` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('category');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'category');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'create');
        SET v_log_id = LAST_INSERT_ID();
    ELSEIF NOT (BINARY OLD.`name` <=> BINARY NEW.`name`) OR NOT (BINARY OLD.`description` <=> BINARY NEW.`description`) OR NOT (BINARY OLD.`slug` <=> BINARY NEW.`slug`) OR NOT (OLD.`position` <=> NEW.`position`) OR NOT (OLD.`picture_file_id` <=> NEW.`picture_file_id`) THEN
        IF BINARY JSON_VALUE(@hilos_cl_custom_update, '$.schema') = BINARY DATABASE() AND BINARY JSON_VALUE(@hilos_cl_custom_update, '$.table') = BINARY 'category' THEN
            SET v_custom_update = @hilos_cl_custom_update;
        END IF;
        IF v_custom_before IS NOT NULL AND (BINARY JSON_VALUE(v_custom_before, '$.schema') <> BINARY DATABASE()
            OR NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'category'
                  AND (@@lower_case_table_names <> 0 OR (BINARY TRIGGER_SCHEMA = BINARY DATABASE()
                    AND BINARY EVENT_OBJECT_TABLE = BINARY 'category'))
                  AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'UPDATE'
                  AND BINARY TRIGGER_NAME = BINARY JSON_VALUE(v_custom_before, '$.name'))) THEN
            SET v_custom_before = NULL;
        END IF;
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('category');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'category');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'update');
        SET v_log_id = LAST_INSERT_ID();
        IF NOT (BINARY OLD.`name` <=> BINARY NEW.`name`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'name');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'name');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`name` AS CHAR), CAST(NEW.`name` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'name', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'name', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`description` <=> BINARY NEW.`description`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'description');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'description');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`description` AS CHAR), CAST(NEW.`description` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'description', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'description', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`slug` <=> BINARY NEW.`slug`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'slug');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'slug');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`slug` AS CHAR), CAST(NEW.`slug` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'slug', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'slug', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`position` <=> NEW.`position`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'position');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'position');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`position` AS CHAR), CAST(NEW.`position` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'position', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'position', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`picture_file_id` <=> NEW.`picture_file_id`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'picture_file_id');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'picture_file_id');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`picture_file_id` AS CHAR), CAST(NEW.`picture_file_id` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'picture_file_id', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'picture_file_id', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
    END IF;
END;

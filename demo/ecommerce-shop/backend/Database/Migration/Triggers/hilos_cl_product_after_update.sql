-- valid from migration #139
CREATE TRIGGER `hilos_cl_product_after_update` AFTER UPDATE ON `product`
FOR EACH ROW BEGIN
    DECLARE v_created_at BIGINT;
    DECLARE v_table_id INT UNSIGNED;
    DECLARE v_log_id BIGINT UNSIGNED;
    DECLARE v_field_id INT UNSIGNED;
    DECLARE v_change_id BIGINT UNSIGNED;
    DECLARE v_record_key TEXT;
    DECLARE v_custom_before LONGTEXT;
    DECLARE v_custom_update LONGTEXT;
    SET v_custom_before = @hilos_cl_before_update_70726f64756374, @hilos_cl_before_update_70726f64756374 = NULL;
    SET v_created_at = TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6)) DIV 1000;
    IF NOT (OLD.`id` <=> NEW.`id`) THEN
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('product');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'product');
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
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'category_id');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'category_id');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`category_id` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'kind');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'kind');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`kind` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'price');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'price');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`price` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'stock_units');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'stock_units');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`stock_units` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'description');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'description');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`description` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'picture_file_id');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'picture_file_id');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`picture_file_id` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'slug');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'slug');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`slug` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'created_at');
        SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'created_at');
        INSERT INTO {{change_log_database}}.`hilos_change_log_change`
            (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`)
            VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 0, CAST(OLD.`created_at` AS CHAR), NULL);
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('product');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'product');
        SET v_record_key = JSON_ARRAY(NEW.`id`);
        INSERT INTO {{change_log_database}}.`hilos_change_log`
            (`created_at`, `receipt_id`, `table_id`, `record_key`, `record_key_hash`, `mutation_type`)
            VALUES (v_created_at, @hilos_receipt, v_table_id, v_record_key, UNHEX(SHA2(v_record_key, 256)), 'create');
        SET v_log_id = LAST_INSERT_ID();
    ELSEIF NOT (BINARY OLD.`name` <=> BINARY NEW.`name`) OR NOT (OLD.`category_id` <=> NEW.`category_id`) OR NOT (BINARY OLD.`kind` <=> BINARY NEW.`kind`) OR NOT (OLD.`price` <=> NEW.`price`) OR NOT (OLD.`stock_units` <=> NEW.`stock_units`) OR NOT (BINARY OLD.`description` <=> BINARY NEW.`description`) OR NOT (OLD.`picture_file_id` <=> NEW.`picture_file_id`) OR NOT (BINARY OLD.`slug` <=> BINARY NEW.`slug`) OR NOT (OLD.`created_at` <=> NEW.`created_at`) THEN
        IF BINARY JSON_VALUE(@hilos_cl_custom_update, '$.schema') = BINARY DATABASE() AND BINARY JSON_VALUE(@hilos_cl_custom_update, '$.table') = BINARY 'product' THEN
            SET v_custom_update = @hilos_cl_custom_update;
        END IF;
        IF v_custom_before IS NOT NULL AND (BINARY JSON_VALUE(v_custom_before, '$.schema') <> BINARY DATABASE()
            OR NOT EXISTS (SELECT 1 FROM INFORMATION_SCHEMA.TRIGGERS
                WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'product'
                  AND (@@lower_case_table_names <> 0 OR (BINARY TRIGGER_SCHEMA = BINARY DATABASE()
                    AND BINARY EVENT_OBJECT_TABLE = BINARY 'product'))
                  AND ACTION_TIMING = 'BEFORE' AND EVENT_MANIPULATION = 'UPDATE'
                  AND BINARY TRIGGER_NAME = BINARY JSON_VALUE(v_custom_before, '$.name'))) THEN
            SET v_custom_before = NULL;
        END IF;
        INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_table` (`name`) VALUES ('product');
        SET v_table_id = (SELECT dt_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_table` AS dt_lookup WHERE dt_lookup.`name` = 'product');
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
        IF NOT (OLD.`category_id` <=> NEW.`category_id`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'category_id');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'category_id');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`category_id` AS CHAR), CAST(NEW.`category_id` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'category_id', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'category_id', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`kind` <=> BINARY NEW.`kind`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'kind');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'kind');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`kind` AS CHAR), CAST(NEW.`kind` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'kind', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'kind', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`price` <=> NEW.`price`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'price');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'price');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`price` AS CHAR), CAST(NEW.`price` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'price', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'price', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`stock_units` <=> NEW.`stock_units`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'stock_units');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'stock_units');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`stock_units` AS CHAR), CAST(NEW.`stock_units` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'stock_units', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'stock_units', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`description` <=> BINARY NEW.`description`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'description');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'description');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`description` AS CHAR), CAST(NEW.`description` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'description', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'description', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`picture_file_id` <=> NEW.`picture_file_id`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'picture_file_id');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'picture_file_id');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`picture_file_id` AS CHAR), CAST(NEW.`picture_file_id` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'picture_file_id', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'picture_file_id', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (BINARY OLD.`slug` <=> BINARY NEW.`slug`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'slug');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'slug');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`slug` AS CHAR), CAST(NEW.`slug` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'slug', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'slug', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
        IF NOT (OLD.`created_at` <=> NEW.`created_at`) THEN
            INSERT IGNORE INTO {{change_log_database}}.`hilos_change_log_field` (`table_id`, `name`) VALUES (v_table_id, 'created_at');
            SET v_field_id = (SELECT df_lookup.`id` FROM {{change_log_database}}.`hilos_change_log_field` AS df_lookup WHERE df_lookup.`table_id` = v_table_id AND df_lookup.`name` = 'created_at');
            INSERT INTO {{change_log_database}}.`hilos_change_log_change`
                (`created_at`, `log_id`, `field_id`, `kind`, `old_present`, `new_present`, `old_value`, `new_value`, `custom_trigger_name`)
                VALUES (v_created_at, v_log_id, v_field_id, 'inline', 1, 1, CAST(OLD.`created_at` AS CHAR), CAST(NEW.`created_at` AS CHAR), COALESCE(IF(FIND_IN_SET(BINARY 'created_at', BINARY JSON_VALUE(v_custom_before, '$.columns')), JSON_VALUE(v_custom_before, '$.name'), NULL), IF(FIND_IN_SET(BINARY 'created_at', BINARY JSON_VALUE(v_custom_update, '$.columns')), JSON_VALUE(v_custom_update, '$.name'), NULL)));
        END IF;
    END IF;
END;

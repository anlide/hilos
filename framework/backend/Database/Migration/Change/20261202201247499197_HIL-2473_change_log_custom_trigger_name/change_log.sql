ALTER TABLE {{change_log_database}}.`hilos_change_log_change`
    ADD COLUMN `custom_trigger_name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `new_value`;

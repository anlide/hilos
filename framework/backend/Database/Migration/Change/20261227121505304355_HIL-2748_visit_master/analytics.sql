ALTER TABLE `hilos_analytics_visit_head`
    ADD COLUMN `master_start` CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `placement_sequence`;

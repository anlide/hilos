DROP TABLE IF EXISTS `hilos_analytics_visit_hold`;

ALTER TABLE `hilos_analytics_visit_anchor`
    DROP COLUMN `last_present_ts`,
    DROP COLUMN `started_ts`;

ALTER TABLE `hilos_analytics_visit_head`
    DROP COLUMN `restore_freeze_id`,
    DROP COLUMN `restore_attempt_id`;

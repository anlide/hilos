DROP TABLE IF EXISTS `hilos_analytics_visit_user_trace`;

ALTER TABLE `hilos_analytics_visit_snapshot`
    DROP COLUMN `user_trace_count`;

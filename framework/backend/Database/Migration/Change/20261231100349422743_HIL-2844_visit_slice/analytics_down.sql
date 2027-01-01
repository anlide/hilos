DROP TABLE IF EXISTS `hilos_analytics_visit_slice`;

ALTER TABLE `hilos_analytics_visit_snapshot`
    DROP COLUMN `cube_slice_count`;

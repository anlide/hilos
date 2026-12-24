DROP TABLE IF EXISTS `hilos_analytics_ws_run_end`;
ALTER TABLE `hilos_analytics_ws_connection`
    DROP KEY `idx_ha_ws_run`,
    DROP COLUMN `last_present_ts`,
    DROP COLUMN `run_key`,
    DROP COLUMN `node_id`;

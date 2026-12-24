-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261224043202952646_HIL-2742_ws_run_end","unit":"analytics","upSha256":"105304c0d6b5b73041b663bfa1900a4b017ee15bada2c4a19e34f9db9845b7f1","downSha256":"b33ea35a000082e6b3fb850fa2019f55bc8ca1958e0900e8ce5ccdd9e2adaa17"}],"upSha256":"105304c0d6b5b73041b663bfa1900a4b017ee15bada2c4a19e34f9db9845b7f1","downSha256":"b33ea35a000082e6b3fb850fa2019f55bc8ca1958e0900e8ce5ccdd9e2adaa17"}
DROP TABLE IF EXISTS `hilos_analytics_ws_run_end`;
ALTER TABLE `hilos_analytics_ws_connection`
    DROP KEY `idx_ha_ws_run`,
    DROP COLUMN `last_present_ts`,
    DROP COLUMN `run_key`,
    DROP COLUMN `node_id`;

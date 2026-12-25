-- hilos-framework: {"format":1,"kind":"install","units":["change_log"],"parts":[{"changeId":"20261110164648748072_HIL-1929_journal_moments","unit":"change_log","upSha256":"b0bb1c36f503c646de4e6a90a0f9de34178ed1a7474bc7ed9fcf77e230c1bce3","downSha256":"a457e8d70960773f80a4c6fd47ff7f999b364197981a0fdcbf9fa647038d1e56"},{"changeId":"20261129233819038309_HIL-2390_change_log_batches","unit":"change_log","upSha256":"b2a3edd2821dff698e98cf59fe364e2420f599b112f7ea95de9fc15157376ff4","downSha256":"641b6d17a45886d104d420c84def8c7e76b31a36416f0f40335a7f5606e3c8b0"},{"changeId":"20261201063247873277_HIL-2391_change_log_batch_files","unit":"change_log","upSha256":"30eab069459070c53cf6c285a4dea383f16b8fb9c702e5ccfdec7a85ec14358f","downSha256":"c9c027aec2fd43a2a9e8f9b91989d655703434861b914e3ea5ac37765b7221a9"},{"changeId":"20261202094421928427_HIL-2392_change_log_batch_return_manifest","unit":"change_log","upSha256":"db2f9e2d07466f6080b111e9fcd397acbd0e8dd5205287f12fe96ed78b061754","downSha256":"09ea9fd8904c6ab7474320f0af56171c48f18b7251d51b10a3090430ae6e5d90"},{"changeId":"20261202201247499197_HIL-2473_change_log_custom_trigger_name","unit":"change_log","upSha256":"1f6f240ba737494ba7bff40e6ad2ad7ddad8c7334bb56e75d55f64bad2277076","downSha256":"0e2ed21648e282492dec9a2eea78c51be6a1d3aa8ac43167d432c4fd21daf153"}],"upSha256":"57d69fb0bd1852b39f34e17cef249169ae5dc1190dfc597277fde8a76ec14877","downSha256":"04d84f34c614ad4505f3ae3713b5b28d67d064b04f61a66ea0fc67e3bff250e2"}
-- Drop the separate journal schema's tables after checking that no history remains.

DELIMITER $$
CREATE OR REPLACE PROCEDURE `hilos_change_log_drop_guard`()
BEGIN
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_table`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_table is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_field`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_field is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_receipt`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_receipt is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_change`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_change is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_value`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_value is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_batch`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_batch is not empty';
    END IF;
    IF EXISTS (SELECT 1 FROM {{change_log_database}}.`hilos_change_log_batch_return_chunk`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'hilos_change_log_batch_return_chunk is not empty';
    END IF;
END$$
DELIMITER ;
CALL `hilos_change_log_drop_guard`();
DROP PROCEDURE `hilos_change_log_drop_guard`;

DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_batch_return_chunk`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_batch`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_value`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_change`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_receipt`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_field`;
DROP TABLE IF EXISTS {{change_log_database}}.`hilos_change_log_table`;

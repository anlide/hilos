-- hilos-framework: {"format":1,"kind":"change","units":["change_log"],"parts":[{"changeId":"20261202201247499197_HIL-2473_change_log_custom_trigger_name","unit":"change_log","upSha256":"1f6f240ba737494ba7bff40e6ad2ad7ddad8c7334bb56e75d55f64bad2277076","downSha256":"0e2ed21648e282492dec9a2eea78c51be6a1d3aa8ac43167d432c4fd21daf153"}],"upSha256":"1f6f240ba737494ba7bff40e6ad2ad7ddad8c7334bb56e75d55f64bad2277076","downSha256":"0e2ed21648e282492dec9a2eea78c51be6a1d3aa8ac43167d432c4fd21daf153"}
ALTER TABLE {{change_log_database}}.`hilos_change_log_change`
    DROP COLUMN `custom_trigger_name`;

-- hilos-framework: {"format":1,"kind":"change","units":["change_log"],"parts":[{"changeId":"20261201063247873277_HIL-2391_change_log_batch_files","unit":"change_log","upSha256":"30eab069459070c53cf6c285a4dea383f16b8fb9c702e5ccfdec7a85ec14358f","downSha256":"c9c027aec2fd43a2a9e8f9b91989d655703434861b914e3ea5ac37765b7221a9"}],"upSha256":"30eab069459070c53cf6c285a4dea383f16b8fb9c702e5ccfdec7a85ec14358f","downSha256":"c9c027aec2fd43a2a9e8f9b91989d655703434861b914e3ea5ac37765b7221a9"}
ALTER TABLE {{change_log_database}}.`hilos_change_log_batch`
    DROP COLUMN `open_receipts`,
    DROP COLUMN `file_sha256`,
    DROP COLUMN `file_version`;

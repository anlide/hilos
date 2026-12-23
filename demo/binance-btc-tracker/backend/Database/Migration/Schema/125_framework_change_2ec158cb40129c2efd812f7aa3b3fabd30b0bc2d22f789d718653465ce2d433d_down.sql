-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261223145724237893_HIL-2663_api_request_client_details","unit":"analytics","upSha256":"9d5729f0900d97dc46040ceeab169f4f9a02b1df43acf376407278e8c1f557bc","downSha256":"bef7bbbd6345604aa8bb7f23d2c37251643b07378f36f58a04fe7be2471706c2"}],"upSha256":"9d5729f0900d97dc46040ceeab169f4f9a02b1df43acf376407278e8c1f557bc","downSha256":"bef7bbbd6345604aa8bb7f23d2c37251643b07378f36f58a04fe7be2471706c2"}
ALTER TABLE `hilos_analytics_api_request`
    DROP FOREIGN KEY `fk_ha_api_user_agent`,
    DROP FOREIGN KEY `fk_ha_api_accept_language`,
    DROP KEY `idx_ha_api_user_agent`,
    DROP KEY `idx_ha_api_accept_language`,
    DROP COLUMN `ipv4`,
    DROP COLUMN `ipv6`,
    DROP COLUMN `user_agent_id`,
    DROP COLUMN `accept_language_id`;

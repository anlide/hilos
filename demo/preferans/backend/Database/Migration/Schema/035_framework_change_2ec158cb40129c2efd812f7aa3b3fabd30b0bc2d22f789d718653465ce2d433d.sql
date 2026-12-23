-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261223145724237893_HIL-2663_api_request_client_details","unit":"analytics","upSha256":"9d5729f0900d97dc46040ceeab169f4f9a02b1df43acf376407278e8c1f557bc","downSha256":"bef7bbbd6345604aa8bb7f23d2c37251643b07378f36f58a04fe7be2471706c2"}],"upSha256":"9d5729f0900d97dc46040ceeab169f4f9a02b1df43acf376407278e8c1f557bc","downSha256":"bef7bbbd6345604aa8bb7f23d2c37251643b07378f36f58a04fe7be2471706c2"}
ALTER TABLE `hilos_analytics_api_request`
    ADD COLUMN `ipv4` INT UNSIGNED DEFAULT NULL,
    ADD COLUMN `ipv6` BINARY(16) DEFAULT NULL,
    ADD COLUMN `user_agent_id` BIGINT UNSIGNED DEFAULT NULL,
    ADD COLUMN `accept_language_id` BIGINT UNSIGNED DEFAULT NULL,
    ADD KEY `idx_ha_api_user_agent` (`user_agent_id`),
    ADD KEY `idx_ha_api_accept_language` (`accept_language_id`),
    ADD CONSTRAINT `fk_ha_api_user_agent` FOREIGN KEY (`user_agent_id`) REFERENCES `hilos_analytics_user_agent` (`id`) ON DELETE SET NULL,
    ADD CONSTRAINT `fk_ha_api_accept_language` FOREIGN KEY (`accept_language_id`) REFERENCES `hilos_analytics_accept_language` (`id`) ON DELETE SET NULL;

ALTER TABLE `hilos_analytics_api_request`
    DROP FOREIGN KEY `fk_ha_api_user_agent`,
    DROP FOREIGN KEY `fk_ha_api_accept_language`,
    DROP KEY `idx_ha_api_user_agent`,
    DROP KEY `idx_ha_api_accept_language`,
    DROP COLUMN `ipv4`,
    DROP COLUMN `ipv6`,
    DROP COLUMN `user_agent_id`,
    DROP COLUMN `accept_language_id`;

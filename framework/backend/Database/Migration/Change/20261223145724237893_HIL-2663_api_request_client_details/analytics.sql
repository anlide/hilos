ALTER TABLE `hilos_analytics_api_request`
    ADD COLUMN `ipv4` INT UNSIGNED DEFAULT NULL,
    ADD COLUMN `ipv6` BINARY(16) DEFAULT NULL,
    ADD COLUMN `user_agent_id` BIGINT UNSIGNED DEFAULT NULL,
    ADD COLUMN `accept_language_id` BIGINT UNSIGNED DEFAULT NULL,
    ADD KEY `idx_ha_api_user_agent` (`user_agent_id`),
    ADD KEY `idx_ha_api_accept_language` (`accept_language_id`),
    ADD CONSTRAINT `fk_ha_api_user_agent` FOREIGN KEY (`user_agent_id`) REFERENCES `hilos_analytics_user_agent` (`id`) ON DELETE SET NULL,
    ADD CONSTRAINT `fk_ha_api_accept_language` FOREIGN KEY (`accept_language_id`) REFERENCES `hilos_analytics_accept_language` (`id`) ON DELETE SET NULL;

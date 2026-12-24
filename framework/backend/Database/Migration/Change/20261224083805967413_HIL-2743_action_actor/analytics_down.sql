ALTER TABLE `hilos_analytics_person_event`
    DROP KEY `uk_ha_person_event_action_key`,
    DROP COLUMN `action_key`;

ALTER TABLE `hilos_analytics_user_action`
    DROP KEY `idx_ha_user_action_page_key`,
    DROP COLUMN `page_key`;

DROP TABLE `hilos_analytics_user_action_actor`;

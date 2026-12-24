-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261224083805967413_HIL-2743_action_actor","unit":"analytics","upSha256":"34cb55f090dadc70fe5facb222609b445d7dfc8e50bc0afce9b227e8061b24ff","downSha256":"49dcd1f5610123b318842a42c3b9ae9cb2014b044cb136a1391effa487d315a4"}],"upSha256":"34cb55f090dadc70fe5facb222609b445d7dfc8e50bc0afce9b227e8061b24ff","downSha256":"49dcd1f5610123b318842a42c3b9ae9cb2014b044cb136a1391effa487d315a4"}
CREATE TABLE `hilos_analytics_user_action_actor` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `action_key` BINARY(16) NOT NULL,
    `actor_kind` VARCHAR(16) NOT NULL,
    `user_id` BIGINT UNSIGNED DEFAULT NULL,
    `subject_user_id` BIGINT UNSIGNED DEFAULT NULL,
    `created_ts` BIGINT NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_user_action_actor_key` (`action_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE `hilos_analytics_user_action`
    ADD COLUMN `page_key` BINARY(16) DEFAULT NULL,
    ADD KEY `idx_ha_user_action_page_key` (`page_key`, `ws_connection_id`);

ALTER TABLE `hilos_analytics_person_event`
    ADD COLUMN `action_key` BINARY(16) DEFAULT NULL,
    ADD UNIQUE KEY `uk_ha_person_event_action_key` (`action_key`);

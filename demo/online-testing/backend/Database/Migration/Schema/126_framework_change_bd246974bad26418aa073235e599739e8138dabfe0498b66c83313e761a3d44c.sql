-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261222121537514216_HIL-2662_browser_entry","unit":"analytics","upSha256":"6fa7028a22c64b4bd6778eaf73f1f268dc5323387932fd409574a8748bbc9f93","downSha256":"0c3bbf55038da3230eb99f81293a5390bb04447ca00c0bf9d476c4ae4d956976"}],"upSha256":"6fa7028a22c64b4bd6778eaf73f1f268dc5323387932fd409574a8748bbc9f93","downSha256":"0c3bbf55038da3230eb99f81293a5390bb04447ca00c0bf9d476c4ae4d956976"}
CREATE TABLE `hilos_analytics_browser_entry` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `entry_key` BINARY(16) NOT NULL,
    `ws_connection_id` BIGINT UNSIGNED NOT NULL,
    `created_ts` BIGINT NOT NULL,
    `referrer_domain` VARCHAR(253) DEFAULT NULL,
    `utm_source` VARCHAR(255) DEFAULT NULL,
    `utm_medium` VARCHAR(255) DEFAULT NULL,
    `utm_campaign` VARCHAR(255) DEFAULT NULL,
    `utm_term` VARCHAR(255) DEFAULT NULL,
    `utm_content` VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_browser_entry_key` (`entry_key`),
    KEY `idx_ha_browser_entry_conn_ts` (`ws_connection_id`, `created_ts`),
    CONSTRAINT `fk_ha_browser_entry_conn` FOREIGN KEY (`ws_connection_id`) REFERENCES `hilos_analytics_ws_connection` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

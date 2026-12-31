-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261229184109878189_HIL-2750_visit_user_trace","unit":"analytics","upSha256":"fd723b7d6d823258ccf524fc57682d95fe758c5a4644a907acd410cc357f2402","downSha256":"2ed3c0e8faceb7a3c7ead1241ccf2eaacf243c518d06e57a00bff5eee8820a83"}],"upSha256":"fd723b7d6d823258ccf524fc57682d95fe758c5a4644a907acd410cc357f2402","downSha256":"2ed3c0e8faceb7a3c7ead1241ccf2eaacf243c518d06e57a00bff5eee8820a83"}
ALTER TABLE `hilos_analytics_visit_snapshot`
    ADD COLUMN `user_trace_count` BIGINT UNSIGNED NULL DEFAULT NULL;

CREATE TABLE `hilos_analytics_visit_user_trace` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `snapshot_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ha_visit_user_trace` (`snapshot_id`, `user_id`),
    CONSTRAINT `fk_ha_visit_user_trace_snapshot` FOREIGN KEY (`snapshot_id`) REFERENCES `hilos_analytics_visit_snapshot` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261229184109878189_HIL-2750_visit_user_trace","unit":"analytics","upSha256":"fd723b7d6d823258ccf524fc57682d95fe758c5a4644a907acd410cc357f2402","downSha256":"2ed3c0e8faceb7a3c7ead1241ccf2eaacf243c518d06e57a00bff5eee8820a83"}],"upSha256":"fd723b7d6d823258ccf524fc57682d95fe758c5a4644a907acd410cc357f2402","downSha256":"2ed3c0e8faceb7a3c7ead1241ccf2eaacf243c518d06e57a00bff5eee8820a83"}
DROP TABLE IF EXISTS `hilos_analytics_visit_user_trace`;

ALTER TABLE `hilos_analytics_visit_snapshot`
    DROP COLUMN `user_trace_count`;

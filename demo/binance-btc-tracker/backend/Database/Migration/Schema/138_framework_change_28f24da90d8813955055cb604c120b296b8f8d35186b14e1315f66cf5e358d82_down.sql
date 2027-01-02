-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20270101111806495239_HIL-2845_journal_progress","unit":"analytics","upSha256":"bc15bfb35b29f8b3011524ddfa202754fda04b0c276376d50536afd7d77b6ee9","downSha256":"c3fbc050db79bed010945004ab96b83200eb6ee4493cc7290edd6b9f6f45c6b6"}],"upSha256":"bc15bfb35b29f8b3011524ddfa202754fda04b0c276376d50536afd7d77b6ee9","downSha256":"c3fbc050db79bed010945004ab96b83200eb6ee4493cc7290edd6b9f6f45c6b6"}
ALTER TABLE `hilos_analytics_visit_head`
    DROP COLUMN `through_loss_id`;

DROP TABLE IF EXISTS `hilos_analytics_journal_progress`;

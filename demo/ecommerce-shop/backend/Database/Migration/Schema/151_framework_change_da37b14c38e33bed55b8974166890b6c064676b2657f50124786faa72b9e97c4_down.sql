-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261227184204442335_HIL-2748_visit_evidence","unit":"analytics","upSha256":"d232408397581d32cd4f23fa561c4bae7b9d72ce01abcb885517cb30dba63cd7","downSha256":"c55429dab963868cc7078011bd3d4b15361a334a3463e263e841134b362f2276"}],"upSha256":"d232408397581d32cd4f23fa561c4bae7b9d72ce01abcb885517cb30dba63cd7","downSha256":"c55429dab963868cc7078011bd3d4b15361a334a3463e263e841134b362f2276"}
DROP TABLE IF EXISTS `hilos_analytics_visit_hold`;

ALTER TABLE `hilos_analytics_visit_anchor`
    DROP COLUMN `last_present_ts`,
    DROP COLUMN `started_ts`;

ALTER TABLE `hilos_analytics_visit_head`
    DROP COLUMN `restore_freeze_id`,
    DROP COLUMN `restore_attempt_id`;

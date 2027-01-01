-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261231100349422743_HIL-2844_visit_slice","unit":"analytics","upSha256":"90be30364d3760f0f40bc35a66334f60014206f43067ec44d09e312f86efd33a","downSha256":"b4acfa040cd7f0a5fbd10518837be68cac230061892c4d9e42554517f37cbf8f"}],"upSha256":"90be30364d3760f0f40bc35a66334f60014206f43067ec44d09e312f86efd33a","downSha256":"b4acfa040cd7f0a5fbd10518837be68cac230061892c4d9e42554517f37cbf8f"}
DROP TABLE IF EXISTS `hilos_analytics_visit_slice`;

ALTER TABLE `hilos_analytics_visit_snapshot`
    DROP COLUMN `cube_slice_count`;

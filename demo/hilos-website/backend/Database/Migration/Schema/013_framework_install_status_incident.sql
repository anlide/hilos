-- hilos-framework: {"format":1,"kind":"install","units":["status_incident"],"parts":[{"changeId":"20261023115508508976_HIL-1688_status_machine","unit":"status_incident","upSha256":"503666fbd66cfb715bd36ba0d8a37d27b934f0637c2e7fae0b16cf2128183109","downSha256":"5a90a8f3305d729279f7e117a8e7cd451fb761515549f258347d5346e88e485b"},{"changeId":"20261029183938100830_HIL-1693_status_history_order","unit":"status_incident","upSha256":"c0a9bfcc98e26b298f332818e8c74de6cea14c326b51554375341d9f1c56913c","downSha256":"424a81000db5f82d592a1b7b246ae94391ee78b04194f47aa977253fb44865ca"},{"changeId":"20261109203922000000_HIL-1928_status_signed_moments","unit":"status_incident","upSha256":"27f8f36b944a71aa9dfaab4a67950dffba60bd36090a8a0657acf1ab56745e2a","downSha256":"624c772d2c009ec02ea5318f6d4d801f3d0d97449751ab0b199443f755384b80"}],"upSha256":"49513613311a5ea818dd048096d1a47c1a8794fd00c8b1b1e2badfaddc2df336","downSha256":"5a90a8f3305d729279f7e117a8e7cd451fb761515549f258347d5346e88e485b"}
-- Durable candidate and public incident history of the Status machine (HIL-1688).
CREATE TABLE `hilos_status_incident` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `component_key` VARCHAR(128) NOT NULL,
    `component_name` VARCHAR(255) NOT NULL,
    `active_component_key` VARCHAR(128) NULL DEFAULT NULL,
    `severity` VARCHAR(32) NOT NULL,
    `peak_severity` VARCHAR(32) NULL DEFAULT NULL,
    `detected_at` BIGINT NOT NULL,
    `publish_at` BIGINT NOT NULL,
    `published_at` BIGINT NULL DEFAULT NULL,
    `suppressed_at` BIGINT NULL DEFAULT NULL,
    `resolved_at` BIGINT NULL DEFAULT NULL,
    `outcome` VARCHAR(32) NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_status_incident_active_component` (`active_component_key`),
    KEY `idx_status_incident_component_detected` (`component_key`, `detected_at` DESC, `id` DESC),
    KEY `idx_status_incident_detected` (`detected_at` DESC, `id` DESC),
    KEY `idx_status_incident_published` (`published_at`, `id`),
    KEY `idx_status_incident_resolved` (`resolved_at`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

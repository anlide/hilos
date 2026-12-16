-- hilos-framework: {"format":1,"kind":"install","units":["contact"],"parts":[{"changeId":"20261211052049064568_HIL-2488_add_contacts","unit":"contact","upSha256":"363a5d9cd9e58ca050589bd088a2577d8d5cb771a73f094df09c73b94d36c65c","downSha256":"a54f08462b8e3328347186277de321f94b8e512c98c6173ebc7c6c2bb8f0a48f"}],"upSha256":"363a5d9cd9e58ca050589bd088a2577d8d5cb771a73f094df09c73b94d36c65c","downSha256":"a54f08462b8e3328347186277de321f94b8e512c98c6173ebc7c6c2bb8f0a48f"}
CREATE TABLE `hilos_contact` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `block_id` INT UNSIGNED NOT NULL,
    `type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `label` VARCHAR(255) NULL DEFAULT NULL,
    `value` VARCHAR(2048) NOT NULL,
    `position` INT UNSIGNED NOT NULL,
    `visible` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_contact_block_position` (`block_id`, `position`, `id`),
    CONSTRAINT `fk_contact_block` FOREIGN KEY (`block_id`)
        REFERENCES `hilos_contact_block` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- hilos-framework: {"format":1,"kind":"install","units":["contact_block"],"parts":[{"changeId":"20261211052049064568_HIL-2488_add_contacts","unit":"contact_block","upSha256":"f2688858a64ef6bdb3d07c0d09ca289816571c491fa957c52853168f8cf952aa","downSha256":"44e260905f871f23d00ef592342922b36d7d87fb357e6be4e2d752ebaf9af4b3"}],"upSha256":"f2688858a64ef6bdb3d07c0d09ca289816571c491fa957c52853168f8cf952aa","downSha256":"44e260905f871f23d00ef592342922b36d7d87fb357e6be4e2d752ebaf9af4b3"}
CREATE TABLE `hilos_contact_block` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(255) NOT NULL,
    `description` VARCHAR(500) NULL DEFAULT NULL,
    `position` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_contact_block_position` (`position`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

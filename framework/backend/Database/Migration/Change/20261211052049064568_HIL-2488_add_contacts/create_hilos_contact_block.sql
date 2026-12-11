CREATE TABLE `hilos_contact_block` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `title` VARCHAR(255) NOT NULL,
    `description` VARCHAR(500) NULL DEFAULT NULL,
    `position` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_contact_block_position` (`position`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

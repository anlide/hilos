-- Migration: Record the product creation moment in epoch milliseconds.
-- Existing products use their last edit, the earliest known moment.

ALTER TABLE `product` ADD COLUMN `created_at` BIGINT NOT NULL DEFAULT 0 AFTER `changed_at`;
UPDATE `product` SET `created_at` = `changed_at`;
ALTER TABLE `product` ALTER COLUMN `created_at` DROP DEFAULT;

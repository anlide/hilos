ALTER TABLE `product`
    ADD COLUMN IF NOT EXISTS `stock_units` BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `price`;

UPDATE `product`
LEFT JOIN (
    SELECT `product_id`, SUM(`units`) AS `total`
    FROM `product_warehouse_stock`
    GROUP BY `product_id`
) AS `stock` ON `stock`.`product_id` = `product`.`id`
SET `product`.`stock_units` = COALESCE(`stock`.`total`, 0);

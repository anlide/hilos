-- valid from migration #139
-- writes product: stock_units
CREATE TRIGGER `shop_product_stock_units_after_delete` AFTER DELETE ON `product_warehouse_stock`
FOR EACH ROW BEGIN
    UPDATE `product` SET `stock_units` = `stock_units` - OLD.`units` WHERE `id` = OLD.`product_id`;
END;

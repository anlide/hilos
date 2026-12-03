-- valid from migration #139
-- writes product: stock_units
CREATE TRIGGER `shop_product_stock_units_after_insert` AFTER INSERT ON `product_warehouse_stock`
FOR EACH ROW BEGIN
    UPDATE `product` SET `stock_units` = `stock_units` + NEW.`units` WHERE `id` = NEW.`product_id`;
END;

-- valid from migration #139
-- writes product: stock_units
CREATE TRIGGER `shop_product_stock_units_after_update` AFTER UPDATE ON `product_warehouse_stock`
FOR EACH ROW BEGIN
    IF NEW.`product_id` = OLD.`product_id` THEN
        UPDATE `product` SET `stock_units` = `stock_units` + NEW.`units` - OLD.`units` WHERE `id` = NEW.`product_id`;
    ELSE
        UPDATE `product` SET `stock_units` = `stock_units` - OLD.`units` WHERE `id` = OLD.`product_id`;
        UPDATE `product` SET `stock_units` = `stock_units` + NEW.`units` WHERE `id` = NEW.`product_id`;
    END IF;
END;

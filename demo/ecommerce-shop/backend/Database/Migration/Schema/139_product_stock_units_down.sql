DROP TRIGGER IF EXISTS `shop_product_stock_units_after_insert`;
DROP TRIGGER IF EXISTS `shop_product_stock_units_after_update`;
DROP TRIGGER IF EXISTS `shop_product_stock_units_after_delete`;
DROP TRIGGER IF EXISTS `hilos_cl_product_after_update`;
DROP TRIGGER IF EXISTS `hilos_cl_product_after_delete`;

ALTER TABLE `product` DROP COLUMN IF EXISTS `stock_units`;

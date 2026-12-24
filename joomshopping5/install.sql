-- Added once: a repeated installation (or one after an uninstall, which keeps the payment records)
-- does not add the payment method again
INSERT INTO `#__jshopping_payment_method`
	(`payment_code`, `payment_class`, `payment_publish`, `payment_ordering`, `payment_params`, `payment_type`,
	 `price`, `price_type`, `tax_id`, `show_descr_in_email`, `name_en-GB`, `name_de-DE`,
	 `order_description`, `description_en-GB`, `description_de-DE`)
SELECT 'PaynetEasy sale form', 'pm_payneteasy_saleform', 0, 0, '', 2, 0.00, 1, -1, 0, 'PaynetEasy sale form', 'PaynetEasy sale form', '', '', ''
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `#__jshopping_payment_method` WHERE `payment_class` = 'pm_payneteasy_saleform')
;

-- Added once: a repeated installation does not add the payment method again
INSERT INTO `#__jshopping_payment_method`
	(`payment_code`, `payment_class`, `payment_publish`, `payment_ordering`, `payment_params`, `payment_type`,
	 `price`, `price_type`, `tax_id`, `show_descr_in_email`, `name_en-GB`, `name_de-DE`,
	 `order_description`, `description_en-GB`, `description_de-DE`)
SELECT 'PaynetEasy sale', 'pm_payneteasy_sale', 0, 0, '', 2, 0.00, 1, -1, 0, 'PaynetEasy sale', 'PaynetEasy sale', '', '', ''
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `#__jshopping_payment_method` WHERE `payment_class` = 'pm_payneteasy_sale')
;

-- Kept on uninstall: created only when it does not exist yet
CREATE TABLE IF NOT EXISTS `#__jshopping_payment_method_payneteasy`
(
    `client_id`             VARCHAR(30) PRIMARY KEY,
    `paynet_id`             VARCHAR(30),
    `payment_status`        VARCHAR(15),
    `transaction_status`    VARCHAR(15),
    `unknown_since`         INT UNSIGNED NULL,
    INDEX(`paynet_id`)
);

-- Short windows of the gateway status requests (at most one per order in 3 seconds). An update of the
-- plugin does not run this file: the plugin creates the table when it is missing
CREATE TABLE IF NOT EXISTS `#__jshopping_payment_method_payneteasy_window`
(
    `wkey`                  VARCHAR(64) NOT NULL PRIMARY KEY,
    `asked`                 BIGINT UNSIGNED NOT NULL
);
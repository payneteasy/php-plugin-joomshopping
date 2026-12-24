-- The table of payment records (#__jshopping_payment_method_payneteasy) is not dropped: the orders
-- paid with the plugin keep their payment ids, and a new installation uses it again
DELETE FROM `#__jshopping_payment_method` WHERE `payment_class`         = 'pm_payneteasy_saleform';

DELETE FROM `#__jshopping_payment_method` WHERE `payment_class`         = 'pm_payneteasy_sale';


-- Short windows of the gateway status requests: nothing to keep
DROP TABLE IF EXISTS `#__jshopping_payment_method_payneteasy_window`;

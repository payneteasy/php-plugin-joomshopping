<?php

defined('_JEXEC') or die();

define ('_JSHOP_PAYNETEASY_END_POINT',                      'End point ID');
define ('_JSHOP_PAYNETEASY_END_POINT_DESCRIPTION',          'End point for PaynetEasy gateway.');
define ('_JSHOP_PAYNETEASY_LOGIN',                          'Merchant login');
define ('_JSHOP_PAYNETEASY_LOGIN_DESCRIPTION',              'Merchant login for PaynetEasy.');
define ('_JSHOP_PAYNETEASY_SIGNING_KEY',                    'Signing key');
define ('_JSHOP_PAYNETEASY_SIGNING_KEY_DESCRIPTION',        'Merchant key for gateway queries sign.');
define ('_JSHOP_PAYNETEASY_GATEWAY_MODE',                   'Gateway mode');
define ('_JSHOP_PAYNETEASY_GATEWAY_MODE_DESCRIPTION',       'Gateway mode');
define ('_JSHOP_PAYNETEASY_SANDBOX_GATEWAY',                'Sandbox gateway URL');
define ('_JSHOP_PAYNETEASY_SANDBOX_GATEWAY_DESCRIPTION',    'Sandbox gateway URL.');
define ('_JSHOP_PAYNETEASY_PRODUCTION_GATEWAY',             'Production gateway URL');
define ('_JSHOP_PAYNETEASY_PRODUCTION_GATEWAY_DESCRIPTION', 'Production gateway URL.');
define ('_JSHOP_PAYNETEASY_SITE_URL',                       'Site address');
define ('_JSHOP_PAYNETEASY_SITE_URL_DESCRIPTION',           'Address of the shop (for example https://shop.example.com/). The return and callback URLs sent to the gateway are built from it.');

define ('_JSHOP_PAYNETEASY_INSERT_CREDIT_CARD_DATA',        'Insert your credit card data');
define ('_JSHOP_PAYNETEASY_CREDIT_CARD_OWNER',              'Credit card owner');
define ('_JSHOP_PAYNETEASY_CREDIT_CARD_NUMBER',             'Credit card number');
define ('_JSHOP_PAYNETEASY_CREDIT_CARD_EXPIRE_MONTH',       'Credit card expire month');
define ('_JSHOP_PAYNETEASY_CREDIT_CARD_EXPIRE_YEAR',        'Credit card expire year');
define ('_JSHOP_PAYNETEASY_CREDIT_CARD_CVV2',               'Credit card CVV2');
define ('_JSHOP_PAYNETEASY_CARD_AFTER_CONFIRM',             'The card details are entered after the order is confirmed.');
define ('_JSHOP_PAYNETEASY_CARD_INVALID',                   'Check the card details and try again.');
define ('_JSHOP_PAYNETEASY_PAY',                            'Pay');

define ('_JSHOP_PAYNETEASY_SHOPPING_IN',                    'Shopping in');
define ('_JSHOP_PAYNETEASY_ORDER_ID',                       'Order ID');

define('_JSHOP_PAYNETEASY_PAYMENT_PROCESSING',              'Please wait, your payment is being processed...');
define('_JSHOP_PAYNETEASY_PAGE_REFRESH',                    'This page refreshes automatically...');
define('_JSHOP_PAYNETEASY_NEXT_REFRESH',                    'Next time it will refresh in');
define('_JSHOP_PAYNETEASY_SECONDS',                         'sec.');
define('_JSHOP_PAYNETEASY_PENDING_STATUS_ERROR',            'Default order status must match "order status for pending payments" in payment module settings');
define('_JSHOP_PAYNETEASY_PAYMENT_NOT_PASSED',              'Payment not passed');
define('_JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED',             'The payment could not be started. Please try again or choose another payment method.');
define('_JSHOP_PAYNETEASY_PAYMENT_DECLINED',                'Payment declined');
define('_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN',                 'The payment result is not known yet. Please contact the store before paying again.');
define('_JSHOP_PAYNETEASY_ORDER_PROCESSED',                 'The order has already been processed.');
define('_JSHOP_PAYNETEASY_CUSTOMER_DATA_INVALID',         'The payment cannot be started: the order needs a phone number, a postcode, an address (up to 50 characters) and a city. Please contact the store.');

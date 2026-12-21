<?php

defined('_JEXEC') or die();

jimport('joomla.log.log');

require_once JPATH_ROOT . '/components/vendor/autoload.php';
require_once __DIR__ . '/payment_aggregate.php';
require_once __DIR__ . '/payment_state.php';

use PaynetEasy\PaynetEasyApi\PaymentData\QueryConfig;

/**
 * Class pm_pay2pay
 */
abstract class pm_payneteasy_abstract extends PaymentRoot
{
    /**
     * Payment status of a sale whose result is not known (no answer from the gateway)
     * or approved for another amount: the order is left as it is and no new sale starts.
     */
    const STATUS_UNKNOWN = 'unknown';

    /**
     * Seconds after which a card sale without an answer no longer stops a new payment of the order
     */
    const UNKNOWN_TTL = 1800;

    /**
     * TRUE when the gateway could not be asked about the payment while a gateway
     * notification was processed: the notification is answered with an error,
     * so the gateway may send it again.
     *
     * @var boolean
     */
    protected $retryNotification = false;

    /**
     * TRUE when the sale was not sent because the customer data did not pass the checks.
     *
     * @var boolean
     */
    protected $saleRefused = false;

    /**
     * TRUE if the card sale was sent and got no answer: its result is not known
     *
     * @var boolean
     */
    protected $saleUnknown = false;

    /**
     * Payment aggregate class
     *
     * @var string
     */
    static protected $aggregateClass;

    /**
     * Default payment plugin parameters
     *
     * @var array
     */
    static protected $defaultParams = array
    (
        'end_point'                     => '',
        'login'                         => '',
        'production_gateway'            => '',
        'sandbox_gateway'               => '',
        'signing_key'                   => '',
        'gateway_mode'                  => '',
        'transaction_end_status'        => '',
        'transaction_pending_status'    => '',
        'transaction_failed_status'     => '',
        'site_url'                      => ''
    );

    /**
     * Payment plugin config of the current request: the site address for the URLs comes from it
     *
     * @var array
     */
    protected $activeConfig = array();

    /**
     * Gateway mode list
     *
     * @var array
     */
    static protected $gatewayModeList = array
    (
        array
        (
            'text'  => 'Sandbox',
            'value' => QueryConfig::GATEWAY_MODE_SANDBOX
        ),
        array
        (
            'text'  => 'Production',
            'value' => QueryConfig::GATEWAY_MODE_PRODUCTION
        )
    );

    /**
     * Load language file
     */
    public function __construct()
    {
        if (empty(static::$aggregateClass))
        {
            throw new RuntimeException('aggregateClass can not be empty');
        }

        $this->loadLanguageFile();
    }

    /**
     * Display payment plugin parameters in admin interface
     *
     * @param       array       $savedParams         Saved payment plugin config
     */
    public function showAdminFormParams($savedParams)
    {
        if (empty($savedParams))
        {
            $params = static::$defaultParams;
        }
        else
        {
            $params = array_merge(static::$defaultParams, $savedParams);
        }

        $orderStatusList = JModelLegacy::getInstance('orders', 'JshoppingModel')
                                ->getAllOrderStatus();

        // The address of the site, as the administrator opens it: the return and callback
        // URLs are built from it, not from the address of a customer request
        if (trim((string) $params['site_url']) === '')
        {
            $params['site_url'] = JURI::root();
        }

        // The form keeps the signing key encrypted and never shows it
        $savedKey = (string) (self::withSigningKey($params)['signing_key'] ?? '');
        $params['signing_key'] = $savedKey === '' ? '' : 'enc:' . self::encryptKey($savedKey);
        $keySaved = $savedKey !== '';

        $gatewayModeList = static::$gatewayModeList;

        require_once __DIR__ . '/admin_params_form.php';
    }

    /**
     * Show additional fields in payment form
     *
     * @param       array       $paymentParams              Payment plugin config
     * @param       array       $paymentMethodConfig        Payment method config
     */
    public function showPaymentForm($paymentParams, $paymentMethodConfig)
    {
        $paymentPluginClass = $this->getPaymentPluginClass();

        require_once __DIR__ . '/payment_form.php';
    }

    /**
     * Start payment
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    public function showEndForm($paymentConfig, $order)
    {
        $this->useConfig($paymentConfig);

        if ($order->order_status != $paymentConfig['transaction_pending_status'])
        {
            $this->showError(_JSHOP_PAYNETEASY_PENDING_STATUS_ERROR);
            return;
        }

        // A sale whose result is not known may have been paid: no new payment form
        $state = clone $order;
        $this->loadPaymentStatus($state);
        $this->resolveUnknownMark($state);
        if ($state->transaction_status === self::STATUS_UNKNOWN)
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        $response = $this->startSale($paymentConfig, $order);

        // No answer from the gateway: startSale() has shown the message already
        if (!$response)
        {
            return;
        }

        $redirectUrl = (string) $response->getRedirectUrl();
        if ($redirectUrl === '')
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED);
            return;
        }

        $this->redirect($redirectUrl);
    }

    /**
     * Normalize input parameters
     *
     * @param       array           $paymentParams      Payment plugin config
     *
     * @return      array                               Normalized input parameters
     */
    public function getUrlParams($paymentParams)
    {
        $input                       = JFactory::$application->input;

        return array
        (
            // Array values (order_id[]=1, hash[]=x) are ignored
            'order_id'          => is_scalar($orderId = $input->getInt('order_id', null)) ? $orderId : null,
            // The return and callback URLs carry the order hash: JoomShopping
            // rejects a request for an order with another hash
            'hash'              => is_scalar($hash = $input->getString('hash', '')) ? $hash : '',
            'checkHash'         => 1,
            'checkReturnParams' => 1
        );
    }

    /**
     * Called by JoomShopping before it cancels an order (act=cancel). The core
     * cancels before it checks the order hash, so the plugin checks it here:
     * only a cancel link of this order (with its hash) cancels it, and a paid
     * order is never cancelled this way.
     *
     * @param       array           $pmconfigs          Payment plugin config
     * @param       OrderTable      $order              Order
     * @param       mixed           $pm_method          Payment method
     */
    public function beforeCancel($pmconfigs, $order, $pm_method)
    {
        $hash = \JFactory::getApplication()->input->getString('hash', '');
        $hash = is_scalar($hash) ? (string) $hash : '';

        $probe = clone $order;
        $this->loadPaymentStatus($probe);

        $paidStatus = (int) ($pmconfigs['transaction_end_status'] ?? 0);
        $isPaid     = $probe->transaction_status === 'approved'
                   || ($paidStatus > 0 && (int) $order->order_status === $paidStatus);

        // A payment whose result is not known may have been approved: the order is not
        // cancelled, the gateway notification decides
        $isOpen = $probe->transaction_status === self::STATUS_UNKNOWN;

        if ((string) $order->order_hash === '' || !hash_equals((string) $order->order_hash, $hash) || $isPaid || $isOpen)
        {
            if (function_exists('saveToLog')) saveToLog('payment.log', 'PaynetEasy: cancel of order ' . (int) $order->order_id
                . ($isPaid ? ' refused, the order is paid' : ($isOpen ? ' refused, the payment result is not known' : ' refused, wrong order hash')));
            \JFactory::getApplication()->redirect(\JUri::root());
        }
    }

    /**
     * Finish payment
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     * @param       string          $action             Checkout action (notify, return, cancel)
     *
     * @return      array                               [<check_result_code>, <check_result_message>]
     */
    public function checkTransaction($paymentParams, $order, $action)
    {
        $this->useConfig($paymentParams);

        // The customer return and the gateway notification may come together: one
        // request at a time checks and changes the order
        if (!$this->lockOrderResult($order))
        {
            $this->retryNotification = true;
            // Another request checks the order now: the result may come, the customer is not told it failed
            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        // Also for an order that is paid or cancelled already
        $probe = clone $order;
        $this->loadPaymentStatus($probe);
        $this->noteForeignApproval($probe);

        if ($result = $this->processedOrderResult($paymentParams, $order))
        {
            return $result;
        }

        $this->loadPaymentStatus($order);

        // The customer return and the gateway callback both land here. Once the
        // payment is approved, a later call must not change the order: the
        // library rejects it as already finished, which used to cancel a paid order.
        if ($order->transaction_status === 'approved')
        {
            return array(1, '');
        }

        $this->adoptPaynetId($order);

        try
        {
            $response = $this->getPaymentAggregate($paymentParams)
                ->finishSale($order, $_REQUEST);
        }
        catch (Exception $e)
        {
            $this->logException($e);
            $this->savePaymentStatus($order, true);

            // Notification data that did not pass the validation is not repeated; a gateway or network
            // error is, and so is a status the gateway does not confirm yet (the status request failed,
            // or the gateway does not report the payment as approved yet)
            $temporary = self::isTemporaryFailure($e);
            $this->retryNotification = $temporary || !($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException);

            // An error is not a decline: leave the order status unchanged. Only data that did not
            // pass the checks says that this request is not a payment result; otherwise the
            // payment may exist
            return array(0, $e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException && !$temporary
                ? _JSHOP_PAYNETEASY_PAYMENT_NOT_PASSED : _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        $this->savePaymentStatus($order, true);

        if ($response->isApproved())
        {
            return array(1, '');
        }
        else
        {
            return array(3, _JSHOP_PAYNETEASY_PAYMENT_DECLINED);
        }
    }

    /**
     * Start sale
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    protected function startSale($paymentConfig, jshopOrder $order, array $card = array())
    {
        $this->useConfig($paymentConfig);

        try
        {
            $aggregate = $this->getPaymentAggregate($paymentConfig);
            if (!empty($card))
            {
                $aggregate->setCreditCard($card);
            }
            $response = $aggregate->startSale($order, $this->getReturnUrl($order), $this->getCallbackUrl($order));
        }
        catch (Exception $e)
        {
            $this->logException($e);

            // The request may have reached the gateway: a network error or timeout after the
            // connection, an empty answer, or an answer that did not pass the checks of the
            // library. The sale may have been made: the order is left as it is and no new sale
            // is started for it; a signed gateway notification can still attach the payment
            // (checkTransaction).
            $requestMade = isset($aggregate) && $aggregate->wasRequestMade();

            if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\RequestException)
            {
                // The gateway client knows when the connection was never ready
                $requestMade = $e->isConnected();
            }
            elseif ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ResponseException)
            {
                $requestMade = true;
            }

            // Only the plain error of a gateway answer (error, decline) is a final result
            if (    $requestMade
                &&  get_class($e) !== \PaynetEasy\PaynetEasyApi\Exception\PaynetException::class)
            {
                // The time is written before and after the status: a mark of this sale never
                // keeps the time of an earlier attempt
                $clientId = $order->order_number;
                $this->stampUnknown($clientId);
                $order->transaction_status = self::STATUS_UNKNOWN;
                $this->savePaymentStatus($order);
                $this->stampUnknown($clientId);
                $this->saleUnknown = true;
                $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);

                return;
            }

            // The request did not leave (no connection): the order is kept and can be paid again
            if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\RequestException)
            {
                $this->saleRefused = true;
                $this->showError(_JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED);

                return;
            }

            // The customer data did not pass the checks of the library (e.g. no phone or
            // postcode): nothing was sent, the order is kept and the customer is told why
            if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException)
            {
                $this->saleRefused = true;
                $this->showError(_JSHOP_PAYNETEASY_CUSTOMER_DATA_INVALID);

                return;
            }

            $this->savePaymentStatus($order);
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED);
            $this->cancelOrder($order);

            return;
        }

        $this->savePaymentStatus($order);

        return $response;
    }


    /**
     * Updates payment status
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    protected function updatePaymentStatus($paymentConfig, $order)
    {
        $this->useConfig($paymentConfig);

        $this->loadPaymentStatus($order);

        // A card sale of this order got no answer: it may have been made. Nothing is asked
        // and nothing is offered: the customer is told that the result is not known yet
        if ($order->transaction_status === self::STATUS_UNKNOWN)
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        // The gateway order id saved before the status request
        $storedPaynetId = $order->paynet_order_id;

        try
        {
            $response = $this
                ->getPaymentAggregate($paymentConfig)
                ->updateStatus($order);
        }
        catch (Exception $e)
        {
            $this->logException($e);
            $this->savePaymentStatus($order, true);
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);

            // A failed status check is not a decline: the order is left as it is, the payment may exist
            return;
        }

        // An answer about another transaction does not change the order
        if (!$this->isStatusOfTransaction($response, $order, $storedPaynetId))
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        if ($response->isProcessing())
        {
            // The bank asks for 3-D Secure: its page comes in the status answer and
            // sends the customer to the return URL when it is passed
            if ($response->hasHtml())
            {
                $this->showGatewayHtml($response->getHtml());
                return;
            }

            $this->showPaymentStatusUpdater($order);
            return;
        }

        // Only an approved or declined answer changes the order; any other answer leaves it as it is
        if (!$response->isApproved() && !$response->isDeclined())
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        // An approval for another amount or currency does not pay the order
        if ($response->isApproved() && !$this->isAmountOfOrder($response, $order))
        {
            $this->logAmountMismatch($order);
            $order->transaction_status = self::STATUS_UNKNOWN;
            $this->savePaymentStatus($order, true);
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        $this->savePaymentStatus($order, true);

        if ($response->isApproved())
        {
            $this->finishOrder($order);
        }
        else
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_DECLINED);
            $this->cancelOrder($order);
        }
    }

    /**
     * Checks that the gateway answer belongs to the transaction of the order
     *
     * @param       mixed           $response           Gateway response
     * @param       jshopOrder      $order              Joomla order
     * @param       string          $storedPaynetId     Gateway order id saved before the status request
     *
     * @return      boolean
     */
    protected function isStatusOfTransaction($response, jshopOrder $order, $storedPaynetId)
    {
        if (!($response instanceof \PaynetEasy\PaynetEasyApi\Transport\Response))
        {
            return false;
        }

        if ((string) $response->getPaymentClientId() !== (string) $order->order_number)
        {
            return false;
        }

        return empty($storedPaynetId) || (string) $response->getPaymentPaynetId() === (string) $storedPaynetId;
    }

    /**
     * Get aggregate for order processing
     *
     * @param       array       $paymentConfig      Payment plugin config
     *
     * @return      PaynetEasy\PaynetEasyApi\AbstractPaymentAggregate
     */
    protected function getPaymentAggregate(array $paymentConfig)
    {
        static $paynetProcessorAggregate = null;

        if (!$paynetProcessorAggregate)
        {
            $paynetProcessorAggregate = new static::$aggregateClass(self::withSigningKey($paymentConfig));
        }

        return $paynetProcessorAggregate;
    }

    /**
     * Save payment status to DB
     *
     * @param       jshopOrder      $order      Joomla order
     */
    protected function savePaymentStatus(jshopOrder $order, $alreadyExists = false)
    {
        $paymentStatus = JTable::getInstance('paymentState', 'jshop');

        $paymentStatus->client_id             = $order->order_number;
        $paymentStatus->paynet_id             = $order->paynet_order_id;
        $paymentStatus->payment_status        = $order->payment_status;
        $paymentStatus->transaction_status    = $order->transaction_status;

        unset
        (
            $order->order_number,
            $order->paynet_order_id,
            $order->payment_status,
            $order->transaction_status
        );

        // The row of an order exists after its first sale: a new sale replaces it (also with the
        // empty fields), a later status change updates the fields that are set
        $db = JFactory::getDbo();
        $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
            . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote($paymentStatus->client_id));

        if ((int) $db->loadResult() > 0)
        {
            $paymentStatus->store(!$alreadyExists);
        }
        else
        {
            $paymentStatus->create();
        }
    }

    /**
     * Load payment status from DB
     *
     * @param       jshopOrder      $order      Joomla order
     */
    protected function loadPaymentStatus(jshopOrder $order)
    {
        $paymentStatus = JTable::getInstance('paymentState', 'jshop');
        $paymentStatus->load($order->order_number);

        $order->paynet_order_id     = $paymentStatus->paynet_id;
        $order->payment_status      = $paymentStatus->payment_status;
        $order->transaction_status  = $paymentStatus->transaction_status;
    }

    /**
     * Get url for final payment processing
     *
     * @param       jshopOrder      $order      Joomla order
     *
     * @return      string
     */
    /**
     * True when the gateway answer has the amount and the currency of the order.
     *
     * @param       mixed           $response       Gateway response
     * @param       jshopOrder      $order          Joomla order
     *
     * @return      boolean
     */
    protected function isAmountOfOrder($response, jshopOrder $order)
    {
        $amount   = isset($response['amount'])   && is_scalar($response['amount'])   ? trim((string) $response['amount'])   : '';
        $currency = isset($response['currency']) && is_scalar($response['currency']) ? trim((string) $response['currency']) : '';

        return  is_numeric($amount)
            &&  (int) round((float) $amount * 100) === (int) round((float) $order->order_total * 100)
            &&  strtoupper($currency) === strtoupper(trim((string) $order->currency_code_iso));
    }

    /**
     * Writes that an approved payment has another amount or currency than the order.
     *
     * @param       jshopOrder      $order          Joomla order
     */
    protected function logAmountMismatch(jshopOrder $order)
    {
        $this->logException(new Exception('Approved amount or currency differs from the order ' . (int) $order->order_id));
    }

    /**
     * The column with the time of the mark of a sale without an answer: it is added once to
     * the table of an installed plugin (an update of the plugin does not change the table)
     *
     * @return      boolean                         FALSE when the table has no such column
     */
    protected function hasUnknownSinceColumn()
    {
        static $exists = null;

        if ($exists === null)
        {
            try
            {
                $db    = JFactory::getDbo();
                $table = $db->quoteName('#__jshopping_payment_method_payneteasy');
                $db->setQuery('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $db->quote('unknown_since'));
                if (!$db->loadResult())
                {
                    $db->setQuery('ALTER TABLE ' . $table . ' ADD COLUMN ' . $db->quoteName('unknown_since') . ' INT UNSIGNED NULL');
                    $db->execute();
                }
                $exists = true;
            }
            catch (\Throwable $e)
            {
                // Without the column a mark does not expire, as in the versions before
                $this->logException(new Exception('The column unknown_since could not be added: ' . get_class($e)));
                $exists = false;
            }
        }

        return $exists;
    }

    /**
     * Writes the time of the mark of a sale without an answer
     *
     * @param       string          $clientId           Order number (the key of the payment record)
     */
    protected function stampUnknown($clientId, $time = null)
    {
        if (!$this->hasUnknownSinceColumn())
        {
            return;
        }

        try
        {
            $db = JFactory::getDbo();
            $db->setQuery('UPDATE ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                . ' SET ' . $db->quoteName('unknown_since') . ' = ' . (int) ($time ?? time())
                . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $clientId));
            $db->execute();
        }
        catch (\Throwable $e)
        {
            $this->logException(new Exception('The time of the unknown result was not saved: ' . get_class($e)));
        }
    }

    /**
     * A card sale of the order without an answer (mark 'unknown' without a gateway id): the
     * gateway is asked for the sale by the order number.
     * - The sale is found: its gateway id is attached to the order, which then waits for its
     *   result like any other sale (status 'processing').
     * - The gateway has no sale of the order and the mark is older than UNKNOWN_TTL: the order
     *   may be paid again (the payment fields of $order are cleared, the record is replaced by
     *   the next sale) and the merchant gets a note.
     * - Otherwise (no usable answer, or a recent mark) the mark stays.
     * A mark without a time (set by an earlier version) gets the time now.
     *
     * @param       object          $order              Order with the loaded payment status
     */
    protected function resolveUnknownMark($order)
    {
        if (    $order->transaction_status !== self::STATUS_UNKNOWN
            ||  !empty($order->paynet_order_id))
        {
            return;
        }

        // The time of the mark
        $since = 0;
        $legacy = false;
        if ($this->hasUnknownSinceColumn())
        {
            try
            {
                $db = JFactory::getDbo();
                $db->setQuery('SELECT ' . $db->quoteName('unknown_since') . ' FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                    . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number));
                $since = (int) $db->loadResult();
            }
            catch (\Throwable $e)
            {
                return;
            }

            // A mark of an earlier version has no time. At its first lookup it gets the time of that
            // lookup, stored minus 10^9 seconds so that it stays known as an old mark: the time of its
            // lost request is not known, so no sale is attached to it, and the 30 minutes run from
            // the first lookup. A real time is always above 10^9 (2001).
            $legacy = $since < 1000000000;
            if ($since <= 0)
            {
                $since = time();
                $this->stampUnknown($order->order_number, $since - 1000000000);
            }
            elseif ($legacy)
            {
                $since += 1000000000;
            }
        }

        $found = $this->findLostSale($order, $legacy ? 0 : $since);

        if (is_string($found))
        {
            $this->adoptLostSale($order, $found);
            return;
        }

        if ($found !== false || $since <= 0 || time() - $since < self::UNKNOWN_TTL)
        {
            return;
        }

        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the card payment request of this order got no answer, and 30 minutes later the gateway has no payment of this order. The order can be paid again.');

        $order->paynet_order_id    = null;
        $order->payment_status     = null;
        $order->transaction_status = null;
    }

    /**
     * Asks the gateway for the sale of the order by the order number alone: a card sale whose
     * answer was lost has no gateway id.
     *
     * @param       object          $order              Order
     *
     * @return      string|boolean|null                 Gateway id of the sale; FALSE when the gateway has
     *                                                  no sale of the order; NULL without a usable answer
     */
    protected function findLostSale($order, $since = 0)
    {
        $config   = (array) $this->activeConfig;
        $login    = (string) ($config['login'] ?? '');
        $key      = (string) ($config['signing_key'] ?? '');
        $clientId = (string) $order->order_number;
        $mode     = (string) ($config['gateway_mode'] ?? '');
        $url      = $mode === 'production' ? (string) ($config['production_gateway'] ?? '')
                  : ($mode === 'sandbox' ? (string) ($config['sandbox_gateway'] ?? '') : '');

        if ($login === '' || $key === '' || $clientId === '' || $url === '')
        {
            return null;
        }

        try
        {
            $request = new \PaynetEasy\PaynetEasyApi\Transport\Request(array
            (
                'login'             => $login,
                'client_orderid'    => $clientId,
                'control'           => sha1($login . $clientId . $key),
            ));
            $request->setApiMethod('status')
                    ->setEndPoint((string) ($config['end_point'] ?? ''))
                    ->setGatewayUrl(rtrim($url, '/'));

            $client   = new \PaynetEasy\PaynetEasyApi\Transport\GatewayClient();
            $response = $client->makeRequest($request);
        }
        catch (\Throwable $e)
        {
            $this->logException(new Exception('The sale of order ' . (int) $order->order_id . ' could not be looked up: ' . get_class($e)));
            return null;
        }

        $field = function ($name) use ($response)
        {
            return isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
        };

        // The accessors of the library know the names of the fields in both forms
        $answerClientId = trim((string) $response->getPaymentClientId());
        $answerPaynetId = trim((string) $response->getPaymentPaynetId());
        $answerError    = trim((string) $response->getErrorMessage());

        // Only an answer about this order is used
        if ($answerClientId !== $clientId)
        {
            return null;
        }

        if (preg_match('/^[0-9]{1,18}$/', $answerPaynetId))
        {
            // Only the sale itself, of a mark with its own time
            if ((int) $since <= 0 || strtolower($field('transaction-type')) !== 'sale')
            {
                $this->logException(new Exception('The sale found by the number of order ' . (int) $order->order_id . ' is not attached: '
                    . ((int) $since <= 0 ? 'the mark has no time' : 'not a sale')));
                return null;
            }

            // The same order number may belong to another shop on the endpoint or to an old
            // database: only a sale of the amount and currency of this order is taken
            $amount        = $field('amount');
            $currency      = strtoupper($field('currency'));
            $orderCurrency = strtoupper(trim((string) $order->currency_code_iso));

            // An answer without the amount or the currency cannot show that the sale is this one
            if (!is_numeric($amount) || $currency === '' || $orderCurrency === '')
            {
                $this->logException(new Exception('The sale found by the number of order ' . (int) $order->order_id . ' has no amount or currency in the answer'));
                return null;
            }

            // The sale of the lost request was created around the time of its mark (the gateway
            // gives the time with its zone)
            $created = strtotime($field('transaction-date'));

            if (    (int) round((float) $amount * 100) !== (int) round((float) $order->order_total * 100)
                ||  $currency !== $orderCurrency
                ||  !$created || $created < (int) $since - 600 || $created > (int) $since + 3600)
            {
                $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the payment ' . $answerPaynetId . ' with the number of this order was found in the gateway, but its amount, currency or time does not match the request of this order. It was not attached: check the payments in the PaynetEasy merchant interface.');
                $this->logException(new Exception('The sale found by the number of order ' . (int) $order->order_id . ' has another amount, currency or time'));
                return null;
            }

            return $answerPaynetId;
        }

        if ($field('status') === 'error' && $answerError === 'ORDER_NOT_FOUND')
        {
            return false;
        }

        // For example several sales with this order number (AMBIGUOUS_CLIENT_ORDER_ID): the mark stays
        $this->logException(new Exception('The sale of order ' . (int) $order->order_id . ' was not found by its number: '
            . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $answerError, 0, 120))));

        return null;
    }

    /**
     * Attaches the gateway id of a found card sale to the order whose mark has no id yet
     *
     * @param       object          $order              Order with the loaded payment status
     * @param       string          $paynetId           Gateway id of the sale
     */
    protected function adoptLostSale($order, $paynetId)
    {
        try
        {
            $db = JFactory::getDbo();
            $db->setQuery('UPDATE ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                . ' SET ' . $db->quoteName('paynet_id') . ' = ' . $db->quote((string) $paynetId)
                . ', ' . $db->quoteName('transaction_status') . ' = ' . $db->quote('processing')
                . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number)
                . ' AND ' . $db->quoteName('transaction_status') . ' = ' . $db->quote(self::STATUS_UNKNOWN)
                . ' AND (' . $db->quoteName('paynet_id') . ' IS NULL OR ' . $db->quoteName('paynet_id') . " = '')");
            $db->execute();
            $attached = (int) $db->getAffectedRows() > 0;

            if (!$attached)
            {
                // A gateway notification has changed the record meanwhile: its state is taken
                $db->setQuery('SELECT ' . $db->quoteName('paynet_id') . ', ' . $db->quoteName('transaction_status')
                    . ' FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                    . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number));
                $current = $db->loadObject();

                $order->paynet_order_id    = $current->paynet_id ?? null;
                $order->transaction_status = $current->transaction_status ?? null;

                return;
            }
        }
        catch (\Throwable $e)
        {
            $this->logException(new Exception('The found sale of order ' . (int) $order->order_id . ' was not attached: ' . get_class($e)));
            return;
        }

        // "unknown" is not a status of the library: the sale is in progress until the status
        // request gives its result
        $order->paynet_order_id    = (string) $paynetId;
        $order->transaction_status = 'processing';

        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the card payment ' . $paynetId . ' of this order, whose request got no answer, was found in the gateway and attached to the order.');
    }

    /**
     * A signed gateway notification about an approved payment of the order that is not its
     * current payment (for example a sale without an answer, after the order was paid again):
     * the merchant gets a note, the order is not changed by it
     *
     * @param       object          $order              Order with the loaded payment status
     */
    protected function noteForeignApproval($order)
    {
        $field = function ($name)
        {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };

        $paynetId = $field('orderid');
        $key      = isset($this->activeConfig['signing_key']) ? (string) $this->activeConfig['signing_key'] : '';

        if (    $field('status') !== 'approved'
            ||  empty($order->paynet_order_id)
            ||  !preg_match('/^[0-9]{1,18}$/', $paynetId)
            ||  $paynetId === (string) $order->paynet_order_id
            ||  $field('client_orderid') !== (string) $order->order_number
            ||  $key === ''
            ||  !hash_equals(sha1('approved' . $paynetId . $field('client_orderid') . $key), strtolower($field('control'))))
        {
            return;
        }

        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the gateway approved the payment ' . $paynetId . ' of this order, which is not its current payment. The customer may have paid twice: check the payments in the PaynetEasy merchant interface and refund the extra one.');
    }

    /**
     * A note in the order history for the merchant (the customer is not notified), once per text
     *
     * @param       integer         $orderId            Order id
     * @param       string          $text               Note
     */
    protected function addOrderNote($orderId, $text)
    {
        try
        {
            $db      = JFactory::getDbo();
            $history = $db->quoteName('#__jshopping_order_history');
            $db->setQuery('SELECT COUNT(*) FROM ' . $history . ' WHERE order_id = ' . (int) $orderId . ' AND comments = ' . $db->quote($text));
            if ((int) $db->loadResult() > 0)
            {
                return;
            }

            $db->setQuery('SELECT order_status FROM #__jshopping_orders WHERE order_id = ' . (int) $orderId);
            $note = new stdClass();
            $note->order_id          = (int) $orderId;
            $note->order_status_id   = (int) $db->loadResult();
            $note->status_date_added = JFactory::getDate()->toSql();
            $note->customer_notify   = 0;
            $note->comments          = $text;
            $db->insertObject('#__jshopping_order_history', $note);
        }
        catch (\Throwable $e)
        {
            $this->logException(new Exception('The note of order ' . (int) $orderId . ' was not saved: ' . get_class($e)));
        }
    }

    /**
     * The sale of an order whose result is unknown (no answer from the gateway) has no
     * gateway id yet. A gateway notification for it brings the id; the notification is
     * checked by its signature and the payment is confirmed by a status request.
     *
     * @param       jshopOrder      $order          Joomla order
     */
    protected function adoptPaynetId(jshopOrder $order)
    {
        $field = function ($name)
        {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };

        $paynetId = $field('orderid');
        $key      = isset($this->activeConfig['signing_key']) ? (string) $this->activeConfig['signing_key'] : '';

        if (    $order->transaction_status !== self::STATUS_UNKNOWN
            ||  !empty($order->paynet_order_id)
            ||  !preg_match('/^[0-9]{1,18}$/', $paynetId)
            ||  $field('client_orderid') !== (string) $order->order_number
            ||  $key === '')
        {
            return;
        }

        // Only a notification signed with the merchant key: sha1(status + orderid + client_orderid + key)
        $control = sha1($field('status') . $paynetId . $field('client_orderid') . $key);
        if (hash_equals($control, strtolower($field('control'))))
        {
            $order->paynet_order_id = $paynetId;
            // "unknown" is not a status of the library: the sale is in progress
            // until the status request gives its result
            $order->transaction_status = 'processing';
        }
    }

    /**
     * Takes the lock of the order for its payment result and reads its status again.
     *
     * The lock is held until the end of the request: JoomShopping saves the new order
     * status after checkTransaction() returns, and a parallel request must see it.
     * MySQL releases the lock when the request closes its database connection.
     *
     * @param       object          $order          Joomla order
     *
     * @return      boolean                         FALSE if another request holds it too long
     */
    protected function lockOrderResult($order)
    {
        $db = \JFactory::getDbo();
        $db->setQuery('SELECT GET_LOCK(' . $db->quote('pne_jshop_order_' . (int) $order->order_id) . ', 30)');
        if ((int) $db->loadResult() !== 1)
        {
            return false;
        }

        // The order may have been changed while this request waited
        $db->setQuery('SELECT order_status FROM #__jshopping_orders WHERE order_id = ' . (int) $order->order_id);
        $status = $db->loadResult();
        if ($status !== null)
        {
            $order->order_status = $status;
        }

        return true;
    }

    /**
     * The payment config with the signing key to use: a new key typed in the settings
     * form, otherwise the key kept in the form in encrypted form, otherwise the key as
     * saved by an older version.
     *
     * @param       array       $paymentConfig      Payment plugin config
     *
     * @return      array
     */
    protected static function withSigningKey(array $paymentConfig)
    {
        $new = trim((string) ($paymentConfig['signing_key_new'] ?? ''));
        $key = (string) ($paymentConfig['signing_key'] ?? '');

        if ($new !== '')
        {
            $paymentConfig['signing_key'] = $new;
        }
        elseif (strpos($key, 'enc:') === 0)
        {
            $paymentConfig['signing_key'] = self::decryptKey(substr($key, 4));
        }
        unset($paymentConfig['signing_key_new']);

        return $paymentConfig;
    }

    /**
     * Encrypts the signing key for the settings form with the secret of the site:
     * the form keeps it without showing it.
     *
     * @param       string      $key        Signing key
     *
     * @return      string
     */
    protected static function encryptKey($key)
    {
        $iv     = random_bytes(12);
        $cipher = openssl_encrypt((string) $key, 'aes-256-gcm', self::formKey(), OPENSSL_RAW_DATA, $iv, $tag);

        return base64_encode($iv . $tag . $cipher);
    }

    /**
     * @param       string      $data       Encrypted key from the settings form
     *
     * @return      string                  The key, or an empty string if it cannot be decrypted
     */
    protected static function decryptKey($data)
    {
        $raw = base64_decode((string) $data, true);
        if ($raw === false || strlen($raw) < 29)
        {
            return '';
        }

        $key = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::formKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $key === false ? '' : $key;
    }

    /**
     * @return      string      Encryption key derived from the secret of the site
     */
    protected static function formKey()
    {
        return hash('sha256', 'payneteasy-signing-key|' . \JFactory::getConfig()->get('secret'), true);
    }

    /**
     * The answer for an order that no longer waits for payment, or NULL while it waits.
     *
     * The return URL and the notification may come again at any time after the
     * payment: a paid order keeps its status, a declined one stays declined, and
     * an order the shop has moved to another status (refunded, cancelled,
     * shipped) is not changed by them.
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       object          $order              Joomla order
     *
     * @return      array|null                          [<check_result_code>, <check_result_message>]
     */
    protected function processedOrderResult($paymentParams, $order)
    {
        $status = (int) $order->order_status;

        if ($status === (int) ($paymentParams['transaction_pending_status'] ?? 0))
        {
            return null;
        }

        if ($status === (int) ($paymentParams['transaction_end_status'] ?? 0))
        {
            return array(1, '');
        }

        // The order is not waiting for payment any more: a gateway notification is not applied, so
        // the merchant can find it in the log if the payment was approved
        if (function_exists('saveToLog')) saveToLog('payment.log', 'PaynetEasy: notification for order '
            . (int) $order->order_id . ' that is not waiting for payment (status ' . $status . ')');

        if ($status === (int) ($paymentParams['transaction_failed_status'] ?? 0))
        {
            return array(3, _JSHOP_PAYNETEASY_PAYMENT_DECLINED);
        }

        return array(0, _JSHOP_PAYNETEASY_ORDER_PROCESSED);
    }

    protected function getReturnUrl(jshopOrder $order)
    {
        return $this->getActionUrl('return', $order);
    }

    /**
     * Get url for the gateway notification (server callback)
     *
     * The notification has its own address: it is never the return URL.
     *
     * @param       jshopOrder      $order      Joomla order
     *
     * @return      string
     */
    protected function getCallbackUrl(jshopOrder $order)
    {
        // The gateway server callback uses its own action: JoomShopping saves the status
        // first and then calls nofityFinish(), which answers the gateway.
        return $this->getActionUrl('notify', $order);
    }

    /**
     * Called by JoomShopping for the gateway server callback (act=notify) after the
     * order status is saved. The gateway gets a plain "OK" and no redirect.
     *
     * @param       array           $pmconfigs          Payment plugin config
     * @param       object          $order              Order
     * @param       integer         $rescode            Result code
     */
    public function nofityFinish($pmconfigs, $order, $rescode)
    {
        header('Content-Type: text/plain; charset=UTF-8');

        if ($this->retryNotification)
        {
            http_response_code(503);
            echo 'error';
            exit;
        }

        echo 'OK';
        exit;
    }

    /**
     * True when the gateway did not confirm the payment status yet: the status request failed, or the
     * gateway does not report the payment as approved yet. An error answer to the status request
     * lists all fields, the status among them: it is temporary too. The result may still come.
     *
     * @param       Exception       $e
     *
     * @return      boolean
     */
    protected static function isTemporaryFailure(Exception $e)
    {
        if (!($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException))
        {
            return false;
        }

        return $e->getPrevious() !== null
            || (bool) preg_match('/not confirmed by the gateway: (.*, )?status(,|$)/', $e->getMessage());
    }

    /**
     * Display message as error
     *
     * @param       string      $message        Message text
     */
    protected function showError($message)
    {
        // The order stays as it is: opening step 6 again must not be taken for a return from
        // the payment system, which cancels the order
        \JFactory::getSession()->set('jshop_send_end_form', 0);

        JFactory::getApplication()->enqueueMessage($message, 'error');
    }

    /**
     * Cancel order if error occured
     *
     * @param       jshopOrder      $order      Order
     */
    protected function cancelOrder(jshopOrder $order)
    {
        $this->redirect($this->getActionUrl('cancel', $order));
    }

    /**
     * Finish order
     *
     * @param       jshopOrder      $order      Order
     */
    protected function finishOrder(jshopOrder $order)
    {
        $this->redirect($this->getActionUrl('return', $order));
    }

    /**
     * Shows the page that the gateway sent (3-D Secure of the bank) on its own,
     * without the shop template, and ends the request
     *
     * @param       string      $html       Page from the gateway status answer
     */
    protected function showGatewayHtml($html)
    {
        \JFactory::getSession()->set('jshop_send_end_form', 0);

        while (ob_get_level() > 0)
        {
            ob_end_clean();
        }

        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, private');
        echo $html;

        \JFactory::getApplication()->close();
    }

    /**
     * Redirect to update payment status form
     *
     * @param       jshopOrder      $order      Joomla order
     */
    protected function showPaymentStatusUpdater(jshopOrder $order)
    {
        JFactory::getSession()->set('jshop_send_end_form', 0);
        $formAction = $this->getActionUrl('', $order, 6) . '&payment_stage=status';

        require_once __DIR__ . '/status_form.php';
    }

    protected function getActionUrl($action, $order, $step = 7)
    {
        $orderId = (int) $order->order_id;
        $hash    = urlencode((string) $order->order_hash);

        $host = $this->getSiteBase();

        return $host . SEFLink('index.php?option=com_jshopping&' .
                                         'controller=checkout&' .
                                         "task=step{$step}&" .
                                         "act={$action}&" .
                                         "js_paymentclass={$this->getPaymentPluginClass()}&" .
                                         "order_id={$orderId}&" .
                                         "hash={$hash}");
    }

    /**
     * Keeps the payment plugin config of the current request
     *
     * @param       array       $paymentConfig      Payment plugin config
     */
    protected function useConfig($paymentConfig)
    {
        if (is_array($paymentConfig))
        {
            $this->activeConfig = self::withSigningKey($paymentConfig);
        }
    }

    /**
     * Scheme, host and port of the shop for the return and callback URLs.
     * Taken from the payment method settings, then from the Joomla live_site setting;
     * the address of the request is used only when neither is set.
     *
     * @return      string
     */
    protected function getSiteBase()
    {
        $siteUrl = isset($this->activeConfig['site_url']) ? $this->activeConfig['site_url'] : '';

        foreach (array($siteUrl, \JFactory::getConfig()->get('live_site')) as $url)
        {
            $base = $this->toSiteBase($url);
            if ($base !== '')
            {
                return $base;
            }
        }

        static $logged = false;
        if (!$logged)
        {
            $logged = true;
            // The payment log of JoomShopping, where the shop administrator looks for payment errors
            if (function_exists('saveToLog'))
            {
                saveToLog('payment.log', 'PaynetEasy: the site address is not set in the payment method settings, the address of the request is used');
            }
        }

        return JURI::getInstance()->toString(array('scheme', 'host', 'port'));
    }

    /**
     * Scheme, host and port of an http(s) URL, or an empty string
     *
     * @param       mixed       $url        URL
     *
     * @return      string
     */
    protected function toSiteBase($url)
    {
        $parts = is_string($url) ? parse_url(trim($url)) : false;
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || !preg_match('/^[a-z0-9.-]+$/i', $parts['host'])
            || !in_array(strtolower(isset($parts['scheme']) ? $parts['scheme'] : ''), array('http', 'https'), true))
        {
            return '';
        }

        return strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    }

    /**
     * Redirect to given URL
     *
     * @param       string      $url        Url to redirect
     */
    protected function redirect($url)
    {
        JFactory::getApplication()->redirect($url);
    }

    /**
     * Log exception
     *
     * @param       Exception       $exception          Exception to log
     */
    protected function logException(Exception $exception)
    {
        // Validation messages quote the rejected value, which may be a card
        // number or a CVV: the values and long digit runs are masked, no trace
        $message = get_class($exception) . ': ' . $exception->getMessage();
        $message = preg_replace("/Value '.*?' (does not|is not)/s", "Value '***' $1", $message);
        $message = preg_replace('/\d{7,}/', '***', $message);

        JLog::add($message, JLog::ERROR);
    }

    /**
     * Load language file
     */
    protected function loadLanguageFile()
    {
        $lang_dir  = __DIR__ . '/lang/';
        $lang_file = $lang_dir . JFactory::getLanguage()->getTag() . '.php';

        if (file_exists($lang_file))
        {
            require_once $lang_file;
        }
        else
        {
            require_once $lang_dir . 'en-GB.php';
        }
    }

    /**
     * Get current payment plugin name
     *
     * @return      string
     */
    protected function getPaymentPluginClass()
    {
        return get_called_class();
    }
}

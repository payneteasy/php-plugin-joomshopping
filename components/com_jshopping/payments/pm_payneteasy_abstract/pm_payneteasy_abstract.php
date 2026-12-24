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
     * TRUE once this request has passed a sale to the gateway client: after an unexpected error the
     * customer is then told that the result is not known instead of "could not be started"
     *
     * @var boolean
     */
    protected $saleAttempted = false;

    /**
     * HTTP answers of the gateway that show that it did not take the request (redirect, refused
     * access, unknown address or method, request too long, too many requests): the sale was not made
     */
    const NOT_SENT_HTTP_CODES = array(301, 307, 308, 401, 403, 404, 405, 411, 413, 414, 429);

    /**
     * Times the payment status page asks for the result (every 5 seconds) before it tells the customer
     * that the result is not known yet
     */
    const STATUS_PAGE_ROUNDS = 24;

    /**
     * Milliseconds of the window of a key: customer requests ask the gateway about an order at most once
     * per window, and the same signed result (notification or customer return) is processed at most once
     */
    const STATUS_WINDOW_MS = 3000;

    /**
     * Seconds after which the gateway is asked to repeat a notification answered with an error
     *
     * @var integer
     */
    protected $retryAfter = 60;

    /**
     * Whether this request may ask the gateway about the order: NULL until a customer request needs it
     * (the window of the order is taken then), TRUE for a signed result that passed its own window
     *
     * @var boolean|null
     */
    protected $windowPassed = null;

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
     * @param       array           $paymentConfig      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    public function showEndForm($paymentConfig, $order)
    {
        // Any error ends here: the customer sees one of the fixed texts, the details go to the log
        try
        {
            $this->endForm($paymentConfig, $order);
        }
        catch (\Throwable $e)
        {
            $this->logException($e);
            $this->showError($this->saleAttempted ? _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN : _JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED);
        }
    }

    /**
     * Start payment (step 6 of the checkout)
     *
     * @param       array           $paymentConfig      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    protected function endForm($paymentConfig, $order)
    {
        $this->useConfig($paymentConfig);

        // One payment form of the order at a time: the lock is held to the end of the request, so a
        // parallel step 6 or a gateway notification waits until the new form is saved
        if (!$this->lockOrderResult($order))
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        // An order paid meanwhile (for example by the gateway notification while the customer waits on the
        // page that asks for the result): the customer goes to the result of the order
        if (    $order->order_status != $paymentConfig['transaction_pending_status']
            &&  (int) $order->order_status === (int) ($paymentConfig['transaction_end_status'] ?? 0))
        {
            $this->finishOrder($order);
            return;
        }

        // Only an order that waits for payment (read again under the lock: it may have been paid or
        // cancelled while this request waited)
        if ($order->order_status != $paymentConfig['transaction_pending_status'])
        {
            $this->refuseProcessedOrder($order, $paymentConfig);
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

        // An earlier payment form of the order may still be open or paid: its status is asked first
        if ($this->continueEarlierForm($state, $order))
        {
            return;
        }

        // Saving the sale clears the payment fields of the order object (its number too), and a new sale
        // record may lose the list of the ids made for the order: both are taken before
        $issuedBefore = (array) $this->issuedIds($order);
        $orderBefore  = clone $order;

        // The form of the order made by an earlier version, before the list was kept
        if (!empty($state->paynet_order_id))
        {
            $issuedBefore[] = (string) $state->paynet_order_id;
        }

        $response = $this->startSale($paymentConfig, $order);

        // No answer from the gateway: startSale() has shown the message already. The sale it saved
        // without an answer may have cleared the list of the ids made for the order: it is kept
        if (!$response)
        {
            $this->saveFormUrl($orderBefore, '', '', $issuedBefore);
            return;
        }

        $redirectUrl = (string) $response->getRedirectUrl();
        if ($redirectUrl === '')
        {
            $this->saveFormUrl($orderBefore, $response->getPaymentPaynetId(), '', $issuedBefore);
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED);
            return;
        }

        // The address of the form is kept with its payment and the amount of the order: a repeated
        // step 6 opens it again
        $this->saveFormUrl($orderBefore, $response->getPaymentPaynetId(), $redirectUrl, $issuedBefore);

        $this->redirect($redirectUrl);
    }

    /**
     * The order has an earlier payment form whose result is not known here: the gateway is asked
     * for it before a new form is made.
     * - Still processing: the customer goes on with the same form (or waits for its result when
     *   its address is not kept).
     * - Approved as a sale of the amount of the order: the order is finished with it.
     * - Declined: a new form may be made.
     * - Anything else (no usable answer, another amount, a return of the money): no new form,
     *   the customer is told that the result is not known.
     *
     * @param       object          $state              Order with the loaded payment status
     * @param       object          $order              Joomla order
     *
     * @return      boolean                             FALSE when a new form may be made
     */
    protected function continueEarlierForm($state, $order)
    {
        $paynetId = (string) $state->paynet_order_id;

        // A sale without an answer (also one that came while this request waited for the lock)
        if ($state->transaction_status === self::STATUS_UNKNOWN)
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return true;
        }

        // A stored refusal is asked about too: "error" is also saved when a status check failed, and
        // the payment may still be open or paid
        if ($paynetId === '')
        {
            return false;
        }

        // The gateway was asked about the order a moment ago: the customer waits for the next round
        if (!$this->ownerMayAsk($order))
        {
            $this->showPaymentStatusUpdater($order);
            return true;
        }

        $response = $this->attemptStatus($state, $paynetId);
        $field    = function ($name) use ($response)
        {
            return isset($response[$name]) && is_scalar($response[$name]) ? trim((string) $response[$name]) : '';
        };
        $status   = $response ? $field('status') : '';

        // Only a refusal of the sale itself lets a new form be made (not a refused return of its money, not an
        // answer without the operation)
        if (in_array($status, array('declined', 'error', 'filtered'), true) && strtolower($field('transaction-type')) === 'sale')
        {
            return false;
        }

        if ($status === 'approved')
        {
            if (strtolower($field('transaction-type')) !== 'sale' || !$this->isAmountOfOrder($response, $state))
            {
                $this->logAmountMismatch($state);
                $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
                return true;
            }

            // The return of the customer finishes the order with the approved payment
            $state->transaction_status = 'approved';
            $this->savePaymentStatus($state, true);
            $this->finishOrder($order);
            return true;
        }

        if ($status === 'processing' && strtolower($field('transaction-type')) === 'sale')
        {
            // A stored refusal was not the result of the sale: the record says that it is open again, so
            // its notification is applied
            if ($state->transaction_status !== 'processing')
            {
                $record = clone $state;
                $record->transaction_status = 'processing';
                $this->savePaymentStatus($record, true);
            }

            $formUrl = $this->loadFormUrl($order, $paynetId);
            if ($formUrl !== '')
            {
                $this->redirect($formUrl);
                return true;
            }

            // A sale whose form the customer never got (its id was found by the order number after a lost
            // answer) can not be paid by him: a new form may be made
            if ($this->isLostSaleForm($order, $paynetId))
            {
                return false;
            }

            $this->showPaymentStatusUpdater($order);
            return true;
        }

        // Not one of the clear cases (for example a refund of the payment): no new form, the merchant
        // is told once per payment, operation and status
        if ($response)
        {
            $this->noteOpenAttempt($state, $paynetId, $field('transaction-type'), $status);
        }

        $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        return true;
    }

    /**
     * The status of a payment of the order when the gateway confirms a refusal of the sale itself
     * (declined, filtered or error of the operation sale), otherwise '' (no usable answer, another
     * operation, or a status that is not a refusal)
     *
     * @param       object          $order              Order
     * @param       string          $paynetId           Gateway id of the payment
     *
     * @return      string
     */
    protected function confirmedRefusal($order, $paynetId)
    {
        if (!preg_match('/^[0-9]{1,18}$/', (string) $paynetId))
        {
            return '';
        }

        $response = $this->attemptStatus($order, $paynetId);
        if (!$response)
        {
            return '';
        }

        $status = isset($response['status']) && is_scalar($response['status']) ? trim((string) $response['status']) : '';
        $type   = isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';

        return in_array($status, array('declined', 'filtered', 'error'), true) && $type === 'sale' ? $status : '';
    }

    /**
     * The status answer of the gateway about one payment of the order
     *
     * @param       object          $order              Order
     * @param       string          $paynetId           Gateway id of the payment
     *
     * @return      array                               [response or NULL without a usable answer, status, lower case operation]
     */
    protected function attemptAnswer($order, $paynetId)
    {
        $response = preg_match('/^[0-9]{1,18}$/', (string) $paynetId) ? $this->attemptStatus($order, $paynetId) : null;
        if (!$response)
        {
            return array(null, '', '');
        }

        return array
        (
            $response,
            isset($response['status']) && is_scalar($response['status']) ? trim((string) $response['status']) : '',
            isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '',
        );
    }

    /**
     * Applies a status answer of the gateway about a payment of the order whose result or check failed.
     * - No usable answer, the payment is still processing, or an approved sale of the order (the next
     *   notification applies it): NULL, the failure is temporary.
     * - A refusal of the sale itself: the order fails.
     * - An approved sale of another amount or currency: result not known, merchant note.
     * - Any other final status (approved cancel, void, reversal, chargeback, ...): it is not a payment
     *   result, the order is left as it is and the merchant gets one note.
     *
     * @param       object          $order              Order with the loaded payment status
     * @param       string          $paynetId           Gateway id of the payment
     * @param       string|null     $storedStatus       Stored status of the payment, kept when nothing is applied
     * @param       array           $answer             Result of attemptAnswer()
     *
     * @return      array|null                          [<check_result_code>, <check_result_message>], NULL when temporary
     */
    protected function settleAnswer($order, $paynetId, $storedStatus, array $answer)
    {
        list($response, $status, $type) = $answer;

        if (!$response || $status === 'processing')
        {
            return null;
        }

        $order->paynet_order_id = (string) $paynetId;

        if ($type === 'sale' && in_array($status, array('declined', 'filtered', 'error'), true))
        {
            $order->transaction_status = $status;
            $this->savePaymentStatus($order, true);

            return array(3, _JSHOP_PAYNETEASY_PAYMENT_DECLINED);
        }

        if ($type === 'sale' && $status === 'approved')
        {
            if ($this->isAmountOfOrder($response, $order))
            {
                return null;
            }

            $this->logAmountMismatch($order);
            $order->transaction_status = self::STATUS_UNKNOWN;
            $this->savePaymentStatus($order, true);

            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        $this->noteOpenAttempt($order, $paynetId, $type, $status);
        $order->transaction_status = $storedStatus;
        $this->savePaymentStatus($order, true);

        return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
    }

    /**
     * A merchant note about a payment result for the order (customer return or gateway notification)
     * that did not pass the checks and was not applied. Only for a request that names a payment;
     * once per payment, operation and status.
     *
     * @param       object          $order              Order
     */
    protected function noteRejectedResult($order)
    {
        $field = function ($name)
        {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? strtolower(trim((string) $_REQUEST[$name])) : '';
        };

        $paynetId = $field('orderid');
        if (!preg_match('/^[0-9]{1,18}$/', $paynetId))
        {
            return;
        }

        $clean = function ($value)
        {
            return preg_match('/^[a-z_-]{1,30}$/', $value) ? $value : '-';
        };

        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: a payment result for this order (payment ' . $paynetId
            . ', operation ' . $clean($field('type')) . ', status ' . $clean($field('status'))
            . ') did not pass the checks and was not applied. Check the payment in the PaynetEasy merchant interface.');
    }

    /**
     * A merchant note about a payment of the order whose state the plugin does not apply by itself:
     * no new payment is started while it may be paid or open. Once per payment, operation and status.
     *
     * @param       object          $order              Order
     * @param       string          $paynetId           Gateway id of the payment
     * @param       string          $type               Operation the gateway reported
     * @param       string          $status             Status the gateway reported
     */
    protected function noteOpenAttempt($order, $paynetId, $type, $status)
    {
        $clean = function ($value)
        {
            $value = strtolower(trim((string) $value));
            return preg_match('/^[a-z_-]{1,30}$/', $value) ? $value : '-';
        };

        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the payment ' . preg_replace('/[^0-9]/', '', (string) $paynetId)
            . ' of this order has the operation ' . $clean($type) . ' with the status ' . $clean($status)
            . ' in the gateway. The order is left as it is and no new payment is started for it: check the payment in the PaynetEasy merchant interface.');
    }

    /**
     * Asks the gateway for the status of one payment of the order
     *
     * @param       object          $order              Order
     * @param       string          $paynetId           Gateway id of the payment
     *
     * @return      \PaynetEasy\PaynetEasyApi\Transport\Response|null     NULL without an answer about this payment of the order
     */
    protected function attemptStatus($order, $paynetId)
    {
        $config   = (array) $this->activeConfig;
        $login    = (string) ($config['login'] ?? '');
        $key      = (string) ($config['signing_key'] ?? '');
        $clientId = (string) $order->order_number;
        $mode     = (string) ($config['gateway_mode'] ?? '');
        $url      = $mode === 'production' ? (string) ($config['production_gateway'] ?? '')
                  : ($mode === 'sandbox' ? (string) ($config['sandbox_gateway'] ?? '') : '');

        if ($login === '' || $key === '' || $clientId === '' || $url === '' || !preg_match('/^[0-9]{1,18}$/', (string) $paynetId))
        {
            return null;
        }

        try
        {
            $request = new \PaynetEasy\PaynetEasyApi\Transport\Request(array
            (
                'login'             => $login,
                'client_orderid'    => $clientId,
                'orderid'           => (string) $paynetId,
                'control'           => sha1($login . $clientId . $paynetId . $key),
            ));
            $request->setApiMethod('status')
                    ->setEndPoint((string) ($config['end_point'] ?? ''))
                    ->setGatewayUrl(rtrim($url, '/'));

            $client   = new \PaynetEasy\PaynetEasyApi\Transport\GatewayClient();
            $response = $client->makeRequest($request);
        }
        catch (\Throwable $e)
        {
            $this->logException(new Exception('The status of a payment of order ' . (int) $order->order_id . ' could not be asked: ' . get_class($e)));
            return null;
        }

        // Only a status answer (not an error of the request), about this payment of this order
        if (    !isset($response['type']) || !is_scalar($response['type']) || trim((string) $response['type']) !== 'status-response'
            ||  trim((string) $response->getPaymentClientId()) !== $clientId
            ||  trim((string) $response->getPaymentPaynetId()) !== (string) $paynetId)
        {
            return null;
        }

        return $response;
    }

    /**
     * Keeps the address of the payment form of a sale with its gateway id and the amount of the order,
     * and adds the id to the payments made for the order. Without an id (no answer) only the ids made
     * before are kept, without a form.
     *
     * @param       object          $order              Joomla order
     * @param       string          $paynetId           Gateway id of the sale, '' when not known
     * @param       string          $url                Address of the payment form, '' when there is none
     * @param       array           $issued             Ids made for the order before this sale
     */
    protected function saveFormUrl($order, $paynetId, $url, array $issued)
    {
        $paynetId = preg_match('/^[0-9]{1,18}$/', (string) $paynetId) ? (string) $paynetId : '';
        if (($paynetId === '' && !$issued) || !$this->ensureColumn('form_url', 'VARCHAR(1100) NULL') || !$this->ensureColumn('issued_ids', 'VARCHAR(400) NULL'))
        {
            return;
        }

        try
        {
            $db    = JFactory::getDbo();
            $table = $db->quoteName('#__jshopping_payment_method_payneteasy');
            $where = ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number);

            $ids   = array_merge($issued, (array) $this->issuedIds($order), $paynetId === '' ? array() : array($paynetId));
            // The newest ids of the order (an order is paid in a few attempts)
            $ids   = array_slice(array_values(array_unique($ids)), -20);

            $form  = $paynetId !== '' && stripos((string) $url, 'https://') === 0
                ? $paynetId . ' ' . (int) round((float) $order->order_total * 100) . ' ' . strtoupper(trim((string) $order->currency_code_iso)) . ' ' . $url
                : null;

            // An address longer than the column is not kept (the customer waits for the result instead
            // of opening the form again): the ids are saved all the same
            if ($form !== null && strlen($form) > 1100)
            {
                $form = null;
            }

            // Without a new sale the form kept for the earlier one is left as it is
            $db->setQuery('UPDATE ' . $table . ' SET '
                . ($paynetId === '' ? '' : $db->quoteName('form_url') . ' = ' . ($form === null ? 'NULL' : $db->quote($form)) . ', ')
                . $db->quoteName('issued_ids') . ' = ' . $db->quote(implode(' ', $ids)) . $where);
            $db->execute();
        }
        catch (\Throwable $e)
        {
            $this->logException(new Exception('The payment form of order ' . (int) $order->order_id . ' was not saved: ' . get_class($e)));
        }
    }

    /**
     * The kept address of the payment form of a sale, or '' when it is not kept for this sale and
     * the present amount and currency of the order
     *
     * @param       object          $order              Joomla order
     * @param       string          $paynetId           Gateway id of the sale
     *
     * @return      string
     */
    protected function loadFormUrl($order, $paynetId)
    {
        if (!$this->ensureColumn('form_url', 'VARCHAR(1100) NULL'))
        {
            return '';
        }

        try
        {
            $db = JFactory::getDbo();
            $db->setQuery('SELECT ' . $db->quoteName('form_url') . ' FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number));
            $kept = (string) $db->loadResult();
        }
        catch (\Throwable $e)
        {
            return '';
        }

        $parts = explode(' ', $kept, 4);

        return  count($parts) === 4
            &&  $parts[0] === (string) $paynetId
            &&  $parts[1] === (string) (int) round((float) $order->order_total * 100)
            &&  $parts[2] === strtoupper(trim((string) $order->currency_code_iso))
            &&  stripos($parts[3], 'https://') === 0 ? $parts[3] : '';
    }

    /**
     * TRUE when the sale with this id was found by the order number after its answer was lost: its
     * payment form never reached the customer
     *
     * @param       object          $order              Joomla order
     * @param       string          $paynetId           Gateway id of the sale
     *
     * @return      boolean
     */
    protected function isLostSaleForm($order, $paynetId)
    {
        if (!$this->ensureColumn('form_url', 'VARCHAR(1100) NULL'))
        {
            return false;
        }

        try
        {
            $db = JFactory::getDbo();
            $db->setQuery('SELECT ' . $db->quoteName('form_url') . ' FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number));

            return (string) $db->loadResult() === $paynetId . ' lost';
        }
        catch (\Throwable $e)
        {
            return false;
        }
    }

    /**
     * The gateway ids of the payment forms made for the order by this shop
     *
     * @param       object          $order              Joomla order
     *
     * @return      array|null                          NULL when the list can not be read now
     */
    protected function issuedIds($order)
    {
        // Without the column (the table can not be changed) no list is kept: an empty one; when the table
        // can not be read now, no list
        $hasColumn = $this->ensureColumn('issued_ids', 'VARCHAR(400) NULL');
        if ($hasColumn !== true)
        {
            return $hasColumn === null ? null : array();
        }

        try
        {
            $db = JFactory::getDbo();
            $db->setQuery('SELECT ' . $db->quoteName('issued_ids') . ' FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number));

            return array_values(array_filter(explode(' ', (string) $db->loadResult()), function ($id) { return $id !== ''; }));
        }
        catch (\Throwable $e)
        {
            return null;
        }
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

        // A payment whose result is not known, or that is still being processed, may be approved:
        // the order is not cancelled, the gateway notification decides
        $isOpen = in_array($probe->transaction_status, array(self::STATUS_UNKNOWN, 'processing'), true);

        if ((string) $order->order_hash === '' || !hash_equals((string) $order->order_hash, $hash) || $isPaid || $isOpen)
        {
            $this->paymentLog('PaynetEasy: cancel of order ' . (int) $order->order_id
                . ($isPaid ? ' refused, the order is paid' : ($isOpen ? ' refused, the payment result is not known yet' : ' refused, wrong order hash')));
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
        // Any error ends here: the order is left as it is, a notification is repeated, the customer
        // sees one of the fixed texts and the details go to the log
        try
        {
            $this->useConfig($paymentParams);

            // A signed result has its own window: the same one is processed at most once in it
            $result = $this->passSignedWindow($order, $action);
            if ($result !== null)
            {
                return $result;
            }

            return $this->finishTransaction($paymentParams, $order, $action);
        }
        catch (\Throwable $e)
        {
            $this->logException($e);
            $this->retryNotification = true;

            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }
    }

    /**
     * Finish payment: the customer return and the gateway notification
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     * @param       string          $action             Checkout action (notify, return, cancel)
     *
     * @return      array                               [<check_result_code>, <check_result_message>]
     */
    protected function finishTransaction($paymentParams, $order, $action)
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

        $probe = clone $order;
        $this->loadPaymentStatus($probe);

        if ($result = $this->processedOrderResult($paymentParams, $order))
        {
            // An order that is paid or cancelled already: an approval of another payment is noted
            $this->noteForeignApproval($probe);
            return $result;
        }

        $this->loadPaymentStatus($order);

        // The customer return and the gateway callback both land here. Once the
        // payment is approved, a later call must not change the order: the
        // library rejects it as already finished, which used to cancel a paid order.
        if ($order->transaction_status === 'approved')
        {
            $this->noteForeignApproval($probe);
            return array(1, '');
        }

        // An earlier payment form of the waiting order was paid: the order is paid with it
        if ($result = $this->payWithEarlierForm($order))
        {
            return $result;
        }

        $this->adoptPaynetId($order);

        // A result for the payment that is stored as refused: the library does not apply a result to a
        // refused payment, and "error" is also stored when a status check failed. The gateway is asked first
        $notified = isset($_REQUEST['orderid']) && is_scalar($_REQUEST['orderid']) ? trim((string) $_REQUEST['orderid']) : '';
        if (    $notified !== ''
            &&  $notified === (string) $order->paynet_order_id
            &&  in_array((string) $order->transaction_status, array('declined', 'filtered', 'error'), true))
        {
            // A request without the signature asks the gateway at most once per window for the order
            if (!$this->ownerMayAsk($order))
            {
                return $this->waitForResult($order, $action);
            }

            $answer = $this->attemptAnswer($order, $notified);

            if ($answer[0] && $answer[2] === 'sale' && in_array($answer[1], array('approved', 'processing'), true))
            {
                // The sale is open or approved: the result is applied as usual (an approval is confirmed
                // by the library with its own status request)
                $order->transaction_status = 'processing';
                $record = clone $order;
                $this->savePaymentStatus($record, true);
            }
            else
            {
                $result = $this->settleAnswer($order, $notified, (string) $order->transaction_status, $answer);
                if ($result === null)
                {
                    // The status can not be read now: the notification is repeated
                    $this->retryNotification = true;
                    return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
                }

                return $result;
            }
        }

        // The stored status of the payment, kept when a result is not applied
        $storedStatus = $order->transaction_status;

        try
        {
            $response = $this->getPaymentAggregate($paymentParams)
                ->finishSale($order, $_REQUEST);
        }
        catch (\Throwable $e)
        {
            $this->logException($e);

            $invalid   = $e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException;
            $temporary = self::isTemporaryFailure($e);

            // A result that did not pass the checks is not applied: the merchant is told once, the
            // notification is not repeated
            if ($invalid && !$temporary)
            {
                $this->noteRejectedResult($order);
                $order->transaction_status = $storedStatus;
                $this->savePaymentStatus($order, true);

                return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            }

            // Otherwise (an error answer, a gateway or network error, a status the gateway does not
            // confirm) the gateway is asked once about the payment, and a final status decides: a refusal
            // of the sale fails the order, any other final status is left to the merchant with a note
            $paynetId = (string) $order->paynet_order_id;
            $result   = $this->settleAnswer($order, $paynetId, $storedStatus, $this->attemptAnswer($order, $paynetId));
            if ($result !== null)
            {
                return $result;
            }

            $order->transaction_status = $storedStatus;
            $this->savePaymentStatus($order, true);

            // No usable answer, or the payment is still processing: the notification is repeated. An
            // error is not a decline: the order is left as it is, the payment may exist
            $this->retryNotification = true;

            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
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
     * @param       array           $paymentConfig      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    protected function startSale($paymentConfig, jshopOrder $order, array $card = array())
    {
        $this->useConfig($paymentConfig);

        // A new sale is a new transaction: the gateway id and status of an earlier refused attempt of the
        // order are not taken into it (the library refuses a sale for a transaction that is not new)
        $order->paynet_order_id    = null;
        $order->payment_status     = null;
        $order->transaction_status = null;

        try
        {
            $aggregate = $this->getPaymentAggregate($paymentConfig);
            if (!empty($card))
            {
                $aggregate->setCreditCard($card);
            }
            $this->saleAttempted = true;
            $response = $aggregate->startSale($order, $this->getReturnUrl($order), $this->getCallbackUrl($order));
        }
        catch (\Throwable $e)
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
                // The gateway client knows when the connection was never ready; an HTTP answer that
                // shows that the gateway did not take the request means that no sale was made
                $requestMade = $e->isConnected() && !self::isNotSentHttpAnswer($e);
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

                $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the payment request of this order sent at ' . gmdate('Y-m-d H:i') . ' UTC'
                    . ' got no answer from the gateway, so its result is not known. No new payment is started for the order until the gateway'
                    . ' reports the payment or 30 minutes pass: check the payment in the PaynetEasy merchant interface.');
                $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);

                return;
            }

            // The request did not leave (no connection, or the gateway did not take it), or an error of
            // the plugin before the request: the order is kept and can be paid again
            if ($e instanceof \PaynetEasy\PaynetEasyApi\Exception\RequestException || !($e instanceof \Exception))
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
     * @param       array           $paymentConfig      Payment plugin config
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

        // The gateway was asked about the order a moment ago: the customer waits for the next round
        if (!$this->ownerMayAsk($order))
        {
            $this->showPaymentStatusUpdater($order);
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
        catch (\Throwable $e)
        {
            $this->logException($e);

            // A sale with the status "error" ends in an exception of the library: a refusal of the sale
            // that the gateway confirms is its result
            $refused = $this->confirmedRefusal($order, (string) $storedPaynetId);
            if ($refused !== '')
            {
                $order->paynet_order_id    = $storedPaynetId;
                $order->transaction_status = $refused;
                $this->savePaymentStatus($order, true);
                $this->showError(_JSHOP_PAYNETEASY_PAYMENT_DECLINED);
                $this->cancelOrder($order);
                return;
            }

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
     * Writes that an approved payment has another amount or currency than the order (or is not a
     * sale), and tells the merchant once per payment.
     *
     * @param       jshopOrder      $order          Joomla order with the gateway id of the payment
     */
    protected function logAmountMismatch(jshopOrder $order)
    {
        $this->logException(new Exception('Approved amount or currency differs from the order ' . (int) $order->order_id));

        $paynetId = preg_replace('/[^0-9]/', '', (string) $order->paynet_order_id);
        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the gateway reports the payment ' . ($paynetId === '' ? '-' : $paynetId)
            . ' of this order as approved, but not as a sale of the amount and currency of the order. The order is left as it is'
            . ' and no new payment is started for it: check the payment in the PaynetEasy merchant interface.');
    }

    /**
     * The column with the time of the mark of a sale without an answer: it is added once to
     * the table of an installed plugin (an update of the plugin does not change the table)
     *
     * @return      boolean                         FALSE when the table has no such column
     */
    protected function hasUnknownSinceColumn()
    {
        // Without the column a mark does not expire, as in the versions before
        return $this->ensureColumn('unknown_since', 'INT UNSIGNED NULL') === true;
    }

    /**
     * A column of the payment record that later versions use: it is added once to the table of
     * an installed plugin (an update of the plugin does not change the table)
     *
     * @param       string          $name               Column name
     * @param       string          $definition         Column type
     *
     * @return      boolean|null                        FALSE when the table has no such column, NULL when the
     *                                                  table can not be read now (asked again next time)
     */
    protected function ensureColumn($name, $definition)
    {
        static $exists = array();

        if (!isset($exists[$name]))
        {
            $db    = JFactory::getDbo();
            $table = $db->quoteName('#__jshopping_payment_method_payneteasy');

            try
            {
                $db->setQuery('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $db->quote($name));
                $found = $db->loadResult();
            }
            catch (\Throwable $e)
            {
                return null;
            }

            try
            {
                if (!$found)
                {
                    $db->setQuery('ALTER TABLE ' . $table . ' ADD COLUMN ' . $db->quoteName($name) . ' ' . $definition);
                    $db->execute();
                }
                $exists[$name] = true;
            }
            catch (\Throwable $e)
            {
                // Another request may have added it at the same time
                try
                {
                    $db->setQuery('SHOW COLUMNS FROM ' . $table . ' LIKE ' . $db->quote($name));
                    $exists[$name] = (bool) $db->loadResult();
                }
                catch (\Throwable $again)
                {
                    return null;
                }

                if (!$exists[$name])
                {
                    $this->logException(new Exception('The column ' . $name . ' could not be added: ' . get_class($e)));
                }
            }
        }

        return $exists[$name];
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

        // The gateway was asked about the order a moment ago: the mark stays for now
        if (!$this->ownerMayAsk($order))
        {
            return;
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

        // Its payment form (if it is a form) never reached the customer: a repeated step 6 may make a new one
        if ($this->ensureColumn('form_url', 'VARCHAR(1100) NULL'))
        {
            try
            {
                $db = JFactory::getDbo();
                $db->setQuery('UPDATE ' . $db->quoteName('#__jshopping_payment_method_payneteasy')
                    . ' SET ' . $db->quoteName('form_url') . ' = ' . $db->quote($paynetId . ' lost')
                    . ' WHERE ' . $db->quoteName('client_id') . ' = ' . $db->quote((string) $order->order_number));
                $db->execute();
            }
            catch (\Throwable $e)
            {
                // Then the customer waits for the result of the sale instead
            }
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
     * A signed gateway notification (or customer return) about an approved payment of the waiting
     * order that is not its current payment, for example an earlier payment form that the customer
     * paid after a newer form was made. The gateway is asked for that payment: an approved sale of
     * the amount of the order pays the order and becomes its payment; the merchant gets a note.
     *
     * @param       jshopOrder      $order              Joomla order with the loaded payment status
     *
     * @return      array|null                          Result for JoomShopping, NULL when this does not apply
     */
    protected function payWithEarlierForm(jshopOrder $order)
    {
        $field = function ($name)
        {
            return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
        };

        $paynetId = $field('orderid');
        $key      = isset($this->activeConfig['signing_key']) ? (string) $this->activeConfig['signing_key'] : '';
        $current  = (string) $order->paynet_order_id;

        if (    $field('status') !== 'approved'
            ||  $current === ''
            ||  !preg_match('/^[0-9]{1,18}$/', $paynetId)
            ||  $paynetId === $current
            ||  $field('client_orderid') !== (string) $order->order_number
            ||  $key === ''
            ||  !hash_equals(sha1('approved' . $paynetId . $field('client_orderid') . $key), strtolower($field('control'))))
        {
            return null;
        }

        // Only a payment form that this shop made for this order: the order number alone may belong to
        // another shop on the endpoint or to an old database
        $issued = $this->issuedIds($order);

        // The list can not be read now: the notification is repeated (the payment may be this order's)
        if ($issued === null)
        {
            $this->retryNotification = true;
            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        if (!in_array($paynetId, $issued, true))
        {
            $this->noteForeignApproval($order);
            return null;
        }

        $response = $this->attemptStatus($order, $paynetId);
        $status   = $response && isset($response['status']) && is_scalar($response['status']) ? trim((string) $response['status']) : '';
        $type     = $response && isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';

        // The gateway does not confirm the approval (yet): the notification is repeated, the order is left as
        // it is and the merchant is told once
        if ($status !== 'approved')
        {
            $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the gateway reported the payment ' . $paynetId . ' of an earlier payment form of this order as approved, but does not confirm it yet. Check it in the PaynetEasy merchant interface.');
            $this->retryNotification = true;
            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        // Not a payment of the order: the merchant is told, the current payment decides
        if ($type !== 'sale' || !$this->isAmountOfOrder($response, $order))
        {
            $this->noteForeignApproval($order);
            return null;
        }

        $order->paynet_order_id    = $paynetId;
        $order->transaction_status = 'approved';
        $this->savePaymentStatus($order, true);

        $this->addOrderNote((int) $order->order_id, 'PaynetEasy: the order is paid with the payment ' . $paynetId . ' of an earlier payment form of this order. The newer payment ' . $current . ' of this order is not confirmed: check it in the PaynetEasy merchant interface, and if it is paid too, refund one of them.');

        return array(1, '');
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
     * A field of the request as a trimmed string ('' when it is missing or not a string)
     *
     * @param       string          $name               Field name
     *
     * @return      string
     */
    protected static function requestField($name)
    {
        return isset($_REQUEST[$name]) && is_scalar($_REQUEST[$name]) ? trim((string) $_REQUEST[$name]) : '';
    }

    /**
     * TRUE when the request carries a payment result of this order signed with the merchant key:
     * sha1(status + orderid + client_orderid + key)
     *
     * @param       object          $order              Joomla order
     *
     * @return      boolean
     */
    protected function isSignedResult($order)
    {
        $key      = isset($this->activeConfig['signing_key']) ? (string) $this->activeConfig['signing_key'] : '';
        $paynetId = self::requestField('orderid');
        $clientId = self::requestField('client_orderid');
        $control  = strtolower(self::requestField('control'));

        return  $key !== ''
            &&  $control !== ''
            &&  preg_match('/^[0-9]{1,18}$/', $paynetId)
            &&  $clientId !== ''
            &&  $clientId === (string) $order->order_number
            &&  hash_equals(sha1(self::requestField('status') . $paynetId . $clientId . $key), $control);
    }

    /**
     * A signed result (gateway notification or customer return) is not limited by the window of the order,
     * but the same one is processed at most once per window: the notification and the customer return have
     * separate keys. A repeated notification is asked to come later, a repeated return waits on the page.
     * A request without the signature is left to the window of the order (ownerMayAsk()).
     *
     * @param       object          $order              Joomla order
     * @param       string          $action             Checkout action (notify, return)
     *
     * @return      array|null                          Result for JoomShopping, NULL when the request goes on
     */
    protected function passSignedWindow($order, $action)
    {
        if (!$this->isSignedResult($order))
        {
            return null;
        }

        $notify = $action === 'notify';
        $key    = ($notify ? 'n:' : 'r:') . sha1((int) $order->order_id . '|' . strtolower(self::requestField('control')));

        if ($this->claimWindow($key))
        {
            $this->windowPassed = true;
            return null;
        }

        return $this->waitForResult($order, $action, true);
    }

    /**
     * TRUE when a customer request (step 6, a return or a notification without the signature) may ask the
     * gateway about the order now: at most once per window for the order. The window is taken at the first
     * question of the request, the later ones of the same request follow it. A signed result has passed its
     * own window already.
     *
     * @param       object          $order              Joomla order
     *
     * @return      boolean
     */
    protected function ownerMayAsk($order)
    {
        if ($this->windowPassed === null)
        {
            $this->windowPassed = $this->claimWindow('o:' . (int) $order->order_id);
        }

        return $this->windowPassed;
    }

    /**
     * As ownerMayAsk(), but when the window of the order is taken the rest of it is waited out once (at most
     * STATUS_WINDOW_MS) and the window is taken then: for the card form, whose card would have to be typed
     * again otherwise. FALSE when another request took the window meanwhile.
     *
     * @param       object          $order              Joomla order
     *
     * @return      boolean
     */
    protected function ownerMayAskAfterWait($order)
    {
        if ($this->ownerMayAsk($order))
        {
            return true;
        }

        $key = 'o:' . (int) $order->order_id;
        usleep(1000 * $this->windowRemainingMs($key));
        $this->windowPassed = $this->claimWindow($key);

        return $this->windowPassed;
    }

    /**
     * Milliseconds left of the window of a key (a little more, so that it is over then), at most
     * STATUS_WINDOW_MS; the whole window when it can not be read
     *
     * @param       string          $key                Key of the window
     *
     * @return      integer
     */
    protected function windowRemainingMs($key)
    {
        try
        {
            $db = JFactory::getDbo();
            $db->setQuery('SELECT ' . $db->quoteName('asked') . ' FROM ' . $db->quoteName('#__jshopping_payment_method_payneteasy_window')
                . ' WHERE ' . $db->quoteName('wkey') . ' = ' . $db->quote((string) $key));
            $asked = (float) $db->loadResult();
        }
        catch (\Throwable $e)
        {
            return self::STATUS_WINDOW_MS;
        }

        $left = (int) ceil($asked + self::STATUS_WINDOW_MS - floor(microtime(true) * 1000)) + 20;

        return max(0, min(self::STATUS_WINDOW_MS, $left));
    }

    /**
     * The answer within the window, without a question to the gateway: a notification is asked to come
     * again in a few seconds, the customer gets the waiting page that sends the return again
     *
     * @param       object          $order              Joomla order
     * @param       string          $action             Checkout action (notify, return)
     * @param       boolean         $signed             TRUE when the return is signed: the page sends its fields again
     *
     * @return      array                               [<check_result_code>, <check_result_message>]
     */
    protected function waitForResult($order, $action, $signed = false)
    {
        if ($action === 'notify')
        {
            $this->retryNotification = true;
            $this->retryAfter        = (int) ceil(self::STATUS_WINDOW_MS / 1000);
        }
        else
        {
            $this->showReturnWaitingPage($order, $signed);
        }

        // The order is left as it is
        return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
    }

    /**
     * The waiting page for a customer return within the window: it is shown on its own (the checkout would
     * redirect after the return) and sends the return again after a few seconds, with the signed fields
     * when the return was signed. After STATUS_PAGE_ROUNDS rounds the customer is told that the result is
     * not known yet (the gateway notification still applies it). The page is sent from the shop itself,
     * so the next round brings the session of the customer.
     *
     * @param       object          $order              Joomla order
     * @param       boolean         $signed             TRUE when the return is signed
     */
    protected function showReturnWaitingPage($order, $signed)
    {
        $round = (int) \JFactory::getApplication()->input->getInt('pne_round', 0);
        if ($round >= self::STATUS_PAGE_ROUNDS)
        {
            return;
        }

        $formAction   = $this->getActionUrl('return', $order) . '&pne_round=' . (max(0, $round) + 1);
        $hiddenFields = array();

        if ($signed)
        {
            // The fields of the signed return (the address of the return carries its own fields)
            $reserved = array('option', 'controller', 'task', 'act', 'js_paymentclass', 'order_id', 'hash', 'pne_round', 'Itemid', 'lang', 'no_lang', 'wmiframe');
            foreach (array_merge($_GET, $_POST) as $name => $value)
            {
                if (    count($hiddenFields) < 50
                    &&  is_string($name) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $name)
                    &&  !in_array($name, $reserved, true)
                    &&  is_scalar($value) && strlen((string) $value) <= 2048)
                {
                    $hiddenFields[$name] = (string) $value;
                }
            }
        }

        while (ob_get_level() > 0)
        {
            ob_end_clean();
        }

        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex');

        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'
            . htmlspecialchars(_JSHOP_PAYNETEASY_PAYMENT_PROCESSING, ENT_QUOTES, 'UTF-8')
            . '</title></head><body>';
        require __DIR__ . '/status_form.php';
        echo '</body></html>';

        \JFactory::getApplication()->close();
    }

    /**
     * Takes the window of a key (an order for customer requests, a signed result): FALSE when the key was
     * taken less than STATUS_WINDOW_MS ago. The window is taken by one statement on its row, so no lock
     * is needed (the lock of the order may be held). When the table can not be used the request is not
     * limited.
     *
     * @param       string          $key                Key of the window
     *
     * @return      boolean
     */
    protected function claimWindow($key)
    {
        // Per request: FALSE once the table could not be used
        static $usable = true;
        if (!$usable)
        {
            return true;
        }

        $now = sprintf('%.0f', floor(microtime(true) * 1000));

        try
        {
            $db    = JFactory::getDbo();
            $table = $db->quoteName('#__jshopping_payment_method_payneteasy_window');

            try
            {
                $claimed = $this->takeWindow($db, $table, $key, $now);
            }
            catch (\Throwable $e)
            {
                // The table is created when it is missing (an update of the plugin does not run install.sql)
                $db->setQuery('CREATE TABLE IF NOT EXISTS ' . $table . ' (' . $db->quoteName('wkey') . ' VARCHAR(64) NOT NULL PRIMARY KEY, '
                    . $db->quoteName('asked') . ' BIGINT UNSIGNED NOT NULL)');
                $db->execute();

                $claimed = $this->takeWindow($db, $table, $key, $now);
            }

            // Old windows are removed now and then
            if ($claimed && mt_rand(1, 100) === 1)
            {
                $db->setQuery('DELETE FROM ' . $table . ' WHERE ' . $db->quoteName('asked') . ' < ' . sprintf('%.0f', (float) $now - 3600000));
                $db->execute();
            }

            return $claimed;
        }
        catch (\Throwable $e)
        {
            $usable = false;
            $this->logException(new Exception('The window table is not available, the request is not limited: ' . get_class($e)));

            return true;
        }
    }

    /**
     * Takes the window of a key in the table: a new key is inserted, an expired one is moved to now. Each
     * statement changes the row only when the window is free, so of two parallel requests one takes it.
     *
     * @param       object          $db                 Database driver
     * @param       string          $table              Quoted table name
     * @param       string          $key                Key of the window
     * @param       string          $now                Milliseconds now
     *
     * @return      boolean                             TRUE when the window is taken by this request
     */
    protected function takeWindow($db, $table, $key, $now)
    {
        $db->setQuery('INSERT IGNORE INTO ' . $table . ' (' . $db->quoteName('wkey') . ', ' . $db->quoteName('asked') . ')'
            . ' VALUES (' . $db->quote((string) $key) . ', ' . $now . ')');
        $db->execute();

        if ((int) $db->getAffectedRows() > 0)
        {
            return true;
        }

        // A clock that went back does not keep the window closed
        $db->setQuery('UPDATE ' . $table . ' SET ' . $db->quoteName('asked') . ' = ' . $now
            . ' WHERE ' . $db->quoteName('wkey') . ' = ' . $db->quote((string) $key)
            . ' AND (' . $db->quoteName('asked') . ' <= ' . sprintf('%.0f', (float) $now - self::STATUS_WINDOW_MS)
            . ' OR ' . $db->quoteName('asked') . ' > ' . $now . ')');
        $db->execute();

        return (int) $db->getAffectedRows() > 0;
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
            header('Retry-After: ' . (int) $this->retryAfter);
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
     * @param       \Throwable      $e
     *
     * @return      boolean
     */
    protected static function isTemporaryFailure(\Throwable $e)
    {
        if (!($e instanceof \PaynetEasy\PaynetEasyApi\Exception\ValidationException))
        {
            return false;
        }

        return $e->getPrevious() !== null
            || (bool) preg_match('/not confirmed by the gateway: (.*, )?status(,|$)/', $e->getMessage());
    }

    /**
     * True when the gateway client got an HTTP answer that shows that the gateway did not take the
     * request (NOT_SENT_HTTP_CODES): the sale was not made. The library gives the HTTP code as the
     * code of the exception and in its message ("HTTP code: '404'"); a cURL error has its own code
     * and another message, so the code is used only together with that message.
     *
     * @param       \Throwable      $e
     *
     * @return      boolean
     */
    protected static function isNotSentHttpAnswer(\Throwable $e)
    {
        $code = 0;

        if (method_exists($e, 'getHttpCode'))
        {
            $code = (int) $e->getHttpCode();
        }
        elseif (preg_match("/HTTP code: '?([0-9]{3})/", (string) $e->getMessage(), $match))
        {
            $code = (int) $e->getCode() === (int) $match[1] || (int) $e->getCode() === 0 ? (int) $match[1] : 0;
        }

        return in_array($code, self::NOT_SENT_HTTP_CODES, true);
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
     * @param       string          $stage      Payment stage of step 6 that the page opens again
     */
    protected function showPaymentStatusUpdater(jshopOrder $order, $stage = 'status')
    {
        JFactory::getSession()->set('jshop_send_end_form', 0);

        // The page asks again every 5 seconds, STATUS_PAGE_ROUNDS times at most: then the customer is told
        // that the result is not known yet (the gateway notification still applies it)
        $round = (int) JFactory::getApplication()->input->getInt('pne_round', 0);
        if ($round >= self::STATUS_PAGE_ROUNDS)
        {
            $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
            return;
        }

        $formAction = $this->getActionUrl('', $order, 6) . '&payment_stage=' . ($stage === 'start' ? 'start' : 'status') . '&pne_round=' . (max(0, $round) + 1);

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
     * @param       \Throwable      $exception          Exception or error to log
     */
    protected function logException(\Throwable $exception)
    {
        // Validation messages quote the rejected value, which may be a card
        // number or a CVV: the values and long digit runs are masked, no trace
        $message = get_class($exception) . ': ' . $exception->getMessage();
        $message = preg_replace("/Value '.*?' (does not|is not)/s", "Value '***' $1", $message);
        $message = preg_replace('/\d{7,}/', '***', $message);

        // The plugin's own category and log file (logs/payneteasy.php), registered once per request
        static $registered = false;
        if (!$registered)
        {
            $registered = true;
            JLog::addLogger(array('text_file' => 'payneteasy.php'), JLog::ALL, array('payneteasy'));
        }

        JLog::add($message, JLog::ERROR, 'payneteasy');
    }

    /**
     * A line in the payment log of JoomShopping, where the shop administrator looks for payment errors
     *
     * @param       string          $text               Log line
     */
    protected function paymentLog($text)
    {
        if (function_exists('saveToLog'))
        {
            saveToLog('payment.log', $text);
        }
    }

    /**
     * Step 6 for an order that no longer waits for payment: the customer gets the fixed text, the
     * reason (also a settings hint for the administrator) goes to the payment log only
     *
     * @param       object          $order              Joomla order
     * @param       array           $paymentConfig      Payment plugin config
     */
    protected function refuseProcessedOrder($order, $paymentConfig)
    {
        $this->paymentLog('PaynetEasy: no payment is started for order ' . (int) $order->order_id . ', it does not wait for payment (status '
            . (int) $order->order_status . '). If new orders get this, the default order status must match the "order status for pending payments"'
            . ' of the payment method (now ' . (int) ($paymentConfig['transaction_pending_status'] ?? 0) . ').');

        $this->showError(_JSHOP_PAYNETEASY_ORDER_PROCESSED);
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

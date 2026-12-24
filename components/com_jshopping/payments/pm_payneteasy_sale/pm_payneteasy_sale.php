<?php

defined('_JEXEC') or die();

require_once __DIR__ . '/../pm_payneteasy_abstract/pm_payneteasy_abstract.php';
require_once __DIR__ . '/payment_aggregate.php';

/**
 * Class pm_pay2pay
 */
class pm_payneteasy_sale extends pm_payneteasy_abstract
{
    /**
     * {@inheritdoc}
     */
    static protected $aggregateClass = 'PaynetEasy\PaynetEasyApi\SalePaymentAggregate';

    /**
     * Default credit card parameters
     *
     * @var array
     */
    static protected $defaultCreditCardParams = array
    (
        'credit_card_owner'         => '',
        'credit_card_number'        => '',
        'credit_card_expire_month'  => '',
        'credit_card_expire_year'   => '',
        'credit_card_cvv2'          => ''
    );

    /**
     * Show additional fields in payment form
     *
     * @param       array       $paymentFormParams          Payment form data
     * @param       array       $paymentMethodConfig        Payment method config
     */
    public function showPaymentForm($paymentFormParams, $paymentMethodConfig)
    {
        // Every customer sees this form: the card data of orders left without payment is removed here
        \PaynetEasy\PaynetEasyApi\SalePaymentAggregate::forgetStaleCardData();

        // The card is not asked for here: JoomShopping saves the fields of this step
        // with the order. It is entered after the order is confirmed (step 6).
        $paymentPluginClass = $this->getPaymentPluginClass();

        require_once __DIR__ . '/payment_form.php';
    }

    /**
     * Select and execute needed payment action (called by showEndForm(), which catches any error)
     *
     * @param       array           $paymentConfig      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    protected function endForm($paymentConfig, $order)
    {
        $this->useConfig($paymentConfig);

        switch(JFactory::$application->input->getString('payment_stage', 'start'))
        {
            case 'start':
            {
                $this->loadPaymentStatus($order);

                // Only an order waiting for payment starts a sale: an order that is paid
                // or processing gets no payment form again
                if ($order->order_status != $paymentConfig['transaction_pending_status'])
                {
                    $this->refuseProcessedOrder($order, $paymentConfig);
                    break;
                }

                // A card sale without an answer: the gateway is asked for it
                $this->resolveUnknownMark($order);

                if ($order->transaction_status === self::STATUS_UNKNOWN)
                {
                    $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
                    break;
                }

                if (in_array($order->transaction_status, array('approved', 'processing'), true))
                {
                    $this->showPaymentStatusUpdater($order);
                    break;
                }

                // A sale stored as refused is asked about before the card is entered again
                if ($this->recheckStoredRefusal($order))
                {
                    break;
                }

                $this->showCardForm($order, false);
                break;
            }
            case 'card':
            {
                $this->loadPaymentStatus($order);

                if ($order->order_status != $paymentConfig['transaction_pending_status'])
                {
                    $this->refuseProcessedOrder($order, $paymentConfig);
                    break;
                }

                // A card sale without an answer: the gateway is asked for it
                $this->resolveUnknownMark($order);

                if ($order->transaction_status === self::STATUS_UNKNOWN)
                {
                    $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
                    break;
                }

                if (in_array($order->transaction_status, array('approved', 'processing'), true))
                {
                    $this->showPaymentStatusUpdater($order);
                    break;
                }

                $card = $this->getSubmittedCard();
                if ($card === null)
                {
                    $this->showCardForm($order, true);
                    break;
                }

                // A repeated or parallel submit of the form must not start a second sale
                $db = JFactory::getDbo();
                $lock = $db->quote('pne_jshop_order_' . (int) $order->order_id);
                $db->setQuery('SELECT GET_LOCK(' . $lock . ', 30)');
                $locked = (int) $db->loadResult() === 1;
                $shown  = false;

                try
                {
                    $this->loadPaymentStatus($order);
                    // A sale without an answer stops a new one until the gateway has shown that
                    // it has no such sale (the payment fields are cleared then)
                    $this->resolveUnknownMark($order);
                    if ($locked && !in_array($order->transaction_status, array('approved', 'processing', self::STATUS_UNKNOWN), true))
                    {
                        // A sale stored as refused starts a new one only when the gateway confirms the refusal
                        $shown = $this->recheckStoredRefusal($order, true);
                        if (!$shown)
                        {
                            $this->startSale($paymentConfig, $order, $card);
                        }
                    }
                }
                finally
                {
                    unset($card);
                    if ($locked)
                    {
                        $db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->execute();
                    }
                }

                // The earlier sale of the order decides: its page is shown already
                if ($shown)
                {
                    break;
                }

                // The sale was not sent: there is no result to wait for
                if ($this->saleRefused)
                {
                    break;
                }

                // The sale was sent and got no answer: the result is not known (the text is shown
                // by startSale), the page does not ask the gateway again and again
                if ($this->saleUnknown)
                {
                    break;
                }

                $this->showPaymentStatusUpdater($order);
                break;
            }
            case 'status':
            {
                $this->updatePaymentStatus($paymentConfig, $order);
                break;
            }
        }
    }

    /**
     * Shows the card form. It is sent back to step 6 of the checkout, so the card goes
     * to the gateway in that request and is never stored with the order.
     *
     * @param       jshopOrder      $order          Joomla order
     * @param       boolean         $invalid        TRUE if the card sent before was not accepted
     */
    protected function showCardForm(jshopOrder $order, $invalid)
    {
        // Step 6 is opened again by the form: it must not be taken for a return from the payment system
        JFactory::getSession()->set('jshop_send_end_form', 0);

        // The card is sent over https only, also when the site address is set with http
        $formAction = preg_replace('#^http://#i', 'https://', $this->getActionUrl('', $order, 6) . '&payment_stage=card');
        $startYear  = (int) date('Y');
        $endYear    = $startYear + 10;

        require __DIR__ . '/card_form.php';
    }

    /**
     * The card sent with the card form, checked and normalized.
     *
     * @return      array|null      Card data, NULL if no valid card was sent
     */
    protected function getSubmittedCard()
    {
        if (!JSession::checkToken('post'))
        {
            return null;
        }

        $post  = JFactory::$application->input->post;
        $value = function ($name) use ($post)
        {
            return trim((string) $post->getString($name, ''));
        };

        $number = preg_replace('/[\s-]+/', '', $value('pne_card_number'));
        $owner  = preg_replace('/\s+/', ' ', $value('pne_card_owner'));
        $month  = $value('pne_card_expire_month');
        $year   = $value('pne_card_expire_year');
        $cvv2   = $value('pne_card_cvv2');

        if (    !preg_match('/^[0-9]{12,19}$/', $number)
            ||  !preg_match('/^(0?[1-9]|1[0-2])$/', $month)
            ||  !preg_match('/^20[0-9]{2}$/', $year)
            ||  !preg_match('/^[0-9]{3,4}$/', $cvv2)
            ||  $owner === '' || mb_strlen($owner) > 128)
        {
            return null;
        }

        return array
        (
            'credit_card_owner'         => $owner,
            'credit_card_number'        => $number,
            'credit_card_expire_month'  => str_pad($month, 2, '0', STR_PAD_LEFT),
            'credit_card_expire_year'   => $year,
            'credit_card_cvv2'          => $cvv2,
        );
    }

    /**
     * A sale of the order stored as refused (declined, filtered, error) with its gateway id: "error" is
     * also stored when a status check failed, so the gateway is asked before a new sale is started.
     * - A refusal of the sale confirmed by the gateway: a new sale may start.
     * - The sale is approved or still processing: the status page asks for it and applies its result.
     * - Anything else (no usable answer, another operation): no new sale, the customer is told that
     *   the result is not known and the merchant gets a note.
     * - The gateway was asked a moment ago (the window of the order is taken): the waiting page brings the
     *   customer back to the start stage.
     *
     * @param       jshopOrder      $order              Joomla order with the loaded payment status
     * @param       boolean         $waitForWindow      TRUE with a sent card: the rest of the window is waited out once
     *
     * @return      boolean                             TRUE when the page is shown here and no new sale may start
     */
    protected function recheckStoredRefusal(jshopOrder $order, $waitForWindow = false)
    {
        $paynetId = (string) $order->paynet_order_id;

        if ($paynetId === '' || !in_array((string) $order->transaction_status, array('declined', 'filtered', 'error'), true))
        {
            return false;
        }

        // The gateway was asked about the order a moment ago (the start stage, just before the card was
        // sent). With the card the rest of the window is waited out once, so it does not have to be typed
        // again; otherwise the waiting page brings the customer back to the start stage
        if (!($waitForWindow ? $this->ownerMayAskAfterWait($order) : $this->ownerMayAsk($order)))
        {
            $this->showPaymentStatusUpdater($order, 'start');
            return true;
        }

        $response = $this->attemptStatus($order, $paynetId);
        $status   = $response && isset($response['status']) && is_scalar($response['status']) ? trim((string) $response['status']) : '';
        $type     = $response && isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? strtolower(trim((string) $response['transaction-type'])) : '';

        if ($type === 'sale' && in_array($status, array('declined', 'filtered', 'error'), true))
        {
            return false;
        }

        if ($type === 'sale' && in_array($status, array('approved', 'processing'), true))
        {
            // The stored refusal was not the result of the sale: the status page checks the payment
            // (its amount too) and finishes or cancels the order
            $record = clone $order;
            $record->transaction_status = 'processing';
            $this->savePaymentStatus($record, true);

            $this->showPaymentStatusUpdater($order);
            return true;
        }

        if ($response)
        {
            $this->noteOpenAttempt($order, $paynetId, $type, $status);
        }

        $this->showError(_JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        return true;
    }

    /**
     * Finish payment: the customer return and the gateway notification (called by checkTransaction(),
     * which catches any error)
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

        // Also for an order that is paid or cancelled already
        $probe = clone $order;
        $this->loadPaymentStatus($probe);
        $this->noteForeignApproval($probe);

        if ($result = $this->processedOrderResult($paymentParams, $order))
        {
            return $result;
        }

        // The return URL can be opened by anyone: never trust it, ask the gateway.
        $this->loadPaymentStatus($order);

        $this->adoptPaynetId($order);

        if ($order->transaction_status === self::STATUS_UNKNOWN && empty($order->paynet_order_id))
        {
            // The result of the sale is not known: the order is left as it is
            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        // No sale of the order was made
        if (empty($order->paynet_order_id))
        {
            return array(3, _JSHOP_PAYNETEASY_PAYMENT_NOT_STARTED);
        }

        // The id of the payment asked about: saving the status below clears it from the order
        $askedPaynetId = (string) $order->paynet_order_id;

        // The stored status of the payment, kept when the answer is not applied
        $storedStatus = $order->transaction_status;

        // A request without the signature asks the gateway at most once per window for the order. Within
        // it a payment stored as approved (only a status answer with the amount and currency of the order
        // stores it, for example the status page a moment before it sent the customer here) finishes the
        // order as the return of the payment form does; otherwise the customer waits for the next round
        if (!$this->ownerMayAsk($order))
        {
            if ($storedStatus === 'approved')
            {
                return array(1, '');
            }

            return $this->waitForResult($order, $action);
        }

        try
        {
            $response = $this
                ->getPaymentAggregate($paymentParams)
                ->updateStatus($order);
        }
        catch (\Throwable $e)
        {
            $this->logException($e);

            // A sale with the status "error", or an approved operation that is not the payment (cancel,
            // void, reversal, chargeback), ends in an exception of the library: the gateway is asked once
            // more and a final status decides (answered with 200): a refusal of the sale fails the order,
            // any other final status is left to the merchant with a note
            $result = $this->settleAnswer($order, $askedPaynetId, $storedStatus, $this->attemptAnswer($order, $askedPaynetId));
            if ($result !== null)
            {
                return $result;
            }

            $order->paynet_order_id    = $askedPaynetId;
            $order->transaction_status = $storedStatus;
            $this->savePaymentStatus($order, true);

            // No usable answer, or the payment is still processing: a notification is answered with an
            // error, the customer is not told that the payment failed
            $this->retryNotification = true;

            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        // An approval for another amount or currency does not pay the order
        if ($response->isApproved() && !$this->isAmountOfOrder($response, $order))
        {
            $this->logAmountMismatch($order);
            $order->transaction_status = self::STATUS_UNKNOWN;
            $this->savePaymentStatus($order, true);

            return array(0, _JSHOP_PAYNETEASY_PAYMENT_UNKNOWN);
        }

        $this->savePaymentStatus($order, true);

        if ($response->isApproved())
        {
            return array(1, '');
        }
        elseif ($response->isProcessing())
        {
            // The gateway notifies only final results: while the status of the notified payment is not
            // final yet, the notification is answered with an error, so the gateway repeats it (a
            // notification about an earlier attempt is handled already)
            $notified = isset($_REQUEST['orderid']) && is_scalar($_REQUEST['orderid']) ? trim((string) $_REQUEST['orderid']) : '';
            $this->retryNotification = $notified !== '' && $notified === $askedPaynetId;

            return array(2, '');
        }

        return array(3, _JSHOP_PAYNETEASY_PAYMENT_DECLINED);
    }

    /**
     * Get labels for order saved data
     *
     * Card fields are not listed, so they are never shown in the order.
     *
     * @return      array       [<order_parameter_name>, <order_parameter_label>]
     */
    public function getDisplayNameParams()
    {
        return array();
    }
}

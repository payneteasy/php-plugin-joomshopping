<?php

defined('_JEXEC') or die();

require_once __DIR__ . '/../pm_payneteasy_abstract/pm_payneteasy_abstract.php';
require_once __DIR__ . '/payment_aggregate.php';

use Joomla\Component\Jshopping\Site\Table\OrderTable;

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

        if (empty($paymentFormParams))
        {
            $params = static::$defaultCreditCardParams;
        }
        else
        {
            $params = array_merge(static::$defaultCreditCardParams, $paymentFormParams);
        }

        // The card number and the CVV are never printed back to the page
        $params['credit_card_number'] = '';
        $params['credit_card_cvv2']   = '';

        $paymentPluginClass = $this->getPaymentPluginClass();
        $startYear = (int) date("Y");
        $endYear   = $startYear + 10;

        require_once __DIR__ . '/payment_form.php';
    }

    /**
     * Select and execute needed payment action
     *
     * @param       array           $paymentParams      Payment plugin config
     * @param       jshopOrder      $order              Joomla order
     */
    public function showEndForm($paymentConfig, $order)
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
                    $this->showError(\JText::_('JSHOP_PAYNETEASY_PENDING_STATUS_ERROR'));
                    break;
                }

                if (in_array($order->transaction_status, array('approved', 'processing'), true))
                {
                    $this->showPaymentStatusUpdater($order);
                    break;
                }

                $this->startSale($paymentConfig, $order);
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

    public function checkTransaction($paymentParams, $order, $action)
    {
        $this->useConfig($paymentParams);

        // The return URL can be opened by anyone: never trust it, ask the gateway.
        $this->loadPaymentStatus($order);

        if (empty($order->paynet_order_id))
        {
            return array(3, \JText::_('JSHOP_PAYNETEASY_PAYMENT_NOT_PASSED'));
        }

        try
        {
            $response = $this
                ->getPaymentAggregate($paymentParams)
                ->updateStatus($order);
        }
        catch (Exception $e)
        {
            $this->logException($e);
            $this->savePaymentStatus($order, true);

            return array(0, \JText::_('JSHOP_PAYNETEASY_PAYMENT_NOT_PASSED'));
        }

        $this->savePaymentStatus($order, true);

        if ($response->isApproved())
        {
            return array(1, '');
        }
        elseif ($response->isProcessing())
        {
            return array(2, '');
        }

        return array(3, \JText::_('JSHOP_PAYNETEASY_PAYMENT_DECLINED'));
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


    function getSavePaymentParams(){
        return true;
    }
}

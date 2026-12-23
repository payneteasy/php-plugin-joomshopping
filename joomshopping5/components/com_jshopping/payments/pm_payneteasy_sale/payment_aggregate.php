<?php

namespace PaynetEasy\PaynetEasyApi;

\defined('_JEXEC') or die();

use Joomla\Component\Jshopping\Site\Table\OrderTable;

class SalePaymentAggregate extends AbstractPaymentAggregate
{
    /**
     * {@inheritdoc}
     */
    protected $initialApiMethod = 'sale';

    /**
     * Card entered on the card form, kept in memory for this request only
     *
     * @var array|null
     */
    protected $creditCard = null;

    /**
     * Sets the card for the sale request
     *
     * @param       array       $card       Card data from the card form
     */
    public function setCreditCard(array $card)
    {
        $this->creditCard = $card;
    }

    /**
     * {@inheritdoc}
     */
    protected function getPaymentTransaction(OrderTable $joomlaOrder, $redirectUrl = null, $callbackUrl = null)
    {
        $paynetTransaction = parent::getPaymentTransaction($joomlaOrder, $redirectUrl, $callbackUrl);

        if (is_array($this->creditCard))
        {
            $paynetTransaction
                ->getPayment()
                ->getCreditCard()
                ->setCardPrintedName($this->creditCard['credit_card_owner'])
                ->setCreditCardNumber($this->creditCard['credit_card_number'])
                ->setExpireMonth($this->creditCard['credit_card_expire_month'])
                ->setExpireYear(substr($this->creditCard['credit_card_expire_year'], 2))
                ->setCvv2($this->creditCard['credit_card_cvv2'])
            ;
        }

        return $paynetTransaction;
    }

    /**
     * {@inheritdoc}
     *
     * The card fields leave the database before the request: the request reads them
     * from the loaded order, and nothing may run after an error (a redirect or a fatal
     * error ends the script).
     */
    public function startSale(OrderTable $joomlaOrder, $returnUrl, $callbackUrl = null)
    {
        $this->forgetCardData($joomlaOrder);

        try
        {
            return parent::startSale($joomlaOrder, $returnUrl, $callbackUrl);
        }
        finally
        {
            $this->creditCard = null;
        }
    }

    /**
     * Removes the card data of orders of this payment method older than 15 minutes:
     * the customer left the checkout before the sale was started.
     * Runs not more often than once a minute.
     */
    public static function forgetStaleCardData()
    {
        try
        {
            $mark = rtrim(\Joomla\CMS\Factory::getApplication()->get('tmp_path', sys_get_temp_dir()), '/') . '/payneteasy-stale-card-cleanup';
            if (is_file($mark) && time() - (int) @filemtime($mark) < 60)
            {
                return;
            }
            @touch($mark);

            // The order date is written in the time zone of the site: the limit is computed the same way
            $before = \Joomla\Component\Jshopping\Site\Helper\Helper::getJsDate('-15 minutes');

            $db = \Joomla\CMS\Factory::getDbo();
            $db->setQuery(
                'UPDATE ' . $db->quoteName('#__jshopping_orders', 'o')
                . ' JOIN ' . $db->quoteName('#__jshopping_payment_method', 'm')
                . ' ON ' . $db->quoteName('m.payment_id') . ' = ' . $db->quoteName('o.payment_method_id')
                . ' SET ' . $db->quoteName('o.payment_params') . ' = ' . $db->quote('')
                . ', ' . $db->quoteName('o.payment_params_data') . ' = ' . $db->quote('')
                . ' WHERE ' . $db->quoteName('m.payment_class') . ' = ' . $db->quote('pm_payneteasy_sale')
                . ' AND ' . $db->quoteName('o.payment_params_data') . ' <> ' . $db->quote('')
                . ' AND ' . $db->quoteName('o.order_date') . ' < ' . $db->quote($before)
            )->execute();
        }
        catch (\Throwable $e)
        {
            // Only the fact is logged: the card data must not appear in the log
            \Joomla\CMS\Log\Log::add('Card data of old orders could not be erased', \Joomla\CMS\Log\Log::ERROR, 'jshopping');
        }
    }

    /**
     * Remove card data saved with the order and in the session
     *
     * @param       jshopOrder      $joomlaOrder        Joomla order
     */
    protected function forgetCardData(OrderTable $joomlaOrder)
    {
        try
        {
            $db = \Joomla\CMS\Factory::getDbo();
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__jshopping_orders'))
                ->set($db->quoteName('payment_params') . ' = ' . $db->quote(''))
                ->set($db->quoteName('payment_params_data') . ' = ' . $db->quote(''))
                ->where($db->quoteName('order_id') . ' = ' . (int) $joomlaOrder->order_id);
            $db->setQuery($query)->execute();
        }
        catch (\Throwable $e)
        {
            // Only the fact is logged: the card data must not appear in the log
            \Joomla\CMS\Log\Log::add('Card data of the order could not be erased', \Joomla\CMS\Log\Log::ERROR, 'jshopping');
        }

        // The copy the checkout keeps to show the payment form again
        \Joomla\CMS\Factory::getSession()->set('pm_params', null);
    }
}

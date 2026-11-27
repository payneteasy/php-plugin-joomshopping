<?php

namespace PaynetEasy\PaynetEasyApi;

use Joomla\Component\Jshopping\Site\Table\OrderTable;

class SalePaymentAggregate extends AbstractPaymentAggregate
{
    /**
     * {@inheritdoc}
     */
    protected $initialApiMethod = 'sale';

    /**
     * {@inheritdoc}
     */
    protected function getPaymentTransaction(OrderTable $joomlaOrder, $redirectUrl = null, $callbackUrl = null)
    {
        $paynetTransaction = parent::getPaymentTransaction($joomlaOrder, $redirectUrl, $callbackUrl);

        $this->addCreditCardData($paynetTransaction, $joomlaOrder);

        return $paynetTransaction;
    }

    /**
     * {@inheritdoc}
     *
     * The card fields are erased from the order when the sale ends, on success or on error.
     * The erase runs in finally, before the caller gets the exception and redirects:
     * a redirect ends the script, so a cleanup placed after it would never run.
     */
    public function startSale(OrderTable $joomlaOrder, $returnUrl, $callbackUrl = null)
    {
        try
        {
            return parent::startSale($joomlaOrder, $returnUrl, $callbackUrl);
        }
        finally
        {
            $this->forgetCardData($joomlaOrder);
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
        catch (\Exception $e)
        {
            // Only the fact is logged: the card data must not appear in the log
            \Joomla\CMS\Log\Log::add('Card data of the order could not be erased', \Joomla\CMS\Log\Log::ERROR, 'jshopping');
        }

        // The copy the checkout keeps to show the payment form again
        \Joomla\CMS\Factory::getSession()->set('pm_params', null);
    }
}

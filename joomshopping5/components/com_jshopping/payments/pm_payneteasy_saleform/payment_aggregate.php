<?php

namespace PaynetEasy\PaynetEasyApi;

\defined('_JEXEC') or die();

class SaleformPaymentAggregate extends AbstractPaymentAggregate
{
    /**
     * Initial API query name
     *
     * @var string
     */
    protected $initialApiMethod = 'sale-form';
}

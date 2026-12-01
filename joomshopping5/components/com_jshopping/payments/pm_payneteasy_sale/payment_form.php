<?php defined('_JEXEC') or die(); ?>

<p><?php print \JText::_('JSHOP_PAYNETEASY_CARD_AFTER_CONFIRM'); ?></p>
<script type="text/javascript">
    function check_pm_payneteasy_sale()
    {
        // The card is entered after the order is confirmed: nothing to check here
        jQuery('#payment_form').submit();
    }
</script>

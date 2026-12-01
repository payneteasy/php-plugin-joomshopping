<?php defined('_JEXEC') or die(); ?>

<form action="<?php print htmlspecialchars((string) $formAction, ENT_QUOTES, 'UTF-8'); ?>" method="post" class="payneteasy-card-form" autocomplete="on">
    <?php if ($invalid): ?>
        <p class="payneteasy-card-error" style="color:#c00"><?php print htmlspecialchars(\JText::_('JSHOP_PAYNETEASY_CARD_INVALID'), ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>
    <p><?php print \JText::_('JSHOP_PAYNETEASY_INSERT_CREDIT_CARD_DATA'); ?></p>
    <table>
        <tr>
            <td width="200"><label for="pne_card_owner"><?php print \JText::_('JSHOP_PAYNETEASY_CREDIT_CARD_OWNER'); ?></label></td>
            <td><input type="text" class="inputbox" name="pne_card_owner" id="pne_card_owner" autocomplete="cc-name" maxlength="128" required /></td>
        </tr>
        <tr>
            <td><label for="pne_card_number"><?php print \JText::_('JSHOP_PAYNETEASY_CREDIT_CARD_NUMBER'); ?></label></td>
            <td><input type="text" class="inputbox" name="pne_card_number" id="pne_card_number" inputmode="numeric" autocomplete="cc-number" pattern="[0-9 \-]{12,23}" maxlength="23" required /></td>
        </tr>
        <tr>
            <td><label for="pne_card_expire_month"><?php print \JText::_('JSHOP_PAYNETEASY_CREDIT_CARD_EXPIRE_MONTH'); ?></label></td>
            <td><?php print \JHTML::_('select.integerlist', 1, 12, 1, 'pne_card_expire_month', 'class="inputbox" id="pne_card_expire_month" autocomplete="cc-exp-month"', ''); ?></td>
        </tr>
        <tr>
            <td><label for="pne_card_expire_year"><?php print \JText::_('JSHOP_PAYNETEASY_CREDIT_CARD_EXPIRE_YEAR'); ?></label></td>
            <td><?php print \JHTML::_('select.integerlist', $startYear, $endYear, 1, 'pne_card_expire_year', 'class="inputbox" id="pne_card_expire_year" autocomplete="cc-exp-year"', ''); ?></td>
        </tr>
        <tr>
            <td><label for="pne_card_cvv2"><?php print \JText::_('JSHOP_PAYNETEASY_CREDIT_CARD_CVV2'); ?></label></td>
            <td><input type="password" class="inputbox" name="pne_card_cvv2" id="pne_card_cvv2" inputmode="numeric" autocomplete="cc-csc" pattern="[0-9]{3,4}" maxlength="4" required /></td>
        </tr>
    </table>
    <?php print \Joomla\CMS\HTML\HTMLHelper::_('form.token'); ?>
    <p><button type="submit" class="btn btn-primary button"><?php print \JText::_('JSHOP_PAYNETEASY_PAY'); ?></button></p>
</form>

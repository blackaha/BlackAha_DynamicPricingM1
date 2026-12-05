<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Deletes results and nonces that are no longer needed. Runs daily.
 */
class BlackAha_DynamicPricingM1_Model_Cron
{
    /**
     * Removes results older than the retention period and expired nonces.
     *
     * @return void
     */
    public function cleanup()
    {
        Mage::getSingleton('blackaha_dynamicpricingm1/ledger')->cleanup(
            Mage::getSingleton('blackaha_dynamicpricingm1/settings')->getRetentionDays()
        );
    }
}

<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Websites, plus "not chosen".
 */
class BlackAha_DynamicPricingM1_Model_System_Config_Source_Website
{
    /**
     * Options for the website select: "not chosen", then every website.
     *
     * @return array
     */
    public function toOptionArray()
    {
        $options = array(
            array('value' => 0, 'label' => Mage::helper('blackaha_dynamicpricingm1')->__('-- Not chosen --')),
        );

        foreach (Mage::app()->getWebsites() as $website) {
            $options[] = array('value' => (int) $website->getId(), 'label' => $website->getName());
        }

        return $options;
    }
}

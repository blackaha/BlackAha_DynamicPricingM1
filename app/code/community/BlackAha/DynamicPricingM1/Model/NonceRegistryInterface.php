<?php
/**
 * BlackAha Pricing Updater for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Remembers the nonces already received.
 */
interface BlackAha_DynamicPricingM1_Model_NonceRegistryInterface
{
    /**
     * Records a nonce. Returns false when it was already seen.
     *
     * @param string $nonce
     * @param int $now
     * @return bool
     * @throws BlackAha_DynamicPricingM1_Exception_Http On storage failure.
     */
    public function rememberNonce($nonce, $now);
}

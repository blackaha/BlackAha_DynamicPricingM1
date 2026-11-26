<?php
/**
 * BlackAha Pricing Updater for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Translations, the module log and small string helpers.
 */
class BlackAha_DynamicPricingM1_Helper_Data extends Mage_Core_Helper_Abstract
{
    /** var/log/dynamic_pricing.log. Never receives a secret. */
    const LOG_FILE = 'dynamic_pricing.log';

    /**
     * @var string
     */
    protected $_moduleName = 'BlackAha_DynamicPricingM1';

    /**
     * Writes to the module log, whether or not the developer log is switched on.
     *
     * @param string $message
     * @param int $level Zend_Log level.
     * @return void
     */
    public function log($message, $level = Zend_Log::WARN)
    {
        Mage::log((string) $message, $level, self::LOG_FILE, true);
    }

    /**
     * The first characters of a UTF-8 string.
     *
     * @param string $value
     * @param int $length
     * @return string
     */
    public function truncate($value, $length)
    {
        $value = (string) $value;

        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $length, 'UTF-8');
        }

        return (string) iconv_substr($value, 0, $length, 'UTF-8');
    }
}

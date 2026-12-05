<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * A connection attempt that cannot go on, with the message to show.
 *
 * Carries a short code for the log and a message the administrator can act on.
 */
class BlackAha_DynamicPricingM1_Exception_Connect extends RuntimeException
{
    /**
     * Short code, for the log.
     *
     * @var string
     */
    private $reason;

    /**
     * Creates the exception.
     *
     * @param string $reason Short code, for the log.
     * @param string $message Message for the administrator, already translated.
     */
    public function __construct($reason, $message)
    {
        parent::__construct((string) $message);
        $this->reason = (string) $reason;
    }

    /**
     * Short code, for the log.
     *
     * @return string
     */
    public function getReason()
    {
        return $this->reason;
    }
}

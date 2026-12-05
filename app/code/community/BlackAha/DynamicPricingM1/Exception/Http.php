<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * An outcome that must be answered with a plain HTTP error instead of a signed result.
 *
 * Carries the HTTP status and a machine-readable code. Pure PHP on purpose: the
 * protocol tests run without Magento.
 */
class BlackAha_DynamicPricingM1_Exception_Http extends Exception
{
    /**
     * HTTP status to answer with.
     *
     * @var int
     */
    private $status;

    /**
     * Machine-readable code.
     *
     * @var string
     */
    private $errorCode;

    /**
     * Creates the exception.
     *
     * @param int $status HTTP status to answer with.
     * @param string $errorCode Machine-readable code.
     * @param string $message Short explanation.
     */
    public function __construct($status, $errorCode, $message)
    {
        parent::__construct((string) $message);
        $this->status = (int) $status;
        $this->errorCode = (string) $errorCode;
    }

    /**
     * HTTP status to answer with.
     *
     * @return int
     */
    public function getStatus()
    {
        return $this->status;
    }

    /**
     * Machine-readable code.
     *
     * @return string
     */
    public function getErrorCode()
    {
        return $this->errorCode;
    }
}

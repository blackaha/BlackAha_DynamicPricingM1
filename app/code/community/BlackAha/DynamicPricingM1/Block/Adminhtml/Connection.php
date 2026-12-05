<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * The Dynamic Pricing admin page: one click to connect, one card to show the state
 * of the connection, the manual way as a fallback, and the latest results.
 */
class BlackAha_DynamicPricingM1_Block_Adminhtml_Connection extends Mage_Adminhtml_Block_Template
{
    /**
     * Price scope, resolved once per page.
     *
     * @var array|null
     */
    private $scope;

    /**
     * State of the connection.
     *
     * One of: disconnected, configured (a secret is stored, no signed request
     * received yet), connected.
     *
     * @return string
     */
    public function getState()
    {
        if ('' === $this->settings()->getSecret()) {
            return 'disconnected';
        }

        return $this->settings()->isVerified() ? 'connected' : 'configured';
    }

    /**
     * Stored state of the connection.
     *
     * @return array
     */
    public function getConnection()
    {
        return $this->settings()->getConnection();
    }

    /**
     * Whether a signing secret is saved.
     *
     * @return bool
     */
    public function hasSecret()
    {
        return '' !== $this->settings()->getSecret();
    }

    /**
     * Name of the pricing service, as shown to the merchant.
     *
     * @return string
     */
    public function getServiceName()
    {
        return BlackAha_DynamicPricingM1_Model_Settings::SERVICE_NAME;
    }

    /**
     * Webhook URL of this store, created on first use.
     *
     * @return string
     */
    public function getWebhookUrl()
    {
        return Mage::getSingleton('blackaha_dynamicpricingm1/urls')
            ->webhookUrl($this->settings()->getWebhookSlug());
    }

    /**
     * Why the store address cannot be connected, null when it can.
     *
     * @return string|null
     */
    public function getSiteProblem()
    {
        return $this->connector()->siteProblem();
    }

    /**
     * Where prices are written and in which currency.
     *
     * @see BlackAha_DynamicPricingM1_Model_PriceScope::resolve()
     * @return array
     */
    public function getScope()
    {
        if (null === $this->scope) {
            $this->scope = Mage::getSingleton('blackaha_dynamicpricingm1/priceScope')->resolve();
        }

        return $this->scope;
    }

    /**
     * Address of the store connection settings on the pricing service, '' when unknown.
     *
     * @return string
     */
    public function getServiceSettingsUrl()
    {
        $connection = $this->getConnection();
        $service = $connection['service_url']
            ? $connection['service_url']
            : $this->connector()->serviceOriginOrEmpty();

        return '' !== $service ? $service . '/settings/pricing-rules' : '';
    }

    /**
     * Address of the manual store connection setup on the pricing service, '' when unknown.
     *
     * @return string
     */
    public function getManualUrl()
    {
        $service = $this->connector()->serviceOriginOrEmpty();

        return '' !== $service ? $service . '/settings/pricing-rules?action=store-connection' : '';
    }

    /**
     * Admin URL of one of the page's actions.
     *
     * @param string $action
     * @return string
     */
    public function getActionUrl($action)
    {
        return $this->getUrl('adminhtml/dynamicpricing_connection/' . $action);
    }

    /**
     * Admin URL of the module's configuration section.
     *
     * @return string
     */
    public function getConfigUrl()
    {
        return $this->getUrl('adminhtml/system_config/edit', array('section' => 'blackaha_dynamic_pricing'));
    }

    /**
     * Whether the last action was a failed or cancelled connection.
     *
     * @return bool
     */
    public function connectWentWrong()
    {
        return in_array($this->noticeKey(), array('connect_failed', 'connect_cancelled'), true);
    }

    /**
     * The outcome of the last action: [type, message], or null.
     *
     * Type is one of success, warning, error.
     *
     * @return array|null
     */
    public function getNotice()
    {
        switch ($this->noticeKey()) {
            case 'connect_cancelled':
                return array(
                    'warning',
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole
                    $this->__('Connection cancelled. Nothing was changed. You can start again, or connect manually below.'),
                );
            case 'disconnected':
                return array('success', $this->__('Disconnected. The store no longer accepts price updates.'));
            case 'invalid':
                return array(
                    'error',
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole
                    $this->__('That does not look like a signing secret. Paste it exactly as it was shown to you, without spaces.'),
                );
            case 'connect_failed':
                $message = $this->connector()->takeError(
                    (string) $this->getRequest()->getParam('dynamic_pricing_error')
                );

                return array(
                    'error',
                    '' !== $message
                        ? $message
                        // phpcs:ignore Generic.Files.LineLength.TooLong -- translatable phrase kept whole
                        : $this->__('The connection could not be completed. Please start again, or connect manually below.'),
                );
            default:
                return null;
        }
    }

    /**
     * Key of the notice passed back by the last action.
     *
     * @return string
     */
    private function noticeKey()
    {
        return (string) $this->getRequest()->getParam('dynamic_pricing_notice');
    }

    /**
     * A Unix time in the admin's locale and the store's timezone.
     *
     * @param int $timestamp
     * @return string
     */
    public function formatTimestamp($timestamp)
    {
        $locale = Mage::app()->getLocale();
        $date = $locale->date((int) $timestamp, null, null, true);

        return $date->toString(
            $locale->getDateFormat(Mage_Core_Model_Locale::FORMAT_TYPE_MEDIUM)
            . ' ' . $locale->getTimeFormat(Mage_Core_Model_Locale::FORMAT_TYPE_SHORT)
        );
    }

    /**
     * A UTC "Y-m-d H:i:s" value of the ledger, formatted like formatTimestamp().
     *
     * @param string $datetime
     * @return string
     */
    public function formatUtc($datetime)
    {
        $time = strtotime($datetime . ' UTC');

        return false === $time ? (string) $datetime : $this->formatTimestamp($time);
    }

    /**
     * An amount in the currency prices are accepted in.
     *
     * @param float $amount
     * @return string
     */
    public function formatPrice($amount)
    {
        $scope = $this->getScope();
        $code = $scope['currency'];

        try {
            if ('' !== $code) {
                return Mage::app()->getLocale()->currency($code)->toCurrency((float) $amount);
            }
        } catch (Throwable $e) { // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock -- falls back below
            // An unknown currency code: shown as a plain number below.
        }

        return trim(number_format((float) $amount, 2, '.', ',') . ' ' . $code);
    }

    /**
     * The latest update results, newest first.
     *
     * @return array[]
     */
    public function getRecent()
    {
        try {
            return Mage::getSingleton('blackaha_dynamicpricingm1/ledger')->recent(20);
        } catch (Throwable $e) {
            return array();
        }
    }

    /**
     * Whether a result row is an applied price.
     *
     * @param array $row
     * @return bool
     */
    public function isApplied(array $row)
    {
        return BlackAha_DynamicPricingM1_Model_Protocol::STATUS_APPLIED === $row['status'];
    }

    /**
     * Edit link of the product a result refers to, '' when there is none.
     *
     * @param string $reference Reference stored with the result, "m1:<id>".
     * @return string
     */
    public function getProductEditUrl($reference)
    {
        if (1 !== preg_match('/\Am1:(\d+)\z/', (string) $reference, $matches)) {
            return '';
        }

        return $this->getUrl('adminhtml/catalog_product/edit', array('id' => (int) $matches[1]));
    }

    /**
     * A small form posting to one of the page's actions, with the form key.
     *
     * @param string $action
     * @param string $label
     * @param string $class Extra button classes.
     * @param bool $disabled
     * @return string
     */
    public function getActionButtonHtml($action, $label, $class = '', $disabled = false)
    {
        return '<form method="post" action="' . $this->escapeHtml($this->getActionUrl($action)) . '"'
            . ' class="dynamic-pricing-inline-form">'
            . '<input name="form_key" type="hidden" value="' . $this->escapeHtml($this->getFormKey()) . '"/>'
            . '<button type="submit" class="scalable ' . $this->escapeHtml($class)
            . ($disabled ? ' disabled' : '') . '"'
            . ($disabled ? ' disabled="disabled"' : '') . '>'
            . '<span><span><span>' . $this->escapeHtml($label) . '</span></span></span></button></form>';
    }

    /**
     * The module's settings.
     *
     * @return BlackAha_DynamicPricingM1_Model_Settings
     */
    private function settings()
    {
        return Mage::getSingleton('blackaha_dynamicpricingm1/settings');
    }

    /**
     * The connection flow.
     *
     * @return BlackAha_DynamicPricingM1_Model_Connector
     */
    private function connector()
    {
        return Mage::getSingleton('blackaha_dynamicpricingm1/connector');
    }
}

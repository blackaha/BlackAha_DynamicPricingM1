<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * Catalog > Dynamic Pricing: one card to connect and show the state of the
 * connection, the manual way as a fallback, and the latest results.
 */
class BlackAha_DynamicPricingM1_Adminhtml_Dynamicpricing_ConnectionController extends Mage_Adminhtml_Controller_Action
{
    const ADMIN_RESOURCE = 'catalog/blackaha_dynamic_pricing';

    const ROUTE_INDEX = 'adminhtml/dynamicpricing_connection/index';

    /**
     * A public action as far as the URL secret key goes (the ACL still applies): the
     * browser comes back here from the pricing service, on a URL built before it left.
     *
     * @var string[]
     */
    protected $_publicActions = array('index');

    /**
     * Actions that change something: POST with a valid form key only.
     *
     * @var string[]
     */
    protected $_forcedFormKeyActions = array('start', 'disconnect', 'saveSecret');

    /**
     * Whether the admin user may open the page (ACL).
     *
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return Mage::getSingleton('admin/session')->isAllowed(self::ADMIN_RESOURCE);
    }

    /**
     * The Dynamic Pricing page.
     *
     * @return void
     */
    public function indexAction()
    {
        $this->_title($this->__('Catalog'))->_title($this->__('Dynamic Pricing'));
        $this->loadLayout();
        $this->_setActiveMenu('catalog/blackaha_dynamic_pricing');
        $this->renderLayout();
    }

    /**
     * Opens an attempt and sends the browser to the pricing service to approve it.
     *
     * @return void
     */
    public function startAction()
    {
        if (!$this->isGenuinePost()) {
            $this->_redirect(self::ROUTE_INDEX);

            return;
        }

        /** @var BlackAha_DynamicPricingM1_Model_Connector $connector */
        $connector = Mage::getSingleton('blackaha_dynamicpricingm1/connector');
        $returnUrl = $this->indexUrlWithoutKey();
        Mage::getSingleton('blackaha_dynamicpricingm1/settings')->saveAdminPageUrl($returnUrl);

        try {
            $url = $connector->start((int) Mage::getSingleton('admin/session')->getUser()->getId(), $returnUrl);
        } catch (BlackAha_DynamicPricingM1_Exception_Connect $e) {
            $this->_redirect(
                self::ROUTE_INDEX,
                array(
                    '_query' => array(
                        'dynamic_pricing_notice' => 'connect_failed',
                        'dynamic_pricing_error' => $connector->rememberError($e->getMessage()),
                    ),
                )
            );

            return;
        }

        // The pricing service is the only external address this action sends the browser to.
        if (!$connector->isServiceUrl($url)) {
            $this->_redirect(self::ROUTE_INDEX);

            return;
        }

        $this->getResponse()->setRedirect($url);
    }

    /**
     * Removes the signing secret.
     *
     * @return void
     */
    public function disconnectAction()
    {
        if (!$this->isGenuinePost()) {
            $this->_redirect(self::ROUTE_INDEX);

            return;
        }

        Mage::getSingleton('blackaha_dynamicpricingm1/settings')->deleteSecret();

        $this->_redirect(self::ROUTE_INDEX, array('_query' => array('dynamic_pricing_notice' => 'disconnected')));
    }

    /**
     * Saves a signing secret entered by hand.
     *
     * @return void
     */
    public function saveSecretAction()
    {
        if (!$this->isGenuinePost()) {
            $this->_redirect(self::ROUTE_INDEX);

            return;
        }

        /** @var BlackAha_DynamicPricingM1_Model_Settings $settings */
        $settings = Mage::getSingleton('blackaha_dynamicpricingm1/settings');
        $secret = trim((string) $this->getRequest()->getPost('dynamic_pricing_secret'));
        $params = array();

        if ($settings->isValidSecret($secret)) {
            // The manual way keeps the webhook URL the administrator just copied.
            $settings->getWebhookSlug();
            $settings->saveSecret($secret);
        } else {
            $params = array('_query' => array('dynamic_pricing_notice' => 'invalid'));
        }

        $this->_redirect(self::ROUTE_INDEX, $params);
    }

    /**
     * Whether the request is a POST carrying this session's form key.
     *
     * @return bool
     */
    private function isGenuinePost()
    {
        return $this->getRequest()->isPost() && $this->_validateFormKey();
    }

    /**
     * The Dynamic Pricing page URL, without the URL secret key.
     *
     * The key is bound to the admin session and would not survive the trip to the
     * pricing service.
     *
     * @return string
     */
    private function indexUrlWithoutKey()
    {
        /** @var Mage_Adminhtml_Model_Url $urlModel */
        $urlModel = Mage::getSingleton('adminhtml/url');
        $urlModel->turnOffSecretKey();

        try {
            return $urlModel->getUrl(self::ROUTE_INDEX, array('_nosid' => true));
        } finally {
            $urlModel->turnOnSecretKey();
        }
    }
}

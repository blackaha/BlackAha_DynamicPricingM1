<?php
/**
 * BlackAha Dynamic Pricing for Magento 1.
 *
 * @copyright Copyright (c) 2026 BlackAha
 * @license   OSL-3.0, AFL-3.0
 */

/**
 * The two public endpoints of the one-click connection.
 *
 * GET <store>/dynamicpricing/connect/verify?connect_id=&challenge=
 * GET <store>/dynamicpricing/connect/callback?connect_id=&state=&code=|error=access_denied
 */
class BlackAha_DynamicPricingM1_ConnectController extends Mage_Core_Controller_Front_Action
{
    /**
     * Neither endpoint uses the storefront session.
     *
     * @return $this
     */
    public function preDispatch()
    {
        $this->setFlag('', self::FLAG_NO_START_SESSION, true);
        parent::preDispatch();

        return $this;
    }

    /**
     * Proves to the pricing service that this site is the one that asked to connect.
     *
     * Called by the pricing service, not the browser. Answers only while an attempt with the same id is
     * pending; otherwise it answers as if it did not exist.
     *
     * @return void
     */
    public function verifyAction()
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- stray output must not corrupt the JSON answer
        ob_start();
        $level = ob_get_level();

        try {
            $proof = $this->connector()->proof(
                (string) $this->getRequest()->getParam('connect_id'),
                (string) $this->getRequest()->getParam('challenge')
            );
        } catch (Throwable $e) {
            $proof = null;
        } finally {
            while (ob_get_level() >= $level) {
                ob_end_clean();
            }
        }

        $response = $this->getResponse();
        $response->clearBody();
        $response->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0', true);
        $response->setHeader('X-Robots-Tag', 'noindex', true);

        if (null === $proof) {
            $response->setHttpResponseCode(404);
            $response->setBody(
                '{"code":"not_found","message":"No route was found matching the URL and request method."}'
            );

            return;
        }

        $response->setHttpResponseCode(200);
        $response->setBody((string) json_encode(array('proof' => $proof)));
    }

    /**
     * Where the browser lands after the administrator answered on the pricing service.
     *
     * No admin login is required here: the browser arrives from another site, which
     * may keep the admin session cookie from being sent. The attempt's state, random,
     * single use and only known to the browser that started the attempt, is the
     * proof. The approval is exchanged right away, server to server, and the browser
     * is then sent on to the admin page by a small page on this site, so that the
     * next request starts here and carries the admin cookies.
     *
     * @return void
     */
    public function callbackAction()
    {
        $request = $this->getRequest();
        $connector = $this->connector();
        $helper = Mage::helper('blackaha_dynamicpricingm1');
        $connectId = (string) $request->getParam('connect_id');
        $state = (string) $request->getParam('state');

        if (!BlackAha_DynamicPricingM1_Model_Protocol::isConnectId($connectId)
            || !BlackAha_DynamicPricingM1_Model_Protocol::isConnectState($state)
        ) {
            // clearBody() answers true, not the response: it cannot be chained.
            $this->getResponse()->clearBody();
            $this->getResponse()
                ->setHttpResponseCode(404)
                ->setHeader('Cache-Control', 'no-store', true)
                ->setBody('');

            return;
        }

        $returnUrl = $connector->returnUrl($connectId);
        if ('' === $returnUrl) {
            $returnUrl = Mage::getSingleton('blackaha_dynamicpricingm1/settings')->getAdminPageUrl();
        }

        try {
            if ('access_denied' === $request->getParam('error')) {
                $connector->decline($connectId, $state);
                $notice = array('dynamic_pricing_notice' => 'connect_cancelled');
            } else {
                $connector->complete($connectId, $state, (string) $request->getParam('code'));
                $notice = array();
            }
        } catch (BlackAha_DynamicPricingM1_Exception_Connect $e) {
            $notice = array(
                'dynamic_pricing_notice' => 'connect_failed',
                'dynamic_pricing_error' => $connector->rememberError($e->getMessage()),
            );
        } catch (Throwable $e) {
            $helper->log('connect callback: ' . $e->getMessage(), Zend_Log::ERR);
            $notice = array(
                'dynamic_pricing_notice' => 'connect_failed',
                'dynamic_pricing_error' => $connector->rememberError(
                    $helper->__('The connection could not be completed. Please start again, or connect manually.')
                ),
            );
        }

        $this->bounce($returnUrl, $notice);
    }

    /**
     * The small page that takes the browser to the admin page.
     *
     * @param string $url
     * @param array $notice
     * @return void
     */
    private function bounce($url, array $notice)
    {
        $helper = Mage::helper('blackaha_dynamicpricingm1');
        $response = $this->getResponse();
        $response->clearBody();
        $response->setHttpResponseCode(200);
        $response->setHeader('Content-Type', 'text/html; charset=utf-8', true);
        $response->setHeader('Cache-Control', 'no-store', true);
        $response->setHeader('Referrer-Policy', 'no-referrer', true);
        $response->setHeader('X-Robots-Tag', 'noindex', true);

        if ('' === $url) {
            $response->setBody(
                '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>'
                . $this->escape($helper->__('Dynamic Pricing'))
                . '</title></head><body><p>'
                . $this->escape($helper->__('Open Catalog > Dynamic Pricing in the Magento admin to see the result.'))
                . '</p></body></html>'
            );

            return;
        }

        if ($notice) {
            $url .= (false !== strpos($url, '?') ? '&' : '?') . http_build_query($notice);
        }

        $response->setBody(
            sprintf(
                '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex">'
                . '<meta http-equiv="refresh" content="0;url=%1$s"><title>%2$s</title></head>'
                . '<body><p><a href="%1$s">%2$s</a></p><script>window.location.replace(%3$s);</script></body></html>',
                $this->escape($url),
                $this->escape($helper->__('Continue')),
                (string) json_encode(
                    $url,
                    JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
                )
            )
        );
    }

    /**
     * HTML-escapes a value for the bounce page, which is built outside of any block.
     *
     * @param string $value
     * @return string
     */
    private function escape($value)
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction -- no block or escaper exists on this bare page
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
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
